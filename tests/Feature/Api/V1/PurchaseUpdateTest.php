<?php

namespace Tests\Feature\Api\V1;

use App\Models\Location;
use App\Models\ProductVariant;
use App\Models\StockBalance;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PurchaseUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_update_purchase_recomputes_totals_and_stock(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $supplier = Supplier::factory()->create(['balance' => 0]);
        $location = Location::factory()->create();
        $variant = ProductVariant::factory()->create();

        $create = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'location_id' => $location->id,
            'paid_amount' => 0,
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 10,
                    'unit_price' => 5,
                ],
            ],
        ]);

        $purchaseId = $create->json('data.id');

        $this->putJson('/api/v1/purchases/'.$purchaseId, [
            'supplier_id' => $supplier->id,
            'location_id' => $location->id,
            'paid_amount' => 30,
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 8,
                    'unit_price' => 5,
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('data.total_amount', '40.00')
            ->assertJsonPath('data.paid_amount', '30.00')
            ->assertJsonPath('data.remaining_amount', '10.00');

        $this->assertSame(8.0, (float) StockBalance::query()->first()->quantity);
        $this->assertSame('10.00', $supplier->fresh()->balance);
    }

    public function test_update_purchase_paid_only_works_after_stock_was_sold(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $supplier = Supplier::factory()->create(['balance' => 0]);
        $location = Location::factory()->create();
        $variant = ProductVariant::factory()->create();

        $create = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'location_id' => $location->id,
            'paid_amount' => 0,
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 25,
                    'unit_price' => 1440,
                ],
            ],
        ]);

        $purchaseId = $create->json('data.id');

        // Sell almost all stock so a stock reverse on paid-edit would previously 500.
        StockBalance::query()->where([
            'product_variant_id' => $variant->id,
            'location_id' => $location->id,
        ])->update(['quantity' => 0.09]);

        $this->putJson('/api/v1/purchases/'.$purchaseId, [
            'supplier_id' => $supplier->id,
            'location_id' => $location->id,
            'paid_amount' => 30000,
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 25,
                    'unit_price' => 1440,
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('data.paid_raw', 30000)
            ->assertJsonPath('data.remaining_raw', 6000);

        $this->assertSame(0.09, (float) StockBalance::query()->first()->quantity);
        $this->assertSame('6000.00', $supplier->fresh()->balance);
    }

    public function test_destroy_purchase_reverses_stock_and_clears_payable(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $supplier = Supplier::factory()->create(['balance' => 0]);
        $location = Location::factory()->create();
        $variant = ProductVariant::factory()->create();

        $purchaseId = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'location_id' => $location->id,
            'paid_amount' => 0,
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 10,
                    'unit_price' => 5,
                ],
            ],
        ])->assertCreated()->json('data.id');

        $this->assertSame('50.00', $supplier->fresh()->balance);
        $this->assertSame(10.0, (float) StockBalance::query()->first()->quantity);

        $this->deleteJson('/api/v1/purchases/'.$purchaseId)->assertOk();

        $this->assertDatabaseMissing('purchases', ['id' => $purchaseId]);
        $this->assertSame('0.00', $supplier->fresh()->balance);
        $this->assertSame(0.0, (float) StockBalance::query()->first()->quantity);
    }
}
