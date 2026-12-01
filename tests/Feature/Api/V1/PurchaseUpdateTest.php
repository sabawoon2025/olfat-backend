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
}
