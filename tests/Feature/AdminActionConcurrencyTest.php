<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\IsolatedConcurrencyDatabase;
use Tests\TestCase;
use Throwable;

class AdminActionConcurrencyTest extends TestCase
{
    use IsolatedConcurrencyDatabase;

    public function test_concurrent_admin_deactivation_cannot_remove_all_active_administrators(): void
    {
        $this->requireMariaDb();
        $firstAdmin = User::factory()->create(['role' => 'admin']);
        $secondAdmin = User::factory()->create(['role' => 'admin']);
        $first = fn (): int => $this->actingAsAdmin($firstAdmin)->patch(route('admin.users.deactivate', $secondAdmin->id), [
            'reason_code' => 'security_review',
            'current_password' => 'password',
        ])->status();
        $second = fn (): int => $this->actingAsAdmin($secondAdmin)->patch(route('admin.users.deactivate', $firstAdmin->id), [
            'reason_code' => 'security_review',
            'current_password' => 'password',
        ])->status();

        $statuses = $this->race($first, $second);
        $activeAdmins = User::query()->where('role', 'admin')->whereNull('deactivated_at')->count();

        $this->assertSame(1, $activeAdmins);
        $this->assertSame(1, DB::table('platform_audit_logs')->where('action', 'user.deactivated')->count());
        $this->assertContains(302, $statuses);
        $this->assertContains(403, $statuses);
    }

