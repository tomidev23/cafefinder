<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminMonitoringTest extends TestCase
{
    use RefreshDatabase;

    public function test_transactions_show_anonymized_visitor_order_and_paid_pending_payment_without_double_counting(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['archived_at' => now()]);
        $order = $this->order($cafe, 'VIS-ANON-HISTORY', 'pending', null, null, null, '100.50');
        foreach (['Tea A', 'Tea B'] as $name) {
            DB::table('order_items')->insert([
                'order_id' => $order, 'menu_item_id' => $this->menu($cafe, $name), 'quantity' => 1,
                'unit_price' => '50.25', 'total_price' => '50.25', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->payment($order, 'cash_on_site', 'paid', '100.50');

        $this->actingAsAdmin($admin)->get(route('admin.transactions.index', ['period' => 'today', 'payment_status' => 'paid']))
            ->assertOk()->assertInertia(fn ($page) => $page->component('Admin/Transactions/Index')
            ->where('orders.total', 1)->where('orders.data.0.type', 'visitor')
            ->where('orders.data.0.orderStatus', 'pending')->where('orders.data.0.paymentStatus', 'paid')
            ->where('orders.data.0.paidAmount', '100.50')->where('paymentSummary.count', 1)
            ->where('paymentSummary.amount', '100.50')->missing('orders.data.0.user_id')->missing('orders.data.0.email'));
    }

    public function test_transaction_filters_and_pagination_are_server_side(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        for ($index = 1; $index <= 22; $index++) {
            $this->order($cafe, 'VIS-PAGE-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT), 'pending', null, null, null, '10.00');
        }

        $this->actingAsAdmin($admin)->get(route('admin.transactions.index', ['period' => 'today', 'search' => 'VIS-PAGE-', 'cafe_id' => $cafe->id, 'page' => 2]))
            ->assertOk()->assertInertia(fn ($page) => $page->component('Admin/Transactions/Index')
            ->where('orders.total', 22)->where('orders.current_page', 2)->has('orders.data', 2)
            ->where('filters.search', 'VIS-PAGE-')->where('filters.cafe_id', (string) $cafe->id));
    }

    public function test_transaction_detail_uses_historical_prices_and_excludes_private_order_fields(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['suspended_at' => now()]);
        $order = $this->order($cafe, 'VIS-DETAIL-PRIVACY', 'pending', null, null, null, '25.50');
        DB::table('order_items')->insert([
            'order_id' => $order, 'menu_item_id' => $this->menu($cafe, 'Historical Coffee'), 'quantity' => 1,
            'unit_price' => '25.50', 'total_price' => '25.50', 'options' => '{"private_note":"personal data"}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->payment($order, 'cash_on_site', 'paid', '25.50');

        $this->actingAsAdmin($admin)->get(route('admin.transactions.show', $order))
            ->assertOk()->assertInertia(fn ($page) => $page->component('Admin/Transactions/Show')
            ->where('order.total', '25.50')->where('order.items.0.unitPrice', '25.50')
            ->where('order.payments.0.amount', '25.50')->missing('order.userId')->missing('order.items.0.options'));
    }

    public function test_monitoring_period_uses_asia_jakarta_boundaries_for_database_timestamps(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $beforeStart = $this->order($cafe, 'TIMEZONE-BEFORE', 'completed', null, null, null, '1.00');
        $atStart = $this->order($cafe, 'TIMEZONE-START', 'completed', null, null, null, '2.00');
        DB::table('orders')->where('id', $beforeStart)->update(['ordered_at' => '2026-12-11 16:59:59']);
        DB::table('orders')->where('id', $atStart)->update(['ordered_at' => '2026-12-11 17:00:00']);
        $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00:00', 'Asia/Jakarta'));

        $this->actingAsAdmin($admin)->get(route('admin.transactions.index', ['period' => 'today']))
            ->assertOk()->assertInertia(fn ($page) => $page->component('Admin/Transactions/Index')
            ->where('orders.total', 1)->where('orders.data.0.orderCode', 'TIMEZONE-START')
            ->where('filters.from', '2026-12-12')->where('filters.to', '2026-12-12'));
    }

    public function test_reservation_monitoring_includes_archived_cafes_but_not_visitor_identity_or_notes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $visitor = User::factory()->create(['role' => 'visitor', 'email' => 'private@example.test']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['archived_at' => now()]);
        $reservation = DB::table('reservations')->insertGetId([
            'cafe_id' => $cafe->id, 'user_id' => $visitor->id, 'booking_code' => 'RSV-ADMIN-01',
            'reservation_date' => CarbonImmutable::now('Asia/Jakarta')->toDateString(), 'time_slot' => '10:00-12:00', 'guests' => 3,
            'notes' => 'personal phone 08123456789', 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsAdmin($admin)->get(route('admin.reservations.index', ['period' => 'today']))
            ->assertOk()->assertInertia(fn ($page) => $page->component('Admin/Reservations/Index')
            ->where('reservations.total', 1)->where('reservations.data.0.guests', 3)
            ->where('summary.confirmed', 1)->missing('reservations.data.0.user_id')->missing('reservations.data.0.notes'));
        $this->get(route('admin.reservations.show', $reservation))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Reservations/Show')
                ->missing('reservation.visitor')->missing('reservation.notes')->missing('reservation.email'));
        $this->post(route('admin.reservations.show', $reservation))->assertMethodNotAllowed();
    }

    public function test_pos_session_cash_summary_uses_payment_records_and_minor_units(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $cashier = User::factory()->for($cafe, 'cafe')->create(['role' => 'cashier']);
        $shift = DB::table('pos_sessions')->insertGetId([
            'cafe_id' => $cafe->id, 'cashier_id' => $cashier->id, 'terminal' => 'POS A', 'opening_float' => '250.00',
            'closing_amount' => '380.00', 'status' => 'closed',
            'opened_at' => CarbonImmutable::now('Asia/Jakarta')->startOfDay()->addHours(10)->utc(),
            'closed_at' => CarbonImmutable::now('Asia/Jakarta')->startOfDay()->addHours(11)->utc(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $order = $this->order($cafe, 'POS-MONITOR-01', 'completed', $cashier->id, $shift, null, '125.25');
        $this->payment($order, 'cash', 'paid', '125.25');

        $this->actingAsAdmin($admin)->get(route('admin.transactions.index', ['period' => 'today', 'type' => 'pos', 'search' => 'POS-MONITOR']))
            ->assertOk()->assertInertia(fn ($page) => $page->component('Admin/Transactions/Index')
            ->where('orders.total', 1)->where('orders.data.0.type', 'pos')->where('orders.data.0.paymentMethod', 'cash'));

        $this->actingAsAdmin($admin)->get(route('admin.pos-sessions.index', ['period' => 'today']))
            ->assertOk()->assertInertia(fn ($page) => $page->component('Admin/PosSessions/Index')
            ->where('sessions.data.0.transactionCount', 1)->where('sessions.data.0.salesAmount', '125.25')
            ->where('sessions.data.0.cashAmount', '125.25')->where('sessions.data.0.expectedCash', '375.25')
            ->where('sessions.data.0.actualCash', '380.00')->where('sessions.data.0.variance', '4.75'));
        $this->get(route('admin.pos-sessions.show', $shift))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/PosSessions/Show')->where('payments.0.amount', '125.25'));
    }

    public function test_all_monitoring_endpoints_deny_non_admin_and_have_no_mutation_routes(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        foreach (['visitor', 'owner', 'cashier'] as $role) {
            $user = User::factory()->create(['role' => $role, 'cafe_id' => $role === 'cashier' ? $cafe->id : null]);
            if ($role === 'cashier') {
                $user->forceFill(['cashier_pin' => bcrypt('123456')])->save();
                $this->actingAsWithCashierSession($user);
            } else {
                $this->actingAs($user);
            }
            $this->get(route('admin.transactions.index'))->assertForbidden();
            $this->get(route('admin.reservations.index'))->assertForbidden();
            $this->get(route('admin.pos-sessions.index'))->assertForbidden();
        }
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAsAdmin($admin)->post('/admin/transactions')->assertMethodNotAllowed();
        $this->post('/admin/reservations')->assertMethodNotAllowed();
        $this->post('/admin/pos-sessions')->assertMethodNotAllowed();
    }

    private function order(Cafe $cafe, string $code, string $status, ?int $cashier, ?int $shift, ?int $visitor, string $amount): int
    {
        return DB::table('orders')->insertGetId([
            'cafe_id' => $cafe->id, 'cashier_id' => $cashier, 'pos_session_id' => $shift, 'user_id' => $visitor,
            'order_code' => $code, 'order_type' => 'take-away', 'status' => $status, 'subtotal' => $amount,
            'discount_amount' => '0.00', 'tax_amount' => '0.00', 'total_amount' => $amount,
            'ordered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function payment(int $order, string $method, string $status, string $amount): void
    {
        DB::table('payments')->insert([
            'order_id' => $order, 'method' => $method, 'status' => $status, 'amount' => $amount,
            'paid_at' => $status === 'paid' ? now() : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function menu(Cafe $cafe, string $name): int
    {
        return DB::table('menu_items')->insertGetId([
            'cafe_id' => $cafe->id, 'name' => $name, 'price' => '50.25', 'in_stock' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
