<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class PosCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private int $shiftId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['pos.tax_basis_points' => '1000']);
    }

    public function test_cash_checkout_persists_totals_and_returns_the_server_receipt(): void
    {
        [$cafe, $cashier, $menuItemId] = $this->fixture();
        $tableId = $this->createTable($cafe);
        $payload = [...$this->payload($menuItemId), 'order_type' => 'dine-in', 'table_id' => $tableId, 'note' => 'Tanpa sedotan'];

        $receipt = $this->actingAsWithCashierSession($cashier)->postJson(route('pos.checkout'), $payload)
            ->assertCreated()
            ->assertJsonPath('replayed', false)
            ->assertJsonPath('receipt.paymentStatus', 'paid')
            ->assertJsonPath('receipt.totals.subtotalMinor', 1250005)
            ->assertJsonPath('receipt.totals.taxMinor', 125001)
            ->assertJsonPath('receipt.totals.totalMinor', 1375006)
            ->assertJsonPath('receipt.cashReceivedMinor', 1500010)
            ->assertJsonPath('receipt.cashChangeMinor', 125004)
            ->assertJsonPath('receipt.items.0.unitPriceMinor', 1250005)
            ->assertJsonPath('receipt.table', 'Meja #02 (Indoor)')
            ->json('receipt');

        $this->assertStringStartsWith('POS-', $receipt['orderId']);
        $orderId = DB::table('orders')->where('order_code', $receipt['orderId'])->value('id');
        $this->assertDatabaseHas('orders', [
            'id' => $orderId,
            'cafe_id' => $cafe->id,
            'cashier_id' => $cashier->id,
            'pos_session_id' => $this->shiftId,
            'table_id' => $tableId,
            'status' => 'completed',
            'subtotal' => '12500.05',
            'discount_amount' => '0.00',
            'tax_amount' => '1250.01',
            'total_amount' => '13750.06',
        ]);
        $this->assertDatabaseHas('order_items', [
            'order_id' => $orderId,
            'menu_item_id' => $menuItemId,
            'quantity' => 1,
            'unit_price' => '12500.05',
            'total_price' => '12500.05',
        ]);
        $this->assertDatabaseHas('payments', [
            'order_id' => $orderId,
            'method' => 'cash',
            'amount' => '13750.06',
            'cash_received' => '15000.10',
            'status' => 'paid',
            'authorization_code' => null,
        ]);
    }

    public function test_cash_below_the_server_total_cannot_create_any_records(): void
    {
        [, $cashier, $menuItemId] = $this->fixture();

        $this->actingAsWithCashierSession($cashier)->postJson(route('pos.checkout'), [
            ...$this->payload($menuItemId),
            'cash_received' => '13750.05',
        ])->assertUnprocessable()->assertJsonValidationErrors('cash_received');

        $this->assertNoSale();
    }

    public function test_checkout_uses_current_database_prices_and_ignores_client_monetary_fields(): void
    {
        [, $cashier, $menuItemId] = $this->fixture();
        $this->actingAsWithCashierSession($cashier)->postJson(route('pos.checkout'), [
            ...$this->payload($menuItemId),
            'items' => [['menu_item_id' => $menuItemId, 'quantity' => 1, 'price' => 1]],
            'subtotal' => 1,
            'total' => 1,
            'discount_amount' => 1000,
            'tax_amount' => 0,
        ])->assertCreated()->assertJsonPath('receipt.totals.totalMinor', 1375006);

        $this->assertDatabaseHas('payments', ['amount' => '13750.06']);
        $this->assertDatabaseHas('orders', ['discount_amount' => '0.00']);
    }

    public function test_checkout_rejects_a_mismatched_confirmed_total_and_preserves_stock(): void
    {
        [, $cashier, $menuItemId] = $this->fixture();

        $this->actingAsWithCashierSession($cashier)->postJson(route('pos.checkout'), [
            ...$this->payload($menuItemId),
            'expected_total_minor' => 100,
        ])->assertUnprocessable()->assertJsonValidationErrors('expected_total_minor');

        $this->assertNoSale();
        $this->assertDatabaseHas('menu_items', ['id' => $menuItemId, 'in_stock' => true]);
    }

    #[TestWith(['unavailable'])]
    #[TestWith(['different cafe'])]
    public function test_checkout_rejects_items_outside_the_available_cafe_catalog(string $scenario): void
    {
        [$cafe, $cashier] = $this->fixture();
        $offeredCafe = $scenario === 'different cafe' ? Cafe::factory()->create() : $cafe;
        $menuItemId = DB::table('menu_items')->insertGetId([
            'cafe_id' => $offeredCafe->id,
            'name' => 'Other item',
            'price' => '12500.05',
            'in_stock' => $scenario !== 'unavailable',
        ]);

        $this->actingAsWithCashierSession($cashier)->postJson(route('pos.checkout'), $this->payload($menuItemId))
            ->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->assertNoSale();
    }

    public function test_checkout_rejects_a_table_from_another_cafe(): void
    {
        [, $cashier, $menuItemId] = $this->fixture();
        $tableId = $this->createTable(Cafe::factory()->create());

        $this->actingAsWithCashierSession($cashier)->postJson(route('pos.checkout'), [
            ...$this->payload($menuItemId),
            'order_type' => 'dine-in',
            'table_id' => $tableId,
        ])->assertUnprocessable()->assertJsonValidationErrors('table_id');

        $this->assertNoSale();
    }

    #[TestWith(['cashier'])]
    #[TestWith(['owner'])]
    #[TestWith(['visitor'])]
    public function test_checkout_requires_transactions_permission_and_a_cashier_role(string $role): void
    {
        [$cafe, , $menuItemId] = $this->fixture();
        $actor = User::factory()->for($cafe, 'cafe')->create([
            'role' => $role,
            'cashier_pin' => $role === 'cashier' ? Hash::make('123456') : null,
            'pos_permissions' => ['receipt'],
        ]);

        if ($role === 'owner') {
            $cafe->owner()->associate($actor)->save();
        }

        $this->actingAsWithCashierSession($actor)->postJson(route('pos.checkout'), $this->payload($menuItemId))
            ->assertForbidden();

        $this->assertNoSale();
    }

    #[TestWith(['qris'])]
    #[TestWith(['card'])]
    public function test_unconfirmed_electronic_payments_are_not_recorded(string $method): void
    {
        [, $cashier, $menuItemId] = $this->fixture();

        $this->actingAsWithCashierSession($cashier)->postJson(route('pos.checkout'), [
            ...$this->payload($menuItemId), 'payment_method' => $method,
        ])->assertUnprocessable()->assertJsonValidationErrors('payment_method');

        $this->assertNoSale();
    }

    public function test_checkout_requires_confirmation_and_a_valid_line_quantity(): void
    {
        [, $cashier, $menuItemId] = $this->fixture();

        $this->actingAsWithCashierSession($cashier)->postJson(route('pos.checkout'), [
            ...$this->payload($menuItemId),
            'cash_confirmed' => false,
            'items' => [['menu_item_id' => $menuItemId, 'quantity' => 0]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['cash_confirmed', 'items.0.quantity']);

        $this->assertNoSale();
    }

    public function test_checkout_requires_an_explicit_tax_configuration(): void
    {
        config(['pos.tax_basis_points' => null]);
        [, $cashier, $menuItemId] = $this->fixture();

        $this->actingAsWithCashierSession($cashier)->postJson(route('pos.checkout'), $this->payload($menuItemId))
            ->assertServiceUnavailable();

        $this->assertNoSale();
    }

    public function test_duplicate_submission_replays_the_saved_receipt_and_rejects_a_changed_payload(): void
    {
        [, $cashier, $menuItemId] = $this->fixture();
        $payload = $this->payload($menuItemId);
        $receipt = $this->actingAsWithCashierSession($cashier)->postJson(route('pos.checkout'), $payload)
            ->assertCreated()->json('receipt');

        DB::table('menu_items')->where('id', $menuItemId)->update(['price' => '18000.00', 'in_stock' => false]);
        config(['pos.tax_basis_points' => '0']);

        $this->postJson(route('pos.checkout'), $payload)
            ->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('receipt', $receipt);
        $this->postJson(route('pos.checkout'), [...$payload, 'cash_received' => '16000'])
            ->assertConflict();

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_payment_write_failure_rolls_back_orders_and_items_and_allows_retry(): void
    {
        [, $cashier, $menuItemId] = $this->fixture();
        $payload = $this->payload($menuItemId);
        $rejectWrite = true;
        DB::connection()->beforeExecuting(function (string $query) use (&$rejectWrite): void {
            if ($rejectWrite && str_starts_with(strtolower($query), 'insert') && str_contains($query, 'payments')) {
                $rejectWrite = false;

                throw new RuntimeException('Simulated payment write failure.');
            }
        });

        $this->actingAsWithCashierSession($cashier)->postJson(route('pos.checkout'), $payload)
            ->assertServerError();
        $this->assertNoSale();

        $this->postJson(route('pos.checkout'), $payload)->assertCreated();
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseCount('payments', 1);
    }

    /** @return array{Cafe, User, int} */
    private function fixture(): array
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['store_code' => 'CF-CHECKOUT']);
        $cashier = User::factory()->for($cafe, 'cafe')->unverified()->create([
            'role' => 'cashier',
            'cashier_pin' => Hash::make('123456'),
            'pos_permissions' => ['transactions'],
        ]);
        $this->shiftId = DB::table('pos_sessions')->insertGetId([
            'cafe_id' => $cafe->id,
            'cashier_id' => $cashier->id,
            'terminal' => 'POS Terminal',
            'opened_at' => now(),
        ]);
        $menuItemId = DB::table('menu_items')->insertGetId([
            'cafe_id' => $cafe->id,
            'name' => 'Kopi Tunai',
            'price' => '12500.05',
            'in_stock' => true,
        ]);

        return [$cafe, $cashier, $menuItemId];
    }

    private function createTable(Cafe $cafe): int
    {
        $zoneId = DB::table('table_zones')->insertGetId(['cafe_id' => $cafe->id, 'name' => 'Indoor']);

        return DB::table('cafe_tables')->insertGetId([
            'zone_id' => $zoneId,
            'table_number' => '02',
            'capacity' => 2,
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(int $menuItemId): array
    {
        return [
            'idempotency_key' => (string) Str::uuid(),
            'pos_session_id' => $this->shiftId,
            'payment_method' => 'cash',
            'cash_confirmed' => true,
            'cash_received' => '15000.10',
            'expected_total_minor' => 1375006,
            'order_type' => 'take-away',
            'items' => [['menu_item_id' => $menuItemId, 'quantity' => 1]],
        ];
    }

    private function assertNoSale(): void
    {
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('payments', 0);
    }
}
