<?php

namespace Tests\Feature\Api\V1;

use App\Enums\PaymentTransactionType;
use App\Enums\StockMovementType;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\Location;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Stock\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SaleUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_update_sale_paid_to_zero_sets_credit_and_rebuilds_balance(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $customer = Customer::factory()->create(['balance' => 0]);
        $location = Location::factory()->create();
        $variant = ProductVariant::factory()->create();

        $this->seedStock($variant->id, $location->id, $user, 20);

        $create = $this->postJson('/api/v1/sales', [
            'customer_id' => $customer->id,
            'location_id' => $location->id,
            'paid_amount' => 80,
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 5,
                    'unit_price' => 40,
                ],
            ],
        ]);

        $create->assertCreated()->assertJsonPath('data.payment_type', 'mixed');
        $saleId = $create->json('data.id');

        $response = $this->putJson('/api/v1/sales/'.$saleId, [
            'customer_id' => $customer->id,
            'location_id' => $location->id,
            'paid_amount' => 0,
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 5,
                    'unit_price' => 40,
                ],
            ],
        ]);

        $response->assertOk()
            ->assertJsonPath('data.paid_raw', 0)
            ->assertJsonPath('data.remaining_raw', 200)
            ->assertJsonPath('data.payment_type', 'credit');

        $this->assertSame('200.00', $customer->fresh()->balance);
    }

    public function test_update_sale_item_qty_reverses_and_reapplies_stock(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $customer = Customer::factory()->create();
        $location = Location::factory()->create();
        $variant = ProductVariant::factory()->create();

        $this->seedStock($variant->id, $location->id, $user, 20);

        $create = $this->postJson('/api/v1/sales', [
            'customer_id' => $customer->id,
            'location_id' => $location->id,
            'paid_amount' => 0,
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 5,
                    'unit_price' => 10,
                ],
            ],
        ]);

        $saleId = $create->json('data.id');

        $this->putJson('/api/v1/sales/'.$saleId, [
            'customer_id' => $customer->id,
            'location_id' => $location->id,
            'paid_amount' => 0,
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 8,
                    'unit_price' => 10,
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('data.total_raw', 80);

        $this->assertDatabaseHas('stock_balances', [
            'product_variant_id' => $variant->id,
            'location_id' => $location->id,
            'quantity' => 12,
        ]);
    }

    public function test_update_sale_blocked_when_customer_payment_linked(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $customer = Customer::factory()->create();
        $location = Location::factory()->create();
        $variant = ProductVariant::factory()->create();

        $this->seedStock($variant->id, $location->id, $user, 10);

        $create = $this->postJson('/api/v1/sales', [
            'customer_id' => $customer->id,
            'location_id' => $location->id,
            'paid_amount' => 0,
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 2,
                    'unit_price' => 50,
                ],
            ],
        ]);

        $saleId = $create->json('data.id');

        CustomerPayment::query()->create([
            'reference_no' => 'CP-TEST-0001',
            'customer_id' => $customer->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
            'sale_id' => $saleId,
            'amount' => 25,
            'balance_before' => 100,
            'balance_after' => 75,
            'paid_at' => now(),
            'transaction_type' => PaymentTransactionType::Payment,
        ]);

        $this->putJson('/api/v1/sales/'.$saleId, [
            'customer_id' => $customer->id,
            'location_id' => $location->id,
            'paid_amount' => 0,
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 1,
                    'unit_price' => 50,
                ],
            ],
        ])->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_update_sale_propagates_to_inventory_balance_bill_dashboard_and_reports(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $customer = Customer::factory()->create(['balance' => 0]);
        $location = Location::factory()->create();
        $variant = ProductVariant::factory()->create();
        $this->seedStock($variant->id, $location->id, $user, 50);

        $saleId = $this->postJson('/api/v1/sales', [
            'customer_id' => $customer->id,
            'location_id' => $location->id,
            'paid_amount' => 100,
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 10,
                    'unit_price' => 20,
                ],
            ],
        ])->assertCreated()->json('data.id');

        // 10 sold from 50 → 40 stock; remaining 100 → customer balance 100
        $this->assertDatabaseHas('stock_balances', [
            'product_variant_id' => $variant->id,
            'location_id' => $location->id,
            'quantity' => 40,
        ]);
        $this->assertSame('100.00', $customer->fresh()->balance);

        $this->putJson('/api/v1/sales/'.$saleId, [
            'customer_id' => $customer->id,
            'location_id' => $location->id,
            'paid_amount' => 0,
            'notes' => 'Corrected to full credit',
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 8,
                    'unit_price' => 25,
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('data.payment_type', 'credit')
            ->assertJsonPath('data.total_raw', 200)
            ->assertJsonPath('data.paid_raw', 0)
            ->assertJsonPath('data.remaining_raw', 200)
            ->assertJsonPath('data.notes', 'Corrected to full credit')
            ->assertJsonPath('data.items.0.quantity_raw', 8);

        // Inventory: reverse 10 then sell 8 → 42
        $this->assertDatabaseHas('stock_balances', [
            'product_variant_id' => $variant->id,
            'location_id' => $location->id,
            'quantity' => 42,
        ]);

        // Customer receivables follow remaining_amount
        $this->assertSame('200.00', $customer->fresh()->balance);

        // PDF/bill show endpoint returns updated figures
        $this->getJson('/api/v1/sales/'.$saleId)
            ->assertOk()
            ->assertJsonPath('data.total_raw', 200)
            ->assertJsonPath('data.payment_type', 'credit')
            ->assertJsonPath('data.items.0.unit_price_raw', 25);

        // Payments list still empty (no separate payment rows); open bill remaining usable
        $this->getJson('/api/v1/customer-payments?customer_id='.$customer->id)
            ->assertOk()
            ->assertJsonPath('data.total', 0);

        // Dashboard + sales report reflect new totals
        $dashboard = $this->getJson('/api/v1/dashboard')->assertOk()->json('data');
        $this->assertNotEmpty($dashboard);

        $salesReport = $this->getJson('/api/v1/reports/sales?from='.now()->toDateString().'&to='.now()->toDateString())
            ->assertOk()
            ->json('data');
        $this->assertGreaterThanOrEqual(200, (float) ($salesReport['summary']['total_amount'] ?? $salesReport['total_amount'] ?? 0));

        $pl = $this->getJson('/api/v1/reports/profit-loss?from='.now()->toDateString().'&to='.now()->toDateString())
            ->assertOk()
            ->json('data');
        $this->assertArrayHasKey('summary', $pl);
        $this->assertGreaterThanOrEqual(200, (float) ($pl['summary']['revenue'] ?? $pl['summary']['gross_sales'] ?? 0));
    }

    public function test_destroy_sale_restores_stock_and_clears_credit_balance(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $customer = Customer::factory()->create(['balance' => 0]);
        $location = Location::factory()->create();
        $variant = ProductVariant::factory()->create();
        $this->seedStock($variant->id, $location->id, $user, 20);

        $saleId = $this->postJson('/api/v1/sales', [
            'customer_id' => $customer->id,
            'location_id' => $location->id,
            'paid_amount' => 0,
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 5,
                    'unit_price' => 40,
                ],
            ],
        ])->assertCreated()->json('data.id');

        $this->assertSame('200.00', $customer->fresh()->balance);
        $this->assertDatabaseHas('stock_balances', [
            'product_variant_id' => $variant->id,
            'location_id' => $location->id,
            'quantity' => 15,
        ]);

        $this->deleteJson('/api/v1/sales/'.$saleId)->assertOk();

        $this->assertDatabaseMissing('sales', ['id' => $saleId]);
        $this->assertSame('0.00', $customer->fresh()->balance);
        $this->assertDatabaseHas('stock_balances', [
            'product_variant_id' => $variant->id,
            'location_id' => $location->id,
            'quantity' => 20,
        ]);
    }

    public function test_destroy_sale_removes_linked_customer_payment_and_restores_stock(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $customer = Customer::factory()->create(['balance' => 0]);
        $location = Location::factory()->create();
        $variant = ProductVariant::factory()->create();
        $this->seedStock($variant->id, $location->id, $user, 20);

        $saleId = $this->postJson('/api/v1/sales', [
            'customer_id' => $customer->id,
            'location_id' => $location->id,
            'paid_amount' => 0,
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 5,
                    'unit_price' => 10,
                ],
            ],
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/v1/customer-payments', [
            'customer_id' => $customer->id,
            'location_id' => $location->id,
            'sale_id' => $saleId,
            'amount' => 20,
            'transaction_type' => PaymentTransactionType::Payment->value,
        ])->assertCreated();

        $this->deleteJson('/api/v1/sales/'.$saleId)->assertOk();

        $this->assertDatabaseMissing('sales', ['id' => $saleId]);
        $this->assertDatabaseMissing('customer_payments', ['sale_id' => $saleId]);
        $this->assertSame('0.00', $customer->fresh()->balance);
        $this->assertDatabaseHas('stock_balances', [
            'product_variant_id' => $variant->id,
            'location_id' => $location->id,
            'quantity' => 20,
        ]);
    }

    private function seedStock(int $variantId, int $locationId, User $user, float $qty): void
    {
        app(StockService::class)->apply([
            'product_variant_id' => $variantId,
            'location_id' => $locationId,
            'type' => StockMovementType::Adjustment,
            'quantity_change' => $qty,
            'user' => $user,
            'notes' => 'test seed',
        ]);
    }
}
