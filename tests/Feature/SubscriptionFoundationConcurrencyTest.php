<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\SubscriptionPlanPrice;
use Database\Seeders\SubscriptionPlanCatalogSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\IsolatedConcurrencyDatabase;
use Tests\TestCase;
use Throwable;

class SubscriptionFoundationConcurrencyTest extends TestCase
{
    use IsolatedConcurrencyDatabase;

    public function test_concurrent_effective_subscription_inserts_for_one_cafe_are_rejected_by_innodb(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB/InnoDB and pcntl.');
        }

        $this->seed(SubscriptionPlanCatalogSeeder::class);
        $cafe = Cafe::factory()->create();
        $price = SubscriptionPlanPrice::query()->firstOrFail();
        $insert = function () use ($cafe, $price): int {
            try {
                DB::table('subscriptions')->insert([
                    'cafe_id' => $cafe->id,
                    'subscription_plan_price_id' => $price->id,
                    'status' => 'pending_payment',
                    'cancel_at_period_end' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return 1;
            } catch (QueryException) {
                return 0;
            }
        };

        $statuses = $this->race($insert, $insert);
        sort($statuses);

        $this->assertSame([0, 1], $statuses);
        $this->assertSame(1, DB::table('subscriptions')->where('effective_cafe_id', $cafe->id)->count());
        $this->assertSame(1, DB::table('subscriptions')->where('cafe_id', $cafe->id)->count());
    }

    /** @return array{int, int} */
    private function race(callable $first, callable $second): array
    {
        DB::disconnect();
        $paths = [tempnam(sys_get_temp_dir(), 'subscription-race-'), tempnam(sys_get_temp_dir(), 'subscription-race-')];
        $children = [];

        foreach ([$first, $second] as $index => $operation) {
            $pid = pcntl_fork();

            if ($pid === 0) {
                DB::disconnect();

                try {
                    usleep(50_000);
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
