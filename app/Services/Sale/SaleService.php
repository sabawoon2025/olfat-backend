<?php

namespace App\Services\Sale;

use App\Enums\StockMovementType;
use App\Models\CustomerPayment;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalesReturn;
use App\Models\User;
use App\Services\Stock\StockService;
use App\Support\CurrencyGuard;
use App\Support\PartyBalanceSync;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SaleService
{
    /** Retries for the whole unit of work when the DBMS reports a deadlock. */
    private const DEADLOCK_RETRIES = 3;

    public function __construct(private readonly StockService $stockService) {}

    /**
     * @param  array{
     *     customer_id:int,
     *     location_id:int,
     *     user:User,
     *     sold_at?:\DateTimeInterface|string|null,
     *     paid_amount?:float|string|null,
     *     notes?:string|null,
     *     currency?:string|null,
     *     items:list<array{product_variant_id:int, quantity:float|string, unit?:string|null, unit_price:float|string}>
     * }  $data
     */
    public function create(array $data): Sale
    {
        if (empty($data['items'])) {
            throw new InvalidArgumentException('A sale must include at least one item.');
        }

        return DB::transaction(function () use ($data) {
            $currency = CurrencyGuard::normalize($data['currency'] ?? null);
            CurrencyGuard::assertTradeCurrencyAllowed($currency, $data['items']);

            $paidAmount = round((float) ($data['paid_amount'] ?? 0), 2);
            if ($paidAmount < 0) {
                throw new InvalidArgumentException('paid_amount cannot be negative.');
            }

            $totalAmount = 0.0;
            $normalizedItems = [];

            foreach ($data['items'] as $item) {
                $variant = ProductVariant::query()->with('product')->findOrFail($item['product_variant_id']);
                if ($variant->product && $variant->product->is_active === false) {
                    throw new InvalidArgumentException(
                        'Cannot sell inactive product: '.($variant->product->name ?: '#'.$variant->product_id)
                    );
                }
                $quantity = (float) $item['quantity'];
                $unitPrice = (float) $item['unit_price'];

                if ($quantity <= 0) {
                    throw new InvalidArgumentException('Item quantity must be greater than zero.');
                }
                if ($unitPrice < 0) {
                    throw new InvalidArgumentException('Item unit_price cannot be negative.');
                }

                $lineTotal = round($quantity * $unitPrice, 2);
                $totalAmount += $lineTotal;

                $normalizedItems[] = [
                    'product_variant_id' => $variant->id,
                    'quantity' => $quantity,
                    'unit' => $item['unit'] ?? $variant->base_unit,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                ];
            }

            $totalAmount = round($totalAmount, 2);
            if ($paidAmount > $totalAmount) {
                throw new InvalidArgumentException('paid_amount cannot exceed total_amount.');
            }

            $remainingAmount = round($totalAmount - $paidAmount, 2);
            $paymentType = $this->resolvePaymentType($paidAmount, $remainingAmount, $totalAmount);

            $sale = Sale::query()->create([
                'reference_no' => $this->nextReference(),
                'customer_id' => $data['customer_id'],
                'location_id' => $data['location_id'],
                'user_id' => $data['user']->id,
                'sold_at' => $data['sold_at'] ?? now(),
                'total_amount' => $totalAmount,
                'paid_amount' => $paidAmount,
                'remaining_amount' => $remainingAmount,
                'payment_type' => $paymentType,
                'status' => 'posted',
                'notes' => $data['notes'] ?? null,
                'currency' => $currency,
            ]);

            foreach ($normalizedItems as $item) {
                /** @var SaleItem $saleItem */
                $saleItem = $sale->items()->create($item);

                $this->stockService->apply([
                    'product_variant_id' => $saleItem->product_variant_id,
                    'location_id' => $sale->location_id,
                    'type' => StockMovementType::Sale,
                    'quantity_change' => -1 * (float) $saleItem->quantity,
                    'unit' => $saleItem->unit,
                    'quantity_in_unit' => (float) $saleItem->quantity,
                    'user' => $data['user'],
                    'notes' => 'Sale '.$sale->reference_no,
                    'occurred_at' => $sale->sold_at,
                    'reference_type' => Sale::class,
                    'reference_id' => $sale->id,
                    'allow_negative' => false,
                ]);
            }

            PartyBalanceSync::rebuildCustomer((int) $sale->customer_id);

            return $sale->load(['items.variant.product', 'customer', 'location', 'user']);
        }, attempts: self::DEADLOCK_RETRIES);
    }

    /**
     * @param  array{
     *     customer_id:int,
     *     location_id:int,
     *     user:User,
     *     sold_at?:\DateTimeInterface|string|null,
     *     paid_amount?:float|string|null,
     *     notes?:string|null,
     *     currency?:string|null,
     *     items:list<array{product_variant_id:int, quantity:float|string, unit?:string|null, unit_price:float|string}>
     * }  $data
     */
    public function update(Sale $sale, array $data): Sale
    {
        return DB::transaction(function () use ($sale, $data) {
            $sale = Sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
            $sale->load('items');

            if ((int) $data['location_id'] !== (int) $sale->location_id) {
                throw new InvalidArgumentException('The invoice location cannot be changed.');
            }

            $locked = $this->saleIsEditLocked($sale);
            $financialChange = $this->saleHasFinancialChanges($sale, $data);

            if ($financialChange && $locked) {
                throw new InvalidArgumentException(
                    'This sale cannot be changed because it has linked customer payments or returns, or items have been returned. Edit or remove those first. Notes and sale date can still be updated.'
                );
            }

            if (! $financialChange) {
                $sale->fill([
                    'sold_at' => $data['sold_at'] ?? $sale->sold_at,
                    'notes' => array_key_exists('notes', $data) ? $data['notes'] : $sale->notes,
                ]);
                $sale->save();

                return $sale->load(['items.variant.product', 'customer', 'location', 'user']);
            }

            if (empty($data['items'])) {
                throw new InvalidArgumentException('A sale must include at least one item.');
            }

            $oldCustomerId = (int) $sale->customer_id;
            $currency = CurrencyGuard::normalize($data['currency'] ?? null);
            CurrencyGuard::assertTradeCurrencyAllowed($currency, $data['items']);

            $paidAmount = round((float) ($data['paid_amount'] ?? 0), 2);
            if ($paidAmount < 0) {
                throw new InvalidArgumentException('paid_amount cannot be negative.');
            }

            $itemsChanged = ! $this->incomingItemsMatchExisting($sale, $data['items']);

            // Paid / customer / currency only — do not reverse stock.
            if (! $itemsChanged) {
                $totalAmount = round((float) $sale->total_amount, 2);
                if ($paidAmount > $totalAmount) {
                    throw new InvalidArgumentException('paid_amount cannot exceed total_amount.');
                }

                $remainingAmount = round($totalAmount - $paidAmount, 2);
                $paymentType = $this->resolvePaymentType($paidAmount, $remainingAmount, $totalAmount);

                $sale->fill([
                    'customer_id' => $data['customer_id'],
                    'sold_at' => $data['sold_at'] ?? $sale->sold_at,
                    'paid_amount' => $paidAmount,
                    'remaining_amount' => $remainingAmount,
                    'payment_type' => $paymentType,
                    'notes' => array_key_exists('notes', $data) ? $data['notes'] : $sale->notes,
                    'currency' => $currency,
                ]);
                $sale->save();

                PartyBalanceSync::rebuildCustomer($oldCustomerId);
                if ((int) $data['customer_id'] !== $oldCustomerId) {
                    PartyBalanceSync::rebuildCustomer((int) $data['customer_id']);
                }

                return $sale->load(['items.variant.product', 'customer', 'location', 'user']);
            }

            foreach ($sale->items as $existingItem) {
                $this->stockService->apply([
                    'product_variant_id' => $existingItem->product_variant_id,
                    'location_id' => $sale->location_id,
                    'type' => StockMovementType::Sale,
                    'quantity_change' => (float) $existingItem->quantity,
                    'unit' => $existingItem->unit,
                    'quantity_in_unit' => (float) $existingItem->quantity,
                    'user' => $data['user'],
                    'notes' => 'Sale edit reverse '.$sale->reference_no,
                    'occurred_at' => $sale->sold_at,
                    'reference_type' => Sale::class,
                    'reference_id' => $sale->id,
                    'allow_negative' => false,
                ]);
            }

            $sale->items()->delete();

            $totalAmount = 0.0;
            $normalizedItems = [];

            foreach ($data['items'] as $item) {
                $variant = ProductVariant::query()->with('product')->findOrFail($item['product_variant_id']);
                if ($variant->product && $variant->product->is_active === false) {
                    throw new InvalidArgumentException(
                        'Cannot sell inactive product: '.($variant->product->name ?: '#'.$variant->product_id)
                    );
                }
                $quantity = (float) $item['quantity'];
                $unitPrice = (float) $item['unit_price'];

                if ($quantity <= 0) {
                    throw new InvalidArgumentException('Item quantity must be greater than zero.');
                }
                if ($unitPrice < 0) {
                    throw new InvalidArgumentException('Item unit_price cannot be negative.');
                }

                $lineTotal = round($quantity * $unitPrice, 2);
                $totalAmount += $lineTotal;

                $normalizedItems[] = [
                    'product_variant_id' => $variant->id,
                    'quantity' => $quantity,
                    'unit' => $item['unit'] ?? $variant->base_unit,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                ];
            }

            $totalAmount = round($totalAmount, 2);
            if ($paidAmount > $totalAmount) {
                throw new InvalidArgumentException('paid_amount cannot exceed total_amount.');
            }

            $remainingAmount = round($totalAmount - $paidAmount, 2);
            $paymentType = $this->resolvePaymentType($paidAmount, $remainingAmount, $totalAmount);

            $sale->fill([
                'customer_id' => $data['customer_id'],
                'sold_at' => $data['sold_at'] ?? $sale->sold_at,
                'total_amount' => $totalAmount,
                'paid_amount' => $paidAmount,
                'remaining_amount' => $remainingAmount,
                'payment_type' => $paymentType,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $sale->notes,
                'currency' => $currency,
            ]);
            $sale->save();

            foreach ($normalizedItems as $item) {
                /** @var SaleItem $saleItem */
                $saleItem = $sale->items()->create($item);

                $this->stockService->apply([
                    'product_variant_id' => $saleItem->product_variant_id,
                    'location_id' => $sale->location_id,
                    'type' => StockMovementType::Sale,
                    'quantity_change' => -1 * (float) $saleItem->quantity,
                    'unit' => $saleItem->unit,
                    'quantity_in_unit' => (float) $saleItem->quantity,
                    'user' => $data['user'],
                    'notes' => 'Sale '.$sale->reference_no,
                    'occurred_at' => $sale->sold_at,
                    'reference_type' => Sale::class,
                    'reference_id' => $sale->id,
                    'allow_negative' => false,
                ]);
            }

            PartyBalanceSync::rebuildCustomer($oldCustomerId);
            if ((int) $data['customer_id'] !== $oldCustomerId) {
                PartyBalanceSync::rebuildCustomer((int) $data['customer_id']);
            }

            return $sale->load(['items.variant.product', 'customer', 'location', 'user']);
        }, attempts: self::DEADLOCK_RETRIES);
    }

    /**
     * Delete one sale: remove linked payments/returns, restore net stock still out, rebuild balance.
     *
     * @param  array{user:User}  $data
     */
    public function destroy(Sale $sale, array $data): void
    {
        DB::transaction(function () use ($sale, $data) {
            $sale = Sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
            $sale->load(['items', 'payments', 'returns.items']);

            $customerId = (int) $sale->customer_id;

            // Returns already put stock back for returned qty — only restore what is still sold.
            foreach ($sale->items as $existingItem) {
                $restore = round(
                    (float) $existingItem->quantity - (float) $existingItem->returned_quantity,
                    4
                );
                if ($restore <= 0) {
                    continue;
                }
                $this->stockService->apply([
                    'product_variant_id' => $existingItem->product_variant_id,
                    'location_id' => $sale->location_id,
                    'type' => StockMovementType::Sale,
                    'quantity_change' => $restore,
                    'unit' => $existingItem->unit,
                    'quantity_in_unit' => $restore,
                    'user' => $data['user'],
                    'notes' => 'Sale delete reverse '.$sale->reference_no,
                    'occurred_at' => $sale->sold_at,
                    'reference_type' => Sale::class,
                    'reference_id' => $sale->id,
                    'allow_negative' => false,
                ]);
            }

            foreach ($sale->returns as $salesReturn) {
                /** @var SalesReturn $salesReturn */
                $salesReturn->items()->delete();
                $salesReturn->delete();
            }

            CustomerPayment::query()->where('sale_id', $sale->id)->delete();

            $sale->items()->delete();
            $sale->delete();

            PartyBalanceSync::rebuildCustomer($customerId);
        }, attempts: self::DEADLOCK_RETRIES);
    }

    private function saleIsEditLocked(Sale $sale): bool
    {
        if ($sale->payments()->exists()) {
            return true;
        }
        if ($sale->returns()->exists()) {
            return true;
        }

        return $sale->items->contains(fn (SaleItem $item): bool => (float) $item->returned_quantity > 0);
    }

    /**
     * @param  list<array{product_variant_id:int, quantity:float|string, unit_price:float|string}>  $items
     */
    private function saleHasFinancialChanges(Sale $sale, array $data): bool
    {
        $currency = CurrencyGuard::normalize($data['currency'] ?? null);
        $paidAmount = round((float) ($data['paid_amount'] ?? 0), 2);

        if ((int) $data['customer_id'] !== (int) $sale->customer_id) {
            return true;
        }
        if ($currency !== CurrencyGuard::normalize($sale->currency)) {
            return true;
        }
        if ($paidAmount !== round((float) $sale->paid_amount, 2)) {
            return true;
        }

        return ! $this->incomingItemsMatchExisting($sale, $data['items'] ?? []);
    }

    /**
     * @param  list<array{product_variant_id:int, quantity:float|string, unit_price:float|string}>  $items
     */
    private function incomingItemsMatchExisting(Sale $sale, array $items): bool
    {
        if (count($items) !== $sale->items->count()) {
            return false;
        }

        $existing = $sale->items->sortBy('product_variant_id')->values();
        $incoming = collect($items)->sortBy('product_variant_id')->values();

        foreach ($existing as $index => $old) {
            $new = $incoming[$index] ?? null;
            if ($new === null) {
                return false;
            }
            if ((int) $old->product_variant_id !== (int) $new['product_variant_id']) {
                return false;
            }
            if (round((float) $old->quantity, 4) !== round((float) $new['quantity'], 4)) {
                return false;
            }
            if (round((float) $old->unit_price, 4) !== round((float) $new['unit_price'], 4)) {
                return false;
            }
        }

        return true;
    }

    private function resolvePaymentType(float $paid, float $remaining, float $total): string
    {
        if ($remaining <= 0) {
            return 'cash';
        }
        if ($paid <= 0) {
            return 'credit';
        }

        return 'mixed';
    }

    private function nextReference(): string
    {
        $year = now()->format('Y');
        $prefix = 'INV-'.$year.'-';

        $latest = Sale::query()
            ->where('reference_no', 'like', $prefix.'%')
            ->lockForUpdate()
            ->orderByDesc('id')
            ->value('reference_no');

        $sequence = 1;
        if (is_string($latest) && preg_match('/^INV-\d{4}-(\d+)$/', $latest, $matches) === 1) {
            $sequence = ((int) $matches[1]) + 1;
        }

        return $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }
}
