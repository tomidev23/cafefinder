<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminOverviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_overview_aggregates_roles_orders_pos_payments_and_reservations_without_join_double_counting(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $visitor = User::factory()->create(['role' => 'visitor']);
        $inactive = User::factory()->create(['role' => 'visitor']);
        $inactive->forceFill(['deactivated_at' => now()])->save();
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['is_open' => true]);
        $archivedCafe = Cafe::factory()->create(['archived_at' => now(), 'is_open' => true]);
        Cafe::factory()->create(['verification_status' => 'pending']);
        Cafe::factory()->create(['suspended_at' => now()]);

        $visitorOrder = $this->order($cafe, $visitor, null, 'pending', '100.00');
        $posOrder = $this->order($cafe, null, $cashier, 'completed', '250.00');
        $anonymizedVisitorOrder = $this->order($cafe, null, null, 'pending', '40.00', 'VIS-ANON-OVERVIEW');
        DB::table('order_items')->insert([
            ['order_id' => $visitorOrder, 'menu_item_id' => $this->menu($cafe), 'quantity' => 1, 'unit_price' => 100, 'total_price' => 100, 'created_at' => now(), 'updated_at' => now()],
            ['order_id' => $visitorOrder, 'menu_item_id' => $this->menu($cafe), 'quantity' => 1, 'unit_price' => 100, 'total_price' => 100, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('payments')->insert([
            ['order_id' => $posOrder, 'method' => 'cash', 'status' => 'paid', 'amount' => '125.10', 'paid_at' => now(), 'created_at' => now(), 'updated_at' => now()],
            ['order_id' => $posOrder, 'method' => 'cash', 'status' => 'paid', 'amount' => '124.90', 'paid_at' => now(), 'created_at' => now(), 'updated_at' => now()],
            ['order_id' => $posOrder, 'method' => 'cash', 'status' => 'pending', 'amount' => '250.00', 'paid_at' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('payments')->insert([
            'order_id' => $anonymizedVisitorOrder, 'method' => 'cash', 'status' => 'paid',
            'amount' => '40.00', 'paid_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('reservations')->insert([
            'cafe_id' => $cafe->id, 'user_id' => $visitor->id, 'booking_code' => 'RES-OVERVIEW',
            'reservation_date' => today()->toDateString(), 'time_slot' => '10:00-12:00', 'guests' => 2,
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsAdmin($admin)->get(route('admin.index', ['period' => 'today']))
            ->assertOk()->assertInertia(fn ($page) => $page->component('Admin/Overview')
            ->where('stats.users.total', 5)
            ->where('stats.users.active', 4)
            ->where('stats.users.inactive', 1)
            ->where('stats.users.roles.admin', 1)
            ->where('stats.users.roles.owner', 1)
            ->where('stats.users.roles.cashier', 1)
            ->where('stats.users.roles.visitor', 2)
            ->where('stats.cafes.total', 4)
            ->where('stats.cafes.active', 1)
            ->where('stats.cafes.archived', 1)
            ->where('stats.cafes.pending', 1)
            ->where('stats.cafes.suspended', 1)
            ->where('stats.orders.total', 2)
            ->where('stats.orders.pending', 2)
            ->where('stats.orders.pendingAmount', '100.00')
            ->where('stats.pos.transactions', 1)
            ->where('stats.pos.transactionValue', '250.00')
            ->where('stats.payments.successful', 3)
            ->where('stats.payments.amount', '290.00')
            ->where('growth.payments.0.value', '290.00')
            ->where('stats.reservations.total', 1)
            ->where('period.timezone', 'Asia/Jakarta')
            ->missing('password')->missing('cashier_pin')->missing('remember_token'));
    }

    public function test_overview_empty_database_has_zero_values_and_empty_activity(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAsAdmin($admin)->get(route('admin.index'))
            ->assertOk()->assertInertia(fn ($page) => $page->where('stats.users.total', 1)
            ->where('stats.orders.total', 0)->where('stats.payments.amount', '0.00')
            ->where('recentActivity', []));
    }

    public function test_custom_period_is_validated_and_other_roles_cannot_read_overview(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAsAdmin($admin)->get(route('admin.index', ['period' => 'custom', 'from' => '2026-12-20', 'to' => '2026-12-01']))
            ->assertSessionHasErrors(['to']);

        foreach (['owner', 'cashier', 'visitor'] as $role) {
            $user = User::factory()->create(['role' => $role, 'email_verified_at' => now()]);
            $response = $this->actingAs($user)->get(route('admin.index'));
            $this->assertFalse($response->isSuccessful());
        }
    }

    private function order(Cafe $cafe, ?User $visitor, ?User $cashier, string $status, string $total, ?string $code = null): int
    {
        return DB::table('orders')->insertGetId([
            'cafe_id' => $cafe->id, 'user_id' => $visitor?->id, 'cashier_id' => $cashier?->id,
            'order_code' => $code ?? 'OV-'.uniqid(), 'order_type' => 'take-away', 'status' => $status,
            'subtotal' => $total, 'discount_amount' => '0.00', 'tax_amount' => '0.00', 'total_amount' => $total,
            'ordered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function menu(Cafe $cafe): int
    {
        return DB::table('menu_items')->insertGetId([
            'cafe_id' => $cafe->id, 'name' => 'Overview Test Menu', 'price' => '100.00', 'in_stock' => true,
        ]);
    }
}
