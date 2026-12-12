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

class PosEndpointConcurrencyTest extends TestCase
{
    use IsolatedConcurrencyDatabase;

    public function test_archive_and_deactivation_endpoints_race_with_real_checkout(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB and pcntl.');
        }

        config(['pos.tax_basis_points' => '0']);

        foreach (['cafe', 'owner', 'cashier', 'menu'] as $operation) {
            $owner = User::factory()->create(['role' => 'owner']);
            $cafe = Cafe::factory()->for($owner, 'owner')->create();
            $cashier = User::factory()->for($cafe, 'cafe')->create([
                'role' => 'cashier', 'staff_code' => 'RACE-'.$operation,
                'cashier_pin' => Hash::make('123456'), 'pos_permissions' => ['transactions'],
            ]);
            $shift = DB::table('pos_sessions')->insertGetId([
                'cafe_id' => $cafe->id, 'cashier_id' => $cashier->id,
                'terminal' => 'POS', 'status' => 'open', 'opened_at' => now(),
            ]);
            $menu = DB::table('menu_items')->insertGetId([
                'cafe_id' => $cafe->id, 'name' => 'Race '.$operation,
                'price' => '10000.00', 'in_stock' => true,
            ]);
            $reference = (string) Str::uuid();
            $checkout = fn (): int => $this->actingAsWithCashierSession($cashier)
                ->postJson(route('pos.checkout'), [
                    'idempotency_key' => $reference, 'pos_session_id' => $shift,
                    'payment_method' => 'cash', 'cash_confirmed' => true,
                    'cash_received' => '10000', 'expected_total_minor' => 1000000,
                    'order_type' => 'take-away',
                    'items' => [['menu_item_id' => $menu, 'quantity' => 1]],
                ])->status();
            $change = fn (): int => match ($operation) {
                'cafe' => $this->actingAs($owner)->postJson(route('owner.cafe.archive'))->status(),
                'owner' => $this->actingAs($owner)->deleteJson(route('profile.destroy'), ['password' => 'password'])->status(),
                'cashier' => $this->actingAs($owner)->deleteJson(route('owner.cashiers.destroy', $cashier->staff_code))->status(),
                'menu' => $this->actingAs($owner)->deleteJson(route('owner.menu.destroy', $menu))->status(),
            };

            [$checkoutStatus, $changeStatus] = $this->race($checkout, $change);

            if ($operation === 'menu') {
                $this->assertContains($checkoutStatus, [201, 422]);
                $this->assertContains($changeStatus, [200, 302]);
                $this->assertNotNull(DB::table('menu_items')->where('id', $menu)->value('archived_at'));
            } else {
                $this->assertSame(201, $checkoutStatus);
                $this->assertSame(422, $changeStatus);
                $this->assertNull($owner->fresh()->deactivated_at);
                $this->assertNull($cashier->fresh()->deactivated_at);
                $this->assertNull($cafe->fresh()->archived_at);
            }

            $expected = $checkoutStatus === 201 ? 1 : 0;
            $orderIds = DB::table('orders')->where('cafe_id', $cafe->id)->pluck('id');
            $this->assertCount($expected, $orderIds);
            $this->assertSame($expected, DB::table('order_items')->whereIn('order_id', $orderIds)->count());
            $this->assertSame($expected, DB::table('payments')->whereIn('order_id', $orderIds)->count());
            $this->assertDatabaseHas('pos_sessions', ['id' => $shift, 'status' => 'open']);
        }
    }

    public function test_suspension_and_shift_open_cannot_both_succeed(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB and pcntl.');
        }

        foreach (['cafe', 'owner', 'cashier'] as $operation) {
            $owner = User::factory()->create(['role' => 'owner']);
            $cafe = Cafe::factory()->for($owner, 'owner')->create();
            $cashier = User::factory()->for($cafe, 'cafe')->create([
                'role' => 'cashier', 'staff_code' => 'OPEN-RACE-'.$operation,
                'cashier_pin' => Hash::make('123456'), 'pos_permissions' => ['transactions'],
            ]);
            $open = fn (): int => $this->actingAsWithCashierSession($cashier)
                ->postJson(route('pos.shift.open'), ['opening_float' => '0'])->status();
            $suspend = fn (): int => match ($operation) {
                'cafe' => $this->actingAs($owner)->postJson(route('owner.cafe.archive'))->status(),
                'owner' => $this->actingAs($owner)->deleteJson(route('profile.destroy'), ['password' => 'password'])->status(),
                'cashier' => $this->actingAs($owner)->deleteJson(route('owner.cashiers.destroy', $cashier->staff_code))->status(),
            };

            [$openStatus, $suspendStatus] = $this->race($open, $suspend);
            $openShiftCount = DB::table('pos_sessions')->where('cafe_id', $cafe->id)->where('status', 'open')->count();
            $suspended = match ($operation) {
                'cafe' => $cafe->fresh()->archived_at !== null,
                'owner' => $owner->fresh()->deactivated_at !== null,
                'cashier' => $cashier->fresh()->deactivated_at !== null,
            };

            $this->assertFalse($suspended && $openShiftCount > 0);
            if ($openStatus === 200) {
                $this->assertSame(1, $openShiftCount);
                $this->assertSame(422, $suspendStatus);
            } else {
                $this->assertTrue($suspended, "{$operation}: open={$openStatus}, suspend={$suspendStatus}");
                $this->assertSame(0, $openShiftCount);
                $this->assertContains($openStatus, [401, 403]);
            }
        }
    }

    /** @return array{int, int} */
    private function race(callable $first, callable $second): array
    {
        DB::disconnect();
        $paths = [tempnam(sys_get_temp_dir(), 'pos-race-'), tempnam(sys_get_temp_dir(), 'pos-race-')];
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
