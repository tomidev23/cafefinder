<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use App\Services\Pos\OrderFunding;
use App\Services\Pos\PosShifts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\IsolatedConcurrencyDatabase;
use Tests\TestCase;
use Throwable;

class OrderFundingConcurrencyTest extends TestCase
{
    use IsolatedConcurrencyDatabase;

    public function test_concurrent_cash_allocations_cannot_overapply_order_obligation(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB/InnoDB and pcntl.');
        }

        [$cafe, $cashier, $order] = $this->fixture();
        $allocate = function () use ($cafe, $cashier, $order): string {
            try {
                app(OrderFunding::class)->receiveCash($cashier, $cafe, $order, (string) Str::uuid(), 6000, 0);

                return 'posted';
            } catch (Throwable $exception) {
                return $exception::class.': '.$exception->getMessage();
            }
        };

        $results = $this->race($allocate, $allocate);

        self::assertSame(1, DB::table('order_funding_entries')->where('order_id', $order)->where('source', 'cash')->whereNull('exception_reason')->count());
        self::assertSame(6000, (int) DB::table('order_funding_entries')->where('order_id', $order)->sum('applied_minor'));
        self::assertSame(1, DB::table('order_funding_entries')->where('order_id', $order)->where('exception_reason', 'overpayment')->count());
        self::assertSame(12000, (int) DB::table('order_funding_entries')->where('order_id', $order)->sum('drawer_delta_minor'));
        self::assertCount(2, array_filter($results, static fn (string $result): bool => $result === 'posted'));
    }

    public function test_shift_close_serializes_with_payment_posting_and_never_closes_unresolved_order(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB/InnoDB and pcntl.');
        }

        [$cafe, $cashier, $order, $shift, $owner] = $this->fixture();
        $instruction = (string) Str::uuid();
        app(OrderFunding::class)->instruct($owner, $cafe, $order, $instruction, 'gopay:race-merchant');
        DB::disconnect();

        $verify = function () use ($cafe, $owner, $order, $instruction): string {
            try {
                app(OrderFunding::class)->verify($owner, $cafe, $order, $instruction, (string) Str::uuid(), 'race-provider-reference', 10000, now()->toDateTimeImmutable());

                return 'verified';
            } catch (Throwable $exception) {
                return $exception::class.': '.$exception->getMessage();
            }
        };
        $close = function () use ($cafe, $cashier, $shift): string {
            try {
                app(PosShifts::class)->close($cashier, $cafe, $shift, '0');

                return 'closed';
            } catch (HttpException $exception) {
                return 'blocked:'.$exception->getStatusCode();
            } catch (Throwable $exception) {
                return $exception::class.': '.$exception->getMessage();
            }
        };

        $results = $this->race($verify, $close);
        DB::disconnect();
        $status = DB::table('pos_sessions')->where('id', $shift)->value('status');
        $finalizedAt = DB::table('order_obligations')->where('order_id', $order)->value('finalized_at');
        if ($status === 'open') {
            app(PosShifts::class)->close($cashier, $cafe, $shift, '0');
            $status = 'closed';
        }

        self::assertContains('verified', $results);
        self::assertNotNull($finalizedAt);
        self::assertSame('closed', $status);
        self::assertFalse(DB::table('order_obligations')->where('pos_session_id', $shift)->whereNull('finalized_at')->exists());
    }

    private function fixture(): array
    {
        $owner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now()]);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['store_code' => 'CF-'.Str::upper(Str::random(8))]);
        $cashier = User::factory()->for($cafe, 'cafe')->create(['role' => 'cashier', 'pos_permissions' => ['transactions']]);
        $shift = DB::table('pos_sessions')->insertGetId([
            'cafe_id' => $cafe->id,
            'cashier_id' => $cashier->id,
            'terminal' => 'POS',
            'status' => 'open',
            'opened_at' => now(),
        ]);
        $order = DB::table('orders')->insertGetId([
            'cafe_id' => $cafe->id,
            'cashier_id' => $cashier->id,
            'pos_session_id' => $shift,
            'order_code' => 'POS-FUND-'.Str::ulid(),
            'order_type' => 'take-away',
            'status' => 'pending',
            'subtotal' => '100.00',
            'discount_amount' => '0.00',
            'tax_amount' => '0.00',
            'total_amount' => '100.00',
            'ordered_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$cafe, $cashier, $order, $shift, $owner];
    }

    /** @return list<string> */
    private function race(callable $first, callable $second): array
    {
        DB::disconnect();
        $paths = [tempnam(sys_get_temp_dir(), 'order-funding-race-'), tempnam(sys_get_temp_dir(), 'order-funding-race-')];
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

        $this->waitForConcurrencyChildren($children);
        DB::disconnect();
        $results = array_map('file_get_contents', $paths);
        foreach ($paths as $path) {
            unlink($path);
        }
        self::assertCount(2, $results);

        return $results;
    }
}
