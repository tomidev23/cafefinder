<?php

namespace Tests\Feature;

use App\Enums\BillingInterval;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use App\Services\SubscriptionInvoiceEngine;
use App\Services\SubscriptionLifecycle;
use App\Services\SubscriptionPaymentCheckout;
use Database\Seeders\SubscriptionPlanCatalogSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\IsolatedConcurrencyDatabase;
use Tests\TestCase;
use Throwable;

class SubscriptionLifecycleConcurrencyTest extends TestCase
{
    use IsolatedConcurrencyDatabase;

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

    public function test_concurrent_invoice_and_payment_requests_reuse_one_invoice_and_provider_attempt(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB/InnoDB and pcntl.');
        }

        config([
            'subscription_billing.enabled' => true,
            'subscription_billing.tax_rate_basis_points' => 0,
            'subscription_billing.midtrans.server_key' => 'SB-concurrency-test-key',
            'subscription_billing.midtrans.is_production' => false,
            'subscription_billing.midtrans.live_payments_enabled' => false,
            'subscription_billing.invoice_expiration_minutes' => 60,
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
        $invoiceKey = 'concurrent-invoice-key-0001';
        $invoiceIds = $this->race(
            fn (): int => $this->issueInvoiceInChild($ownerId, $invoiceKey),
            fn (): int => $this->issueInvoiceInChild($ownerId, $invoiceKey),
        );

        $this->assertSame($invoiceIds[0], $invoiceIds[1]);
        $this->assertSame(1, DB::table('subscription_invoices')->count());

        $invoiceId = $invoiceIds[0];
        $providerCalls = tempnam(sys_get_temp_dir(), 'subscription-provider-call-');
        $this->assertNotFalse($providerCalls);
        file_put_contents($providerCalls, '');
        Http::preventStrayRequests();
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => function (HttpRequest $request) use ($providerCalls) {
                file_put_contents($providerCalls, "called\n", FILE_APPEND | LOCK_EX);
                usleep(300_000);

                return Http::response([
                    'token' => 'concurrency-test-token',
                    'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/concurrency-test',
                ], 201);
            },
        ]);

        $paymentIds = $this->race(
            fn (): int => $this->startPaymentInChild($ownerId, $invoiceId, 'concurrent-payment-key-0001'),
            fn (): int => $this->startPaymentInChild($ownerId, $invoiceId, 'concurrent-payment-key-0002'),
        );

        $this->assertSame($paymentIds[0], $paymentIds[1]);
        $this->assertSame(1, DB::table('subscription_payments')->count());
        $this->assertSame(1, count(file($providerCalls, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)));
        $this->assertDatabaseHas('subscription_payments', [
            'id' => $paymentIds[0],
            'status' => SubscriptionPaymentStatus::PENDING->value,
        ]);
        unlink($providerCalls);
    }

    private function issueInvoiceInChild(int $ownerId, string $key): int
    {
        DB::disconnect();

        return (int) app(SubscriptionInvoiceEngine::class)
            ->issue(User::query()->findOrFail($ownerId), 'starter', BillingInterval::MONTHLY, $key)->id;
    }

    private function startPaymentInChild(int $ownerId, int $invoiceId, string $key): int
    {
        DB::disconnect();

        $payment = app(SubscriptionPaymentCheckout::class)
            ->start(User::query()->findOrFail($ownerId), $invoiceId, 'qris', $key);

        return (int) SubscriptionPayment::query()->where('reference', $payment['reference'])->value('id');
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
