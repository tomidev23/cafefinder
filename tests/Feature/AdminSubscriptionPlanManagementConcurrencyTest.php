<?php

namespace Tests\Feature;

use App\Enums\BillingInterval;
use App\Models\Cafe;
use App\Models\PlatformAuditLog;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use App\Services\Admin\ManageSubscriptionPlans;
use App\Services\SubscriptionInvoiceEngine;
use Carbon\Carbon;
use Database\Seeders\SubscriptionPlanCatalogSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AdminSubscriptionPlanManagementConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mariadb') {
            $this->markTestSkipped('This test requires the isolated MariaDB runtime and independent database connections.');
        }

        Artisan::call('migrate:fresh', ['--force' => true, '--no-interaction' => true]);
        Carbon::setTestNow(now()->subMinute());
        try {
            $this->seed(SubscriptionPlanCatalogSeeder::class);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_competing_price_mutations_are_serialized_without_overlaps_or_inconsistent_audits(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $plan = SubscriptionPlan::query()->where('slug', 'starter')->firstOrFail();
        $manager = app(ManageSubscriptionPlans::class);

        $immediate = $this->runCompetingMutation($plan, $admin, 'monthly', 181000, null, function () use ($manager, $plan, $admin): SubscriptionPlanPrice {
            return $manager->createPrice($plan, $admin, 'monthly', 180000, null, 'Concurrent immediate price A');
        });

        $this->assertSame('created', $immediate['outcome']);
        $this->assertSame(181000, $immediate['price']->amount);
        $this->assertSame(180000, $immediate['parent_price']->amount);
        $this->assertPriceIntervalsDoNotOverlap($plan, 'monthly');
        $this->assertSame(3, $plan->prices()->where('billing_interval', 'monthly')->count());
        $this->assertSame(3, $plan->prices()->where('billing_interval', 'monthly')->distinct()->count('version'));

        $scheduledAt = now()->addDays(10)->startOfSecond();
        $scheduled = $this->runCompetingMutation($plan, $admin, 'annual', 1510000, $scheduledAt->copy()->addDay()->toDateTimeString(), function () use ($manager, $plan, $admin, $scheduledAt): SubscriptionPlanPrice {
            return $manager->createPrice($plan, $admin, 'annual', 1500000, $scheduledAt->toDateTimeString(), 'Concurrent scheduled price A');
        });

        $this->assertSame('rejected', $scheduled['outcome']);
        $this->assertPriceIntervalsDoNotOverlap($plan, 'annual');
        $this->assertSame(2, $plan->prices()->where('billing_interval', 'annual')->count());
        $this->assertSame(2, $plan->prices()->where('billing_interval', 'annual')->distinct()->count('version'));

        $priceIds = [$immediate['parent_price']->id, $immediate['price']->id, $scheduled['parent_price']->id];
        $auditIds = PlatformAuditLog::query()
            ->where('action', 'subscription.price.version_created')
            ->where('target_type', SubscriptionPlanPrice::class)
            ->whereIn('target_id', array_map('strval', $priceIds))
            ->pluck('target_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $this->assertEqualsCanonicalizing($priceIds, $auditIds);

        config(['subscription_billing.enabled' => true, 'subscription_billing.tax_rate_basis_points' => 0]);
        $beforeBoundary = $this->newSubscriptionInvoice($scheduledAt->copy()->subSecond(), 'm1-before-boundary');
        $atBoundary = $this->newSubscriptionInvoice($scheduledAt, 'm1-at-boundary');
        $afterBoundary = $this->newSubscriptionInvoice($scheduledAt->copy()->addSecond(), 'm1-after-boundary');
        $this->assertSame($scheduled['parent_price']->id, $atBoundary->subscription_plan_price_id);
        $this->assertNotSame($atBoundary->subscription_plan_price_id, $beforeBoundary->subscription_plan_price_id);
        $this->assertSame($atBoundary->subscription_plan_price_id, $afterBoundary->subscription_plan_price_id);
    }

    /** @return array{outcome:string,parent_price:SubscriptionPlanPrice,price:?SubscriptionPlanPrice,lock_wait_observed:bool} */
    private function runCompetingMutation(
        SubscriptionPlan $plan,
        User $admin,
        string $interval,
        int $amount,
        ?string $effectiveAt,
        callable $parentMutation,
    ): array {
        $token = bin2hex(random_bytes(8));
        $readyPath = sys_get_temp_dir().'/m1-price-ready-'.$token;
        $resultPath = sys_get_temp_dir().'/m1-price-result-'.$token;
        $workerCode = <<<'PHP'
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
file_put_contents((string) getenv('CF_M1_READY_PATH'), 'attempting_mutation', LOCK_EX);
try {
    $price = app(App\Services\Admin\ManageSubscriptionPlans::class)->createPrice(
        App\Models\SubscriptionPlan::query()->findOrFail((int) getenv('CF_M1_PLAN_ID')),
        App\Models\User::query()->findOrFail((int) getenv('CF_M1_ADMIN_ID')),
        (string) getenv('CF_M1_INTERVAL'),
        (int) getenv('CF_M1_AMOUNT'),
        getenv('CF_M1_EFFECTIVE_AT') === '' ? null : (string) getenv('CF_M1_EFFECTIVE_AT'),
        'Concurrent competing price mutation B',
    );
    $result = ['outcome' => 'created', 'price_id' => (int) $price->id];
} catch (Illuminate\Validation\ValidationException) {
    $result = ['outcome' => 'rejected', 'price_id' => null];
} catch (Throwable $exception) {
    $result = ['outcome' => 'error', 'exception' => get_class($exception), 'price_id' => null];
}
file_put_contents((string) getenv('CF_M1_RESULT_PATH'), json_encode($result, JSON_THROW_ON_ERROR), LOCK_EX);
PHP;

        $connection = DB::connection();
        $connection->beginTransaction();
        $connection->table('subscription_plans')->where('id', $plan->id)->lockForUpdate()->first();
        $worker = new Process([PHP_BINARY, '-r', $workerCode], base_path(), [
            'CF_M1_READY_PATH' => $readyPath,
            'CF_M1_RESULT_PATH' => $resultPath,
            'CF_M1_PLAN_ID' => (string) $plan->id,
            'CF_M1_ADMIN_ID' => (string) $admin->id,
            'CF_M1_INTERVAL' => $interval,
            'CF_M1_AMOUNT' => (string) $amount,
            'CF_M1_EFFECTIVE_AT' => $effectiveAt ?? '',
        ]);

        try {
            $worker->setTimeout(20);
            $worker->start();
            $readyDeadline = microtime(true) + 10;
            while (! is_file($readyPath) && microtime(true) < $readyDeadline && $worker->isRunning()) {
                usleep(25000);
            }
            $this->assertFileExists($readyPath, 'The competing process did not reach the mutation boundary.');
            usleep(200000);
            $blockedOnPlanLock = $worker->isRunning();
            $parentPrice = $parentMutation();
            $connection->commit();
            $worker->wait();

            $this->assertTrue($blockedOnPlanLock, 'The independent worker must remain blocked while the parent holds the plan-row lock.');
            $this->assertTrue($worker->isSuccessful(), 'The competing process must finish without a database or harness error.');
            $this->assertFileExists($resultPath);
            $result = json_decode((string) file_get_contents($resultPath), true, flags: JSON_THROW_ON_ERROR);
            $this->assertContains($result['outcome'] ?? null, ['created', 'rejected']);
            $price = isset($result['price_id']) ? SubscriptionPlanPrice::query()->findOrFail((int) $result['price_id']) : null;

            return [
                'outcome' => (string) $result['outcome'],
                'parent_price' => $parentPrice,
                'price' => $price,
                'lock_wait_observed' => $blockedOnPlanLock,
            ];
        } finally {
            if ($worker->isRunning()) {
                $worker->stop(1);
            }
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
            @unlink($readyPath);
            @unlink($resultPath);
        }
    }

    private function assertPriceIntervalsDoNotOverlap(SubscriptionPlan $plan, string $interval): void
    {
        $prices = $plan->prices()->where('billing_interval', $interval)->where('is_available', true)->orderBy('effective_from')->get();

        foreach ($prices->values() as $index => $price) {
            if ($index === 0) {
                continue;
            }

            $previous = $prices->values()->get($index - 1);
            $this->assertNotNull($previous->effective_until);
            $this->assertLessThanOrEqual(
                $price->effective_from->getTimestamp(),
                $previous->effective_until->getTimestamp(),
                'Available price intervals must not overlap.',
            );
        }
    }

    private function newSubscriptionInvoice(\DateTimeInterface $time, string $key): SubscriptionInvoice
    {
        $this->travelTo($time);
        $owner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now()]);
        Cafe::factory()->create(['owner_id' => $owner->id]);

        return app(SubscriptionInvoiceEngine::class)->issue($owner, 'starter', BillingInterval::ANNUAL, $key);
    }
}
