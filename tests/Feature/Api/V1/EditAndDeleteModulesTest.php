<?php

namespace Tests\Feature\Api\V1;

use App\Enums\ExternalDebtDirection;
use App\Enums\StockMovementType;
use App\Models\Customer;
use App\Models\DamagedStock;
use App\Models\ExternalParty;
use App\Models\Location;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\User;
use App\Models\Worker;
use App\Services\Stock\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EditAndDeleteModulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_payment_can_be_updated_with_credit_type(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $customer = Customer::factory()->create(['balance' => 300]);
        $location = Location::factory()->create();
        $sale = Sale::factory()->create([
            'customer_id' => $customer->id,
            'location_id' => $location->id,
            'total_amount' => 300,
            'paid_amount' => 0,
            'remaining_amount' => 300,
            'payment_type' => 'credit',
        ]);

        $paymentId = $this->postJson('/api/v1/customer-payments', [
            'customer_id' => $customer->id,
            'location_id' => $location->id,
            'sale_id' => $sale->id,
            'amount' => 100,
        ])->assertCreated()->json('data.id');

        $this->putJson('/api/v1/customer-payments/'.$paymentId, [
            'customer_id' => $customer->id,
            'location_id' => $location->id,
            'sale_id' => $sale->id,
            'amount' => 80,
            'transaction_type' => 'credit',
            'notes' => 'Corrected entry',
        ])
            ->assertOk()
            ->assertJsonPath('data.amount', '80.00')
            ->assertJsonPath('data.transaction_type', 'credit');

        $this->assertSame('80.00', (string) $sale->fresh()->paid_amount);
        $this->assertSame('220.00', (string) $sale->fresh()->remaining_amount);

        // Increasing the amount after reverse must use rebuilt party balance.
        $this->putJson('/api/v1/customer-payments/'.$paymentId, [
            'customer_id' => $customer->id,
            'location_id' => $location->id,
            'sale_id' => $sale->id,
            'amount' => 150,
            'transaction_type' => 'payment',
        ])
            ->assertOk()
            ->assertJsonPath('data.amount', '150.00');

        $this->assertSame('150.00', (string) $sale->fresh()->paid_amount);
        $this->assertSame('150.00', (string) $sale->fresh()->remaining_amount);
    }

    public function test_external_debt_update_can_change_paid_and_remaining(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $party = ExternalParty::factory()->create();
        $location = Location::factory()->create();
        $debtId = $this->postJson('/api/v1/external-debts', [
            'external_party_id' => $party->id,
            'direction' => ExternalDebtDirection::PersonOwes->value,
            'reason' => 'Loan',
            'original_amount' => 500,
            'paid_amount' => 50,
            'location_id' => $location->id,
        ])->assertCreated()->json('data.id');

        $this->putJson('/api/v1/external-debts/'.$debtId, [
            'direction' => ExternalDebtDirection::PersonOwes->value,
            'reason' => 'Loan',
            'original_amount' => 500,
            'paid_amount' => 200,
            'currency' => 'AFN',
        ])->assertOk()
            ->assertJsonPath('data.paid_amount', '200.00')
            ->assertJsonPath('data.remaining_amount', '300.00')
            ->assertJsonPath('data.status', 'open');
    }

    public function test_external_debt_destroy_deletes_payments_in_transaction(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $party = ExternalParty::factory()->create();
        $location = Location::factory()->create();
        $debtId = $this->postJson('/api/v1/external-debts', [
            'external_party_id' => $party->id,
            'direction' => ExternalDebtDirection::PersonOwes->value,
            'reason' => 'Loan',
            'original_amount' => 500,
            'location_id' => $location->id,
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/v1/external-debts/'.$debtId.'/payments', [
            'location_id' => $location->id,
            'amount' => 100,
        ])->assertCreated();

        $this->assertDatabaseCount('external_debt_payments', 1);

        $this->deleteJson('/api/v1/external-debts/'.$debtId)
            ->assertOk();

        $this->assertDatabaseMissing('external_debts', ['id' => $debtId]);
        $this->assertDatabaseCount('external_debt_payments', 0);
    }

    public function test_worker_destroy_blocked_when_payments_exist(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $worker = Worker::factory()->create();
        $this->postJson('/api/v1/worker-payments', [
            'worker_id' => $worker->id,
            'location_id' => Location::factory()->create()->id,
            'amount' => 50,
        ])->assertCreated();

        $this->deleteJson('/api/v1/workers/'.$worker->id)
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('workers', ['id' => $worker->id]);
    }

    public function test_worker_destroy_succeeds_without_payments(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $worker = Worker::factory()->create();

        $this->deleteJson('/api/v1/workers/'.$worker->id)->assertOk();
        $this->assertDatabaseMissing('workers', ['id' => $worker->id]);
    }

    public function test_damaged_stock_update_changes_quantity(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $variant = ProductVariant::factory()->create();
        $location = Location::factory()->create();
        $this->seedStock($variant->id, $location->id, $user, 10);

        $this->postJson('/api/v1/damaged-stocks', [
            'product_variant_id' => $variant->id,
            'location_id' => $location->id,
            'quantity' => 5,
            'reason' => 'Broken seal',
        ])->assertCreated();

        $record = DamagedStock::query()->firstOrFail();

        $this->putJson('/api/v1/damaged-stocks/'.$record->id, [
            'quantity' => 3,
            'reason' => 'Broken seal corrected',
        ])
            ->assertOk()
            ->assertJsonPath('data.quantity', '3.0000');

        $this->assertSame('3.0000', (string) $record->fresh()->quantity);
        $this->assertDatabaseHas('stock_balances', [
            'product_variant_id' => $variant->id,
            'location_id' => $location->id,
            'quantity' => 7,
        ]);
    }

    private function seedStock(int $variantId, int $locationId, User $user, float $qty): void
    {
        app(StockService::class)->apply([
            'product_variant_id' => $variantId,
            'location_id' => $locationId,
            'type' => StockMovementType::Adjustment,
            'quantity_change' => $qty,
            'unit' => null,
            'quantity_in_unit' => $qty,
            'user' => $user,
            'notes' => 'Test seed',
        ]);
    }
}
