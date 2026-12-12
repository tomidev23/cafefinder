<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\IsolatedConcurrencyDatabase;
use Tests\TestCase;
use Throwable;

class VisitorEndpointConcurrencyTest extends TestCase
{
    use IsolatedConcurrencyDatabase;

    public function test_concurrent_checkout_retries_create_one_visitor_order(): void
    {
        $this->requireMariaDb();
        config(['pos.tax_basis_points' => '0']);

        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['is_open' => true]);
        $visitor = User::factory()->create(['role' => 'visitor']);
        $menuItemId = DB::table('menu_items')->insertGetId([
            'cafe_id' => $cafe->id,
            'name' => 'Concurrent Visitor Menu',
            'price' => '12000.00',
            'in_stock' => true,
        ]);
        $payload = [
            'cafe_id' => $cafe->id,
            'idempotency_key' => (string) Str::uuid(),
            'payment_method' => 'cash_on_site',
            'order_type' => 'take-away',
            'items' => [['menu_item_id' => $menuItemId, 'quantity' => 1]],
        ];

        $request = fn (): int => $this->actingAs($visitor)
            ->postJson(route('visitor.orders.store'), $payload)
            ->status();
        $statuses = $this->race($request, $request);
        sort($statuses);

        $this->assertSame([200, 201], $statuses);
        $orderIds = DB::table('orders')->where('cafe_id', $cafe->id)->pluck('id');
        $this->assertCount(1, $orderIds);
        $this->assertSame(1, DB::table('order_items')->whereIn('order_id', $orderIds)->count());
        $this->assertSame(0, DB::table('payments')->whereIn('order_id', $orderIds)->count());
    }

    public function test_concurrent_reservations_cannot_claim_the_same_table_slot(): void
    {
        $this->requireMariaDb();

        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $zoneId = DB::table('table_zones')->insertGetId(['cafe_id' => $cafe->id, 'name' => 'Indoor']);
        $tableId = DB::table('cafe_tables')->insertGetId([
            'zone_id' => $zoneId,
            'table_number' => '01',
            'capacity' => 4,
            'status' => 'available',
        ]);
        $date = today()->addDays(3);
        DB::table('cafe_operating_hours')->insert([
            'cafe_id' => $cafe->id,
            'weekday' => $date->dayOfWeek,
            'opens_at' => '10:00',
            'closes_at' => '18:00',
        ]);
        $visitors = User::factory()->count(2)->create(['role' => 'visitor']);
        $requests = $visitors->map(fn (User $visitor): callable => fn (): int => $this->actingAs($visitor)
            ->postJson(route('visitor.reservations.store'), [
                'cafe_id' => $cafe->id,
                'idempotency_key' => (string) Str::uuid(),
                'table_id' => $tableId,
                'reservation_date' => $date->toDateString(),
                'time_slot' => '10:00-12:00',
                'guests' => 2,
            ])->status())->all();

        $statuses = $this->race($requests[0], $requests[1]);
        sort($statuses);

        $this->assertSame([201, 422], $statuses);
        $this->assertDatabaseCount('reservations', 1);
        $this->assertDatabaseHas('reservations', [
            'cafe_id' => $cafe->id,
            'table_id' => $tableId,
            'reservation_date' => $date->toDateString(),
            'time_slot' => '10:00-12:00',
            'status' => 'pending',
        ]);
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
        $paths = [tempnam(sys_get_temp_dir(), 'visitor-race-'), tempnam(sys_get_temp_dir(), 'visitor-race-')];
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
