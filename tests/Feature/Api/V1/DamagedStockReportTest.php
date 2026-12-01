<?php

namespace Tests\Feature\Api\V1;

use App\Enums\StockMovementType;
use App\Models\DamagedStock;
use App\Models\Location;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Stock\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DamagedStockReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_damaged_stock_report_returns_ok_when_empty(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/reports/damaged-stock')
            ->assertOk()
            ->assertJsonPath('data.summary.records_count', 0)
            ->assertJsonPath('data.records', []);
    }

    public function test_damaged_stock_report_lists_records_and_summary(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $location = Location::factory()->create();
        $variant = ProductVariant::factory()->create(['base_unit' => 'kg']);
        $this->seedStock($variant->id, $location->id, $user, 10);

        $this->postJson('/api/v1/damaged-stocks', [
            'product_variant_id' => $variant->id,
            'location_id' => $location->id,
            'quantity' => 3,
            'reason' => 'Broken bag',
        ])->assertCreated();

        $this->assertSame(1, DamagedStock::query()->count());

        $this->getJson('/api/v1/reports/damaged-stock?location_id='.$location->id)
            ->assertOk()
            ->assertJsonPath('data.summary.records_count', 1)
            ->assertJsonPath('data.summary.total_quantity', 3)
            ->assertJsonCount(1, 'data.records');
    }

    private function seedStock(int $variantId, int $locationId, User $user, float $qty): void
    {
        app(StockService::class)->apply([
            'product_variant_id' => $variantId,
            'location_id' => $locationId,
            'type' => StockMovementType::Adjustment,
            'quantity_change' => $qty,
            'user' => $user,
        ]);
    }
}
