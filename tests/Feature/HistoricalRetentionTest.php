<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class HistoricalRetentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_archived_cafe_is_hidden_and_cannot_receive_pos_operations(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $cashier = User::factory()->for($cafe, 'cafe')->create([
            'role' => 'cashier', 'cashier_pin' => Hash::make('123456'), 'pos_permissions' => ['transactions'],
        ]);
        $this->actingAs($owner)->post(route('owner.cafe.archive'))->assertRedirect();
        $this->assertNotNull($cafe->fresh()->archived_at);
        $this->getJson(route('api.cafes.show', $cafe->id))->assertNotFound();
        $this->actingAsWithCashierSession($cashier)->postJson(route('pos.shift.open'), ['opening_float' => '0'])->assertUnauthorized();
        $this->assertDatabaseCount('pos_sessions', 0);
        $this->actingAs($owner)->get(route('dashboard.role', 'owner'))->assertOk();
    }

    public function test_open_shift_or_held_order_prevents_cafe_archive(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        DB::table('pos_sessions')->insert([
            'cafe_id' => $cafe->id, 'cashier_id' => User::factory()->for($cafe, 'cafe')->create(['role' => 'cashier'])->id,
            'terminal' => 'POS', 'status' => 'open', 'opened_at' => now(),
        ]);
        $this->actingAs($owner)->postJson(route('owner.cafe.archive'))->assertUnprocessable()->assertJsonValidationErrors('cafe');
        $this->assertNull($cafe->fresh()->archived_at);
    }

    public function test_paid_order_and_shift_foreign_keys_restrict_hard_deletion_on_mariadb(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite does not apply the changed foreign-key actions.');
        }

        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $cashier = User::factory()->for($cafe, 'cafe')->create(['role' => 'cashier']);
        $shift = DB::table('pos_sessions')->insertGetId([
            'cafe_id' => $cafe->id, 'cashier_id' => $cashier->id, 'terminal' => 'POS',
            'status' => 'closed', 'opened_at' => now(), 'closed_at' => now(),
        ]);
        $order = DB::table('orders')->insertGetId([
            'cafe_id' => $cafe->id, 'cashier_id' => $cashier->id, 'pos_session_id' => $shift,
            'order_code' => 'FK-HISTORY', 'order_type' => 'take-away', 'status' => 'completed',
            'subtotal' => '10000.00', 'total_amount' => '10000.00',
        ]);
        DB::table('payments')->insert(['order_id' => $order, 'method' => 'cash', 'status' => 'paid', 'amount' => '10000.00']);

        foreach ([
            fn () => DB::table('orders')->where('id', $order)->delete(),
            fn () => DB::table('pos_sessions')->where('id', $shift)->delete(),
            fn () => DB::table('cafes')->where('id', $cafe->id)->delete(),
        ] as $delete) {
            try {
                $delete();
                $this->fail('Historical parent deletion unexpectedly succeeded.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('foreign key', strtolower($exception->getMessage()));
            }
        }

        $this->assertDatabaseHas('payments', ['order_id' => $order, 'amount' => '10000.00']);
        $this->assertDatabaseHas('pos_sessions', ['id' => $shift]);
    }

    public function test_deactivated_owner_cannot_login_or_continue_an_active_session(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->delete(route('profile.destroy'), ['password' => 'password'])->assertRedirect('/');
        $this->assertNotNull($owner->fresh()->deactivated_at);
        $this->post(route('login'), ['email' => $owner->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->actingAs($owner->fresh())->get(route('profile.edit'))->assertRedirect();
    }

    public function test_owner_deactivation_suspends_cashier_operations_without_erasing_relationships(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $cashier = User::factory()->for($cafe, 'cafe')->create([
            'role' => 'cashier', 'cashier_pin' => Hash::make('123456'), 'pos_permissions' => ['transactions'],
        ]);

        $this->actingAs($owner)->delete(route('profile.destroy'), ['password' => 'password'])->assertRedirect('/');

        $this->assertDatabaseHas('cafes', ['id' => $cafe->id, 'owner_id' => $owner->id]);
        $this->assertNull($cashier->fresh()->deactivated_at);
        $this->actingAsWithCashierSession($cashier)->postJson(route('pos.shift.open'), ['opening_float' => '0'])->assertForbidden();
        $this->assertDatabaseCount('pos_sessions', 0);
    }

    public function test_owner_deactivation_waits_for_held_orders_and_pending_reservations(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $order = DB::table('orders')->insertGetId([
            'cafe_id' => $cafe->id, 'order_code' => 'HELD-OWNER', 'order_type' => 'take-away',
            'status' => 'held', 'subtotal' => '10000.00', 'total_amount' => '10000.00',
        ]);

        $this->actingAs($owner)->deleteJson(route('profile.destroy'), ['password' => 'password'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertNull($owner->fresh()->deactivated_at);

        DB::table('orders')->where('id', $order)->update(['status' => 'cancelled']);
        $reservation = DB::table('reservations')->insertGetId([
            'cafe_id' => $cafe->id, 'user_id' => User::factory()->create(['role' => 'visitor'])->id,
            'booking_code' => 'RES-OWNER', 'status' => 'pending', 'reservation_date' => today(),
            'time_slot' => '12:00:00', 'guests' => 2,
        ]);

        $this->actingAs($owner)->deleteJson(route('profile.destroy'), ['password' => 'password'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertNull($owner->fresh()->deactivated_at);
        $this->assertDatabaseHas('reservations', ['id' => $reservation, 'status' => 'pending']);
    }

    public function test_cashier_deactivation_preserves_shift_and_revokes_the_next_request(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $cashier = User::factory()->for($cafe, 'cafe')->create([
            'role' => 'cashier', 'staff_code' => 'CSR-RETENTION',
            'cashier_pin' => Hash::make('123456'), 'pos_permissions' => ['transactions'],
        ]);
        $shift = DB::table('pos_sessions')->insertGetId([
            'cafe_id' => $cafe->id, 'cashier_id' => $cashier->id, 'terminal' => 'POS',
            'status' => 'closed', 'opened_at' => now(), 'closed_at' => now(),
        ]);
        $this->actingAsWithCashierSession($cashier)->getJson(route('pos.shift.show'))->assertOk();
        $this->actingAs($owner)->delete(route('owner.cashiers.destroy', $cashier->staff_code))->assertRedirect();
        $this->assertNotNull($cashier->fresh()->deactivated_at);
        $this->assertDatabaseHas('pos_sessions', ['id' => $shift, 'cashier_id' => $cashier->id]);
        $this->actingAsWithCashierSession($cashier->fresh())->getJson(route('pos.shift.show'))->assertUnauthorized();
    }

    public function test_menu_with_order_history_is_archived_and_preserves_items(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $menu = DB::table('menu_items')->insertGetId(['cafe_id' => $cafe->id, 'name' => 'Kopi', 'price' => '10000.00']);
        $order = DB::table('orders')->insertGetId([
            'cafe_id' => $cafe->id, 'order_code' => 'HIST-1', 'order_type' => 'take-away',
            'status' => 'completed', 'subtotal' => '10000.00', 'total_amount' => '10000.00',
        ]);
        DB::table('order_items')->insert(['order_id' => $order, 'menu_item_id' => $menu, 'quantity' => 1, 'unit_price' => '10000.00', 'total_price' => '10000.00']);
        DB::table('payments')->insert(['order_id' => $order, 'method' => 'cash', 'status' => 'paid', 'amount' => '10000.00']);
        $this->actingAs($owner)->delete(route('owner.menu.destroy', $menu))->assertRedirect();
        $this->assertNotNull(DB::table('menu_items')->where('id', $menu)->value('archived_at'));
        $this->assertDatabaseHas('order_items', ['order_id' => $order, 'unit_price' => '10000.00']);
        $this->assertDatabaseHas('payments', ['order_id' => $order, 'amount' => '10000.00']);
    }
}
