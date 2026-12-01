<?php

namespace App\Services\Purchase;

use App\Enums\StockMovementType;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchaseReturn;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Services\Stock\StockService;
use App\Support\CurrencyGuard;
use App\Support\PartyBalanceSync;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class PurchaseService
{
    /** Retries for the whole unit of work when the DBMS reports a deadlock. */
    private const DEADLOCK_RETRIES = 3;

    public function __construct(private readonly StockService $stockService) {}

    /**
     * @param  array{
     *     supplier_id:int,
     *     location_id:int,
     *     user:User,
     *     purchased_at?:\DateTimeInterface|string|null,
     *     paid_amount?:float|string|null,
     *     notes?:string|null,
     *     currency?:string|null,
     *     items:list<array{product_variant_id:int, quantity:float|string, unit?:string|null, unit_price:float|string}>
     * }  $data
     */
    public function create(array $data): Purchase
    {
        if (empty($data['items'])) {
            throw new InvalidArgumentException('A purchase must include at least one item.');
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
                        'Cannot purchase inactive product: '.($variant->product->name ?: '#'.$variant->product_id)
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

            $purchase = Purchase::query()->create([
                'reference_no' => $this->nextReference(),
                'supplier_id' => $data['supplier_id'],
                'location_id' => $data['location_id'],
                'user_id' => $data['user']->id,
                'purchased_at' => $data['purchased_at'] ?? now(),
                'total_amount' => $totalAmount,
                'paid_amount' => $paidAmount,
                'remaining_amount' => $remainingAmount,
                'status' => 'posted',
                'notes' => $data['notes'] ?? null,
                'currency' => $currency,
            ]);

            foreach ($normalizedItems as $item) {
                /** @var PurchaseItem $purchaseItem */
                $purchaseItem = $purchase->items()->create($item);

                $this->stockService->apply([
                    'product_variant_id' => $purchaseItem->product_variant_id,
                    'location_id' => $purchase->location_id,
                    'type' => StockMovementType::Purchase,
                    'quantity_change' => (float) $purchaseItem->quantity,
                    'unit' => $purchaseItem->unit,
                    'quantity_in_unit' => (float) $purchaseItem->quantity,
                    'user' => $data['user'],
                    'notes' => 'Purchase '.$purchase->reference_no,
                    'occurred_at' => $purchase->purchased_at,
                    'reference_type' => Purchase::class,
                    'reference_id' => $purchase->id,
                ]);
            }

            PartyBalanceSync::rebuildSupplier((int) $purchase->supplier_id);

            return $purchase->load(['items.variant.product', 'supplier', 'location', 'user']);
        }, attempts: self::DEADLOCK_RETRIES);
    }

    /**
     * @param  array{
     *     supplier_id:int,
     *     location_id:int,
     *     user:User,
     *     purchased_at?:\DateTimeInterface|string|null,
     *     paid_amount?:float|string|null,
     *     notes?:string|null,
     *     currency?:string|null,
     *     items:list<array{product_variant_id:int, quantity:float|string, unit?:string|null, unit_price:float|string}>
     * }  $data
     */
    public function update(Purchase $purchase, array $data): Purchase
    {
        return DB::transaction(function () use ($purchase, $data) {
            $purchase = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            $purchase->load('items');

            if ((int) $data['location_id'] !== (int) $purchase->location_id) {
                throw new InvalidArgumentException('The invoice location cannot be changed.');
            }

            $locked = $this->purchaseIsEditLocked($purchase);
            $financialChange = $this->purchaseHasFinancialChanges($purchase, $data);

            if ($financialChange && $locked) {
                throw new InvalidArgumentException(
                    'This purchase cannot be changed because it has linked supplier payments or returns, or items have been returned. Edit or remove those first. Notes and purchase date can still be updated.'
                );
            }

            if (! $financialChange) {
                $purchase->fill([
                    'purchased_at' => $data['purchased_at'] ?? $purchase->purchased_at,
                    'notes' => array_key_exists('notes', $data) ? $data['notes'] : $purchase->notes,
                ]);
                $purchase->save();

                return $purchase->load(['items.variant.product', 'supplier', 'location', 'user']);
            }

            if (empty($data['items'])) {
                throw new InvalidArgumentException('A purchase must include at least one item.');
            }

            $oldSupplierId = (int) $purchase->supplier_id;
            $currency = CurrencyGuard::normalize($data['currency'] ?? null);
            CurrencyGuard::assertTradeCurrencyAllowed($currency, $data['items']);

            $paidAmount = round((float) ($data['paid_amount'] ?? 0), 2);
            if ($paidAmount < 0) {
                throw new InvalidArgumentException('paid_amount cannot be negative.');
            }

            $itemsChanged = ! $this->incomingItemsMatchExisting($purchase, $data['items']);

            // Paid / supplier / currency only — do not reverse stock (sold stock would block a paid edit).
            if (! $itemsChanged) {
                $totalAmount = round((float) $purchase->total_amount, 2);
                if ($paidAmount > $totalAmount) {
                    throw new InvalidArgumentException('paid_amount cannot exceed total_amount.');
                }

                $remainingAmount = round($totalAmount - $paidAmount, 2);

                $purchase->fill([
                    'supplier_id' => $data['supplier_id'],
                    'purchased_at' => $data['purchased_at'] ?? $purchase->purchased_at,
                    'paid_amount' => $paidAmount,
                    'remaining_amount' => $remainingAmount,
                    'notes' => array_key_exists('notes', $data) ? $data['notes'] : $purchase->notes,
                    'currency' => $currency,
                ]);
                $purchase->save();

                PartyBalanceSync::rebuildSupplier($oldSupplierId);
                if ((int) $data['supplier_id'] !== $oldSupplierId) {
                    PartyBalanceSync::rebuildSupplier((int) $data['supplier_id']);
                }

                return $purchase->load(['items.variant.product', 'supplier', 'location', 'user']);
            }

            foreach ($purchase->items as $existingItem) {
                $this->stockService->apply([
                    'product_variant_id' => $existingItem->product_variant_id,
                    'location_id' => $purchase->location_id,
                    'type' => StockMovementType::Purchase,
                    'quantity_change' => -1 * (float) $existingItem->quantity,
                    'unit' => $existingItem->unit,
                    'quantity_in_unit' => (float) $existingItem->quantity,
                    'user' => $data['user'],
                    'notes' => 'Purchase edit reverse '.$purchase->reference_no,
                    'occurred_at' => $purchase->purchased_at,
                    'reference_type' => Purchase::class,
                    'reference_id' => $purchase->id,
                ]);
            }

            $purchase->items()->delete();

            $totalAmount = 0.0;
            $normalizedItems = [];

            foreach ($data['items'] as $item) {
                $variant = ProductVariant::query()->with('product')->findOrFail($item['product_variant_id']);
                if ($variant->product && $variant->product->is_active === false) {
                    throw new InvalidArgumentException(
                        'Cannot purchase inactive product: '.($variant->product->name ?: '#'.$variant->product_id)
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

            $purchase->fill([
                'supplier_id' => $data['supplier_id'],
                'purchased_at' => $data['purchased_at'] ?? $purchase->purchased_at,
                'total_amount' => $totalAmount,
                'paid_amount' => $paidAmount,
                'remaining_amount' => $remainingAmount,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $purchase->notes,
                'currency' => $currency,
            ]);
            $purchase->save();

            foreach ($normalizedItems as $item) {
                /** @var PurchaseItem $purchaseItem */
                $purchaseItem = $purchase->items()->create($item);

                $this->stockService->apply([
                    'product_variant_id' => $purchaseItem->product_variant_id,
                    'location_id' => $purchase->location_id,
                    'type' => StockMovementType::Purchase,
                    'quantity_change' => (float) $purchaseItem->quantity,
                    'unit' => $purchaseItem->unit,
                    'quantity_in_unit' => (float) $purchaseItem->quantity,
                    'user' => $data['user'],
                    'notes' => 'Purchase '.$purchase->reference_no,
                    'occurred_at' => $purchase->purchased_at,
                    'reference_type' => Purchase::class,
                    'reference_id' => $purchase->id,
                ]);
            }

            PartyBalanceSync::rebuildSupplier($oldSupplierId);
            if ((int) $data['supplier_id'] !== $oldSupplierId) {
                PartyBalanceSync::rebuildSupplier((int) $data['supplier_id']);
            }

            return $purchase->load(['items.variant.product', 'supplier', 'location', 'user']);
        }, attempts: self::DEADLOCK_RETRIES);
    }

    /**
     * Delete one purchase: remove linked payments/returns, reverse net stock still in, rebuild balance.
     *
     * @param  array{user:User}  $data
     */
    public function destroy(Purchase $purchase, array $data): void
    {
        DB::transaction(function () use ($purchase, $data) {
            $purchase = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            $purchase->load(['items', 'payments', 'returns.items']);

            $supplierId = (int) $purchase->supplier_id;

            // Returns already removed stock for returned qty — only reverse what is still on hand from this purchase.
            foreach ($purchase->items as $existingItem) {
                $remove = round(
                    (float) $existingItem->quantity - (float) $existingItem->returned_quantity,
                    4
                );
                if ($remove <= 0) {
                    continue;
                }
                $this->stockService->apply([
                    'product_variant_id' => $existingItem->product_variant_id,
                    'location_id' => $purchase->location_id,
                    'type' => StockMovementType::Purchase,
                    'quantity_change' => -1 * $remove,
                    'unit' => $existingItem->unit,
                    'quantity_in_unit' => $remove,
                    'user' => $data['user'],
                    'notes' => 'Purchase delete reverse '.$purchase->reference_no,
                    'occurred_at' => $purchase->purchased_at,
                    'reference_type' => Purchase::class,
                    'reference_id' => $purchase->id,
                ]);
            }

            foreach ($purchase->returns as $purchaseReturn) {
                /** @var PurchaseReturn $purchaseReturn */
                $purchaseReturn->items()->delete();
                $purchaseReturn->delete();
            }

            SupplierPayment::query()->where('purchase_id', $purchase->id)->delete();

            $purchase->items()->delete();
            $purchase->delete();

            PartyBalanceSync::rebuildSupplier($supplierId);
        }, attempts: self::DEADLOCK_RETRIES);
    }

    private function purchaseIsEditLocked(Purchase $purchase): bool
    {
        if ($purchase->payments()->exists()) {
            return true;
        }
        if ($purchase->returns()->exists()) {
            return true;
        }

        return $purchase->items->contains(fn (PurchaseItem $item): bool => (float) $item->returned_quantity > 0);
    }

    /**
     * @param  array{
     *     supplier_id:int,
     *     paid_amount?:float|string|null,
     *     currency?:string|null,
     *     items:list<array{product_variant_id:int, quantity:float|string, unit_price:float|string}>
     * }  $data
     */
    private function purchaseHasFinancialChanges(Purchase $purchase, array $data): bool
    {
        $currency = CurrencyGuard::normalize($data['currency'] ?? null);
        $paidAmount = round((float) ($data['paid_amount'] ?? 0), 2);

        if ((int) $data['supplier_id'] !== (int) $purchase->supplier_id) {
            return true;
        }
        if ($currency !== CurrencyGuard::normalize($purchase->currency)) {
            return true;
        }
        if ($paidAmount !== round((float) $purchase->paid_amount, 2)) {
            return true;
        }

        return ! $this->incomingItemsMatchExisting($purchase, $data['items'] ?? []);
    }

    /**
     * @param  list<array{product_variant_id:int, quantity:float|string, unit_price:float|string}>  $items
     */
    private function incomingItemsMatchExisting(Purchase $purchase, array $items): bool
    {
        if (count($items) !== $purchase->items->count()) {
            return false;
        }

        $existing = $purchase->items->sortBy('product_variant_id')->values();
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

    private function nextReference(): string
    {
        return 'PUR-'.now()->format('Ymd').'-'.Str::upper(Str::random(6));
    }
}