    public function test_cafe_suspension_serializes_against_visitor_order_and_reservation(): void
    {
        $this->requireMariaDb();
        config(['pos.tax_basis_points' => '0']);
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $visitor = User::factory()->create(['role' => 'visitor']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $menu = DB::table('menu_items')->insertGetId([
            'cafe_id' => $cafe->id, 'name' => 'Suspension Race', 'price' => '10000.00', 'in_stock' => true,
        ]);
        $orderPayload = [
            'cafe_id' => $cafe->id, 'idempotency_key' => (string) Str::uuid(),
            'order_type' => 'take-away', 'payment_method' => 'cash_on_site',
            'items' => [['menu_item_id' => $menu, 'quantity' => 1]],
        ];
        $order = fn (): int => $this->actingAs($visitor)->postJson(route('visitor.orders.store'), $orderPayload)->status();
        $suspend = fn (): int => $this->actingAsAdmin($admin)->patch(route('admin.cafes.suspend', $cafe->id), [
            'reason_code' => 'risk_review',
            'current_password' => 'password',
        ])->status();

        $this->race($order, $suspend);
        $orderCount = DB::table('orders')->where('cafe_id', $cafe->id)->count();
        $suspended = $cafe->fresh()->suspended_at !== null;
        $this->assertFalse($orderCount === 1 && $suspended);
        $this->assertSame($orderCount, DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->where('orders.cafe_id', $cafe->id)->count());
        $this->assertSame(0, DB::table('payments')->join('orders', 'orders.id', '=', 'payments.order_id')->where('orders.cafe_id', $cafe->id)->count());

        $zoneId = DB::table('table_zones')->insertGetId(['cafe_id' => $cafe->id, 'name' => 'Indoor']);
        $tableId = DB::table('cafe_tables')->insertGetId(['zone_id' => $zoneId, 'table_number' => 'SR-1', 'capacity' => 4, 'status' => 'available']);
        $date = today()->addDays(4);
        DB::table('cafe_operating_hours')->insert([
            'cafe_id' => $cafe->id, 'weekday' => $date->dayOfWeek, 'opens_at' => '10:00', 'closes_at' => '18:00',
        ]);
        $reservation = fn (): int => $this->actingAs($visitor)->postJson(route('visitor.reservations.store'), [
            'cafe_id' => $cafe->id, 'idempotency_key' => (string) Str::uuid(), 'table_id' => $tableId,
            'reservation_date' => $date->toDateString(), 'time_slot' => '10:00-12:00', 'guests' => 2,
        ])->status();
        $this->race($reservation, $suspend);
        $reservationCount = DB::table('reservations')->where('cafe_id', $cafe->id)->count();
        $suspended = $cafe->fresh()->suspended_at !== null;
        $this->assertFalse($reservationCount === 1 && $suspended);
        $this->assertLessThanOrEqual(1, $reservationCount);
    }

    public function test_cafe_archive_serializes_against_pos_shift_open(): void
    {
        $this->requireMariaDb();
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $cashier = User::factory()->for($cafe, 'cafe')->create([
            'role' => 'cashier', 'staff_code' => 'ARCHIVE-RACE', 'cashier_pin' => Hash::make('123456'),
            'pos_permissions' => ['transactions'],
        ]);
        $openShift = fn (): int => $this->actingAsWithCashierSession($cashier)
            ->postJson(route('pos.shift.open'), ['opening_float' => '0'])->status();
        $archive = fn (): int => $this->actingAsAdmin($admin)->patch(route('admin.cafes.archive', $cafe->id), [
            'reason_code' => 'operational_review',
            'current_password' => 'password',
        ])->status();

        $this->race($openShift, $archive);
        $hasOpenShift = DB::table('pos_sessions')->where('cafe_id', $cafe->id)->where('status', 'open')->exists();
        $isArchived = $cafe->fresh()->archived_at !== null;

        $this->assertFalse($hasOpenShift && $isArchived);
        $this->assertSame($isArchived ? 1 : 0, DB::table('platform_audit_logs')->where('action', 'cafe.archived')->count());
    }

    public function test_owner_deactivation_serializes_against_new_visitor_orders(): void
    {
        $this->requireMariaDb();
        config(['pos.tax_basis_points' => '0']);
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $visitor = User::factory()->create(['role' => 'visitor']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $menu = DB::table('menu_items')->insertGetId([
            'cafe_id' => $cafe->id, 'name' => 'Owner Race', 'price' => '10000.00', 'in_stock' => true,
        ]);
        $placeOrder = fn (): int => $this->actingAs($visitor)->postJson(route('visitor.orders.store'), [
            'cafe_id' => $cafe->id, 'idempotency_key' => (string) Str::uuid(),
            'order_type' => 'take-away', 'payment_method' => 'cash_on_site',
            'items' => [['menu_item_id' => $menu, 'quantity' => 1]],
        ])->status();
        $deactivateOwner = fn (): int => $this->actingAsAdmin($admin)->patch(route('admin.users.deactivate', $owner->id), [
            'reason_code' => 'operational_review',
            'current_password' => 'password',
        ])->status();

        $this->race($placeOrder, $deactivateOwner);
        $orderCount = DB::table('orders')->where('cafe_id', $cafe->id)->count();
        $inactiveOwner = $owner->fresh()->deactivated_at !== null;

        $this->assertFalse($orderCount === 1 && $inactiveOwner);
        $this->assertSame($orderCount, DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->where('orders.cafe_id', $cafe->id)->count());
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB and pcntl.');
        }
    }

    /** @return array{int, int} */
    private function race(callable $first, callable $second): array
    {
        DB::disconnect();
        $paths = [tempnam(sys_get_temp_dir(), 'admin-race-'), tempnam(sys_get_temp_dir(), 'admin-race-')];
        $children = [];

        foreach ([$first, $second] as $index => $operation) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::disconnect();
                try {
                    usleep(50000);
                    file_put_contents($paths[$index], (string) $operation());
                } catch (Throwable $exception) {
                    file_put_contents($paths[$index], $exception::class.': '.$exception->getMessage());
                }
                exit(0);
            }
            $children[] = $pid;
        }

        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        DB::disconnect();
        $results = array_map('file_get_contents', $paths);
        foreach ($paths as $path) {
            unlink($path);
        }
        $this->assertTrue(ctype_digit($results[0]), $results[0]);
        $this->assertTrue(ctype_digit($results[1]), $results[1]);

        return [(int) $results[0], (int) $results[1]];
    }
}
