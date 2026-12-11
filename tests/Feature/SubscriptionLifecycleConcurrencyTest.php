<?php

namespace Tests\Feature;

use App\Enums\BillingInterval;
use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\Subscription;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use App\Services\SubscriptionLifecycle;
use Database\Seeders\SubscriptionPlanCatalogSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Throwable;

class SubscriptionLifecycleConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    public function test_concurrent_trial_requests_for_one_cafe_return_one_persisted_trial(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB/InnoDB and pcntl.');
        }

        config([
            'subscriptions.trial_rollout_enabled' => true,
            'subscriptions.growth_trial_benefits_enabled' => true,
        ]);
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        $owner = User::factory()->create([
            'role' => 'owner',
            'email_verified_at' => now(),
            'deactivated_at' => null,
        ]);
        Cafe::factory()->create([
            'owner_id' => $owner->id,
            'verification_status' => 'approved',
            'archived_at' => null,
            'suspended_at' => null,
        ]);
        $ownerId = (int) $owner->id;

        $operation = function () use ($ownerId): int {
            DB::disconnect();

            return (int) app(SubscriptionLifecycle::class)->startGrowthTrial(User::query()->findOrFail($ownerId))->id;
        };
        $results = $this->race($operation, $operation);

        $this->assertSame($results[0], $results[1]);
        $this->assertSame(1, DB::table('subscriptions')->where('cafe_id', $owner->ownedCafe()->value('id'))->count());
        $this->assertSame(1, DB::table('platform_audit_logs')->where('action', 'subscription.trial_started')->count());
    }

    public function test_concurrent_downgrade_target_changes_leave_one_atomic_schedule(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB/InnoDB and pcntl.');
        }

        $this->seed(SubscriptionPlanCatalogSeeder::class);
        $owner = User::factory()->create([
            'role' => 'owner',
            'email_verified_at' => now(),
            'deactivated_at' => null,
        ]);
        $cafe = Cafe::factory()->create([
            'owner_id' => $owner->id,
            'verification_status' => 'approved',
            'archived_at' => null,
            'suspended_at' => null,
        ]);
        $proPrice = SubscriptionPlanPrice::query()
            ->where('billing_interval', BillingInterval::MONTHLY->value)
            ->whereHas('plan', fn ($query) => $query->where('slug', 'pro'))
            ->firstOrFail();
        $subscription = Subscription::factory()->for($cafe)->for($proPrice, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => now()->subMonth(),
            'current_period_ends_at' => now()->addDays(10),
        ]);
        $ownerId = (int) $owner->id;

        $schedule = function (string $targetSlug) use ($ownerId): int {
            DB::disconnect();

            return (int) app(SubscriptionLifecycle::class)
                ->scheduleDowngrade(User::query()->findOrFail($ownerId), $targetSlug, BillingInterval::MONTHLY)
                ->id;
        };

        $results = $this->race(
            fn (): int => $schedule('growth'),
            fn (): int => $schedule('starter'),
        );

        $subscription->refresh();
        $this->assertSame($subscription->id, $results[0]);
        $this->assertSame($subscription->id, $results[1]);
        $this->assertNotNull($subscription->scheduled_subscription_plan_price_id);
        $this->assertNotNull($subscription->scheduled_plan_change_at);
        $this->assertSame(
            $subscription->current_period_ends_at->toDateTimeString(),
            $subscription->scheduled_plan_change_at->toDateTimeString(),
        );
        $this->assertContains($subscription->scheduledPrice->plan->slug, ['growth', 'starter']);
        $this->assertSame(2, DB::table('platform_audit_logs')
            ->whereIn('action', ['subscription.downgrade_scheduled', 'subscription.downgrade_target_changed'])
            ->where('target_id', (string) $subscription->id)
            ->count());
    }

    /** @return array{int, int} */
    private function race(callable $first, callable $second): array
    {
        DB::disconnect();
        $paths = [tempnam(sys_get_temp_dir(), 'subscription-trial-race-'), tempnam(sys_get_temp_dir(), 'subscription-trial-race-')];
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
