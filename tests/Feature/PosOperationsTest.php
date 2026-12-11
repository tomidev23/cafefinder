<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class PosOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['pos.tax_basis_points' => '500']);
    }

    public function test_held_order_is_shared_in_the_same_cafe_and_repriced_once_at_checkout(): void
    {
        [$cafe, $cashier, $item] = $this->fixture();
        $zone = DB::table('table_zones')->insertGetId(['cafe_id' => $cafe->id, 'name' => 'Indoor']);
        $table = DB::table('cafe_tables')->insertGetId(['zone_id' => $zone, 'table_number' => '02', 'capacity' => 2]);
        $details = [...$this->cart($item), 'table_id' => $table, 'note' => 'Tanpa gula'];
        $peer = $this->createCashier($cafe);
        $outsider = $this->createCashier(Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create());

        $hold = $this->actingAsWithCashierSession($cashier)->postJson(route('pos.held.store'), [
            ...$details, 'total_amount' => 1, 'cafe_id' => $outsider->cafe_id,
        ])->assertCreated()
            ->assertJsonPath('tableId', $table)
            ->assertJsonPath('note', 'Tanpa gula')
            ->assertJsonPath('totalMinor', 2100000)
            ->assertJsonPath('items.0.quantity', 2)->json();
        $id = $hold['id'];
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('orders', ['id' => $id, 'cafe_id' => $cafe->id, 'status' => 'held', 'pos_session_id' => null]);

        $this->actingAsWithCashierSession($outsider)->getJson(route('pos.held.show', $id))->assertNotFound();
        $this->getJson(route('pos.held.index', ['cafe_id' => $cafe->id]))->assertJsonCount(0, 'data');
        $outsiderShift = $this->openShift();
        $this->postJson(route('pos.checkout'), $this->payment($details, $outsiderShift, $id))->assertNotFound();

        $this->actingAsWithCashierSession($peer)->getJson(route('pos.held.index'))->assertJsonPath('data.0.id', $id);
        $this->getJson(route('pos.held.show', $id))->assertExactJson($hold);
        $this->getJson(route('pos.transactions'))->assertJsonCount(0, 'data');
        $peerShift = $this->openShift();

        DB::table('menu_items')->where('id', $item)->update(['price' => '11000.50']);
        $payload = $this->payment($details, $peerShift, $id);
        $this->postJson(route('pos.checkout'), $payload)->assertUnprocessable()->assertJsonValidationErrors('expected_total_minor');
        $this->postJson(route('pos.checkout'), [...$payload, 'note' => 'Diubah'])->assertConflict();
        $this->assertDatabaseHas('order_items', ['order_id' => $id, 'unit_price' => '10000.00']);

        $payload['expected_total_minor'] = 2310105;
        $receipt = $this->postJson(route('pos.checkout'), $payload)->assertCreated()->assertJsonPath('receipt.totals.totalMinor', 2310105)->json('receipt');
        $this->postJson(route('pos.checkout'), $payload)->assertOk()->assertJsonPath('receipt', $receipt);
        $this->getJson(route('pos.held.show', $id))->assertNotFound();

        $this->actingAsWithCashierSession($cashier);
        $originalShift = $this->openShift();
        $differentAttempt = $this->payment($details, $originalShift, $id);
        $this->postJson(route('pos.checkout'), $differentAttempt)->assertConflict();
        $this->getJson(route('pos.checkout.recover', ['reference' => $differentAttempt['idempotency_key'], 'held_order_id' => $id]))
            ->assertOk()->assertJsonPath('heldUnavailable', true)->assertJsonPath('receipt', null);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('orders', ['id' => $id, 'cashier_id' => $peer->id, 'pos_session_id' => $peerShift, 'status' => 'completed']);
        $this->assertDatabaseHas('order_items', ['order_id' => $id, 'quantity' => 2, 'unit_price' => '11000.50']);
    }

    public function test_history_is_paginated_filtered_and_print_uses_persisted_amounts(): void
    {
        [$cafe, $cashier, $item] = $this->fixture();
        $this->actingAsWithCashierSession($cashier);
        $shift = $this->openShift();
        $firstReceipt = $this->postJson(route('pos.checkout'), $this->payment($this->cart($item), $shift))->assertCreated()->json('receipt');
        $id = DB::table('orders')->where('order_code', $firstReceipt['orderId'])->value('id');
        $date = now()->subDay()->toDateString();
        DB::table('orders')->where('id', $id)->update(['ordered_at' => $date.' 10:00:00']);

        for ($index = 0; $index < 15; $index++) {
            $this->postJson(route('pos.checkout'), $this->payment($this->cart($item), $shift))->assertCreated();
        }

        DB::table('menu_items')->where('id', $item)->update(['price' => '23000.99']);
        $this->getJson(route('pos.transactions'))->assertOk()->assertJsonPath('total', 16)->assertJsonCount(15, 'data');
        $this->getJson(route('pos.transactions', ['page' => 2]))->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->getJson(route('pos.transactions', ['date' => $date, 'method' => 'cash', 'status' => 'paid']))
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.cashier', $cashier->name)
            ->assertJsonPath('data.0.totalMinor', 2100000)->assertJsonMissingPath('data.0.authorization_code');
        $this->getJson(route('pos.transactions', ['method' => 'qris']))->assertJsonCount(0, 'data');
        $this->getJson(route('pos.transactions', ['status' => 'unknown']))->assertUnprocessable();

        $this->getJson(route('pos.receipt', $id))->assertJsonPath('receipt', $firstReceipt);
        $this->getJson(route('pos.receipt', $id))->assertJsonPath('receipt', $firstReceipt);
        $this->getJson(route('pos.receipt', '99999999999999999999999'))->assertNotFound();
        $this->assertDatabaseCount('orders', 16);
        $this->assertDatabaseCount('payments', 16);
        $this->actingAsWithCashierSession($this->createCashier($cafe, ['transactions']))->getJson(route('pos.receipt', $id))->assertForbidden();

        $outsider = $this->createCashier(Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create());
        $this->actingAsWithCashierSession($outsider)->getJson(route('pos.receipt', $id))->assertNotFound();
        $this->getJson(route('pos.transactions', ['cafe_id' => $cafe->id]))->assertJsonCount(0, 'data');

        DB::table('payments')->where('order_id', $id)->update(['status' => 'refunded']);
        $this->actingAsWithCashierSession($cashier)->getJson(route('pos.receipt', $id))->assertNotFound();
    }

    public function test_checkout_recovery_is_scoped_and_replay_survives_shift_closure(): void
    {
        [$cafe, $cashier, $item] = $this->fixture();
        $this->actingAsWithCashierSession($cashier);
        $shift = $this->openShift();
        $payload = $this->payment($this->cart($item), $shift);
        $url = route('pos.checkout.recover', $payload['idempotency_key']);
        $this->getJson($url)->assertOk()->assertJsonPath('receipt', null);

        $this->postJson(route('pos.checkout'), $payload)->assertCreated();
        $this->postJson(route('pos.shift.close', $shift), ['counted_cash' => '22000'])->assertOk();
        $this->post(route('logout'))->assertRedirect();
        $this->actingAsWithCashierSession($cashier)->getJson($url)->assertOk()
            ->assertJsonPath('receipt.totals.totalMinor', 2100000)
            ->assertJsonPath('receipt.cashChangeMinor', 900000);
        $this->postJson(route('pos.checkout'), $payload)->assertOk()->assertJsonPath('replayed', true);
        $this->assertDatabaseCount('payments', 1);

        $peer = $this->createCashier($cafe);
        $this->actingAsWithCashierSession($peer)->getJson($url)->assertOk()->assertJsonPath('receipt', null);
        $this->getJson(route('pos.checkout.recover', 'not-a-uuid'))->assertNotFound();
    }

    public function test_shifts_prevent_duplicate_opens_and_reject_foreign_or_closed_shift_ids(): void
    {
        [$cafe, $cashier, $item] = $this->fixture();
        $this->actingAsWithCashierSession($cashier)->getJson(route('pos.shift.show'))->assertJsonPath('shift', null);
        $this->postJson(route('pos.checkout'), $this->payment($this->cart($item), 1))->assertUnprocessable();
        $shift = $this->openShift('1000');
        $this->postJson(route('pos.shift.open'), ['opening_float' => '1000.00'])->assertJsonPath('shift.id', $shift);
        $this->postJson(route('pos.shift.open'), ['opening_float' => '2000'])->assertConflict();
        $this->assertDatabaseCount('pos_sessions', 1);

        $peer = $this->createCashier($cafe);
        $this->actingAsWithCashierSession($peer)->postJson(route('pos.shift.close', $shift), ['counted_cash' => '0'])->assertNotFound();
        $this->postJson(route('pos.checkout'), $this->payment($this->cart($item), $shift))->assertUnprocessable();
        $this->actingAsWithCashierSession($this->createCashier(Cafe::factory()->for(User::factory()->state(['role' => 'owner']), 'owner')->create()))
            ->postJson(route('pos.shift.close', $shift), ['counted_cash' => '0'])->assertNotFound();

        $this->actingAsWithCashierSession($cashier)->post(route('logout'))->assertRedirect();
        $this->actingAsWithCashierSession($cashier)->getJson(route('pos.shift.show'))->assertJsonPath('shift.id', $shift);
        $this->postJson(route('pos.held.store'), $this->cart($item))->assertCreated();
        $this->postJson(route('pos.checkout'), $this->payment($this->cart($item), $shift))->assertCreated();
        $this->getJson(route('pos.shift.show'))->assertJsonPath('shift.transactionCount', 1)
            ->assertJsonPath('shift.cashSalesMinor', 2100000)->assertJsonPath('shift.expectedCashMinor', 2200000);
        $this->postJson(route('pos.shift.close', $shift), ['counted_cash' => '21999.99'])->assertOk()
            ->assertJsonPath('shift.status', 'closed')->assertJsonPath('shift.varianceMinor', -1);
        $this->postJson(route('pos.shift.close', $shift), ['counted_cash' => '21999.99'])->assertOk()->assertJsonPath('shift.varianceMinor', -1);
        $this->postJson(route('pos.shift.close', $shift), ['counted_cash' => '1'])->assertConflict();
        $this->postJson(route('pos.checkout'), $this->payment($this->cart($item), $shift))->assertUnprocessable();
        $this->getJson(route('pos.shift.show'))->assertJsonPath('shift', null)->assertJsonPath('lastClosed.varianceMinor', -1);
        $this->assertNotSame($shift, $this->openShift());
    }

    public function test_held_order_rolls_back_to_its_unpaid_state_after_a_payment_failure(): void
    {
        [, $cashier, $item] = $this->fixture();
        $this->actingAsWithCashierSession($cashier);
        $shift = $this->openShift();
        $id = $this->postJson(route('pos.held.store'), $this->cart($item))->assertCreated()->json('id');
        $payload = $this->payment($this->cart($item), $shift, $id);
        $rejectWrite = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$rejectWrite): void {
            if ($rejectWrite && str_starts_with(strtolower($sql), 'insert') && str_contains($sql, 'payments')) {
                $rejectWrite = false;

                throw new RuntimeException('Simulated payment write failure.');
            }
        });

        $this->postJson(route('pos.checkout'), $payload)->assertServerError();
        $this->assertDatabaseHas('orders', ['id' => $id, 'status' => 'held', 'pos_session_id' => null]);
        $this->assertDatabaseHas('order_items', ['order_id' => $id, 'unit_price' => '10000.00']);
        $this->assertDatabaseCount('payments', 0);
        $this->postJson(route('pos.checkout'), $payload)->assertCreated();
    }

    public function test_owner_and_unprivileged_cashier_cannot_run_pos_operations(): void
    {
        [$cafe, , $item] = $this->fixture();
        $this->actingAs($cafe->owner)->getJson(route('pos.transactions'))->assertForbidden();
        $this->postJson(route('pos.shift.open'), ['opening_float' => '0'])->assertForbidden();
        $this->actingAsWithCashierSession($this->createCashier($cafe, ['receipt']))
            ->postJson(route('pos.held.store'), $this->cart($item))->assertForbidden();
        $this->getJson(route('pos.shift.show'))->assertForbidden();
        $this->getJson(route('pos.checkout.recover', Str::uuid()))->assertForbidden();
    }

    public function test_owner_deletion_preserves_referenced_staff_and_menu_items(): void
    {
        [$cafe, $cashier, $item] = $this->fixture();
        $this->actingAsWithCashierSession($cashier);
        $this->openShift();
        $this->postJson(route('pos.held.store'), $this->cart($item))->assertCreated();

        $this->actingAs($cafe->owner)->deleteJson(route('owner.cashiers.destroy', $cashier->staff_code))
            ->assertUnprocessable()->assertJsonValidationErrors('cashier');
        $this->deleteJson(route('owner.menu.destroy', $item))->assertRedirect();
        $this->assertDatabaseHas('users', ['id' => $cashier->id]);
        $this->assertNotNull(DB::table('menu_items')->where('id', $item)->value('archived_at'));
    }

    /** @return array{Cafe, User, int} */
    private function fixture(): array
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $item = DB::table('menu_items')->insertGetId([
            'cafe_id' => $cafe->id,
            'name' => 'Kopi',
            'price' => '10000.00',
            'in_stock' => true,
        ]);

        return [$cafe, $this->createCashier($cafe), $item];
    }

    /** @param list<string> $permissions */
    private function createCashier(Cafe $cafe, array $permissions = ['transactions', 'receipt']): User
    {
        return User::factory()->for($cafe, 'cafe')->unverified()->create([
            'role' => 'cashier',
            'staff_code' => Str::upper(Str::random(8)),
            'cashier_pin' => Hash::make('123456'),
            'pos_permissions' => $permissions,
        ]);
    }

    private function openShift(string $opening = '0'): int
    {
        return $this->postJson(route('pos.shift.open'), ['opening_float' => $opening])->assertOk()->json('shift.id');
    }

    private function cart(int $item): array
    {
        return ['order_type' => 'dine-in', 'items' => [['menu_item_id' => $item, 'quantity' => 2]]];
    }

    private function payment(array $cart, int $shift, ?int $held = null): array
    {
        return [
            ...$cart,
            'pos_session_id' => $shift,
            'held_order_id' => $held,
            'payment_method' => 'cash',
            'cash_confirmed' => true,
            'cash_received' => '30000',
            'expected_total_minor' => 2100000,
            'idempotency_key' => (string) Str::uuid(),
        ];
    }
}
