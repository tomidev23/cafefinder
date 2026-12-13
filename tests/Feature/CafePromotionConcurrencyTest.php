<?php

namespace Tests\Feature;

use App\Enums\BillingInterval;
use App\Enums\SubscriptionFeatureCode;
use App\Enums\SubscriptionPaymentApplicationStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\CafePromotion;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanFeature;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use App\Services\CafePromotionService;
use App\Services\SubscriptionDowngradePromotionSelectionService;
use App\Services\SubscriptionInvoiceEngine;
use App\Services\SubscriptionLifecycle;
use App\Services\SubscriptionPaymentApplication;
use Database\Seeders\SubscriptionPlanCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\IsolatedConcurrencyDatabase;
use Tests\TestCase;
use Throwable;

class CafePromotionConcurrencyTest extends TestCase
{
    use IsolatedConcurrencyDatabase;

    public function test_concurrent_owner_activations_cannot_exceed_growth_slot_limit(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB/InnoDB and pcntl.');
        }

        config([
            'subscriptions.entitlements_enabled' => true,
            'subscriptions.features.promotional_slots' => true,
        ]);
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        $owner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now(), 'deactivated_at' => null]);
        $cafe = Cafe::factory()->for($owner, 'owner')->create([
            'verification_status' => 'approved', 'archived_at' => null, 'suspended_at' => null, 'is_open' => true,
        ]);
        $plan = SubscriptionPlan::query()->where('slug', 'growth')->firstOrFail();
        SubscriptionPlanFeature::query()->where('subscription_plan_id', $plan->id)
            ->where('feature_code', SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value)
            ->update(['is_implemented' => true]);
        $price = SubscriptionPlanPrice::query()->where('subscription_plan_id', $plan->id)->where('billing_interval', 'monthly')->firstOrFail();
        Subscription::factory()->for($cafe)->for($price, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => now()->subDay(),
            'current_period_ends_at' => now()->addMonth(),
        ]);
        $promotions = [];
        foreach (['Race one', 'Race two'] as $title) {
            $promotions[] = app(CafePromotionService::class)->createDraft($cafe, $owner, [
                'title' => $title,
                'starts_at' => now()->subMinute()->toISOString(),
                'ends_at' => now()->addDay()->toISOString(),
            ]);
        }

        $ownerId = (int) $owner->id;
        $promotionIds = array_map(fn (CafePromotion $promotion): int => (int) $promotion->id, $promotions);
        $results = $this->race(
            fn (): string => $this->activateInChild($ownerId, $promotionIds[0]),
            fn (): string => $this->activateInChild($ownerId, $promotionIds[1]),
        );

        sort($results);
        $this->assertSame(['active', 'denied'], $results);
        $this->assertSame(1, DB::table('cafe_promotions')->where('cafe_id', $cafe->id)->where('status', 'active')->count());
        $this->assertSame(1, DB::table('platform_audit_logs')->where('action', 'promotion.activated')->count());
        $this->assertSame(1, DB::table('cafe_promotions')->where('cafe_id', $cafe->id)->where('status', 'draft')->count());
    }

    public function test_concurrent_promotion_activation_and_verified_downgrade_cannot_exceed_new_limit(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB/InnoDB and pcntl.');
        }

        config([
            'subscriptions.entitlements_enabled' => true,
            'subscriptions.features.promotional_slots' => true,
            'subscription_billing.enabled' => true,
            'subscription_billing.tax_rate_basis_points' => 0,
            'subscription_billing.invoice_expiration_minutes' => 10080,
        ]);
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        DB::table('subscription_plan_features')->whereIn('subscription_plan_id', function ($query): void {
            $query->select('id')->from('subscription_plans')->whereIn('slug', ['growth', 'pro']);
        })->where('feature_code', SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value)->update(['is_implemented' => true]);

        $owner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now(), 'deactivated_at' => null]);
        $cafe = Cafe::factory()->for($owner, 'owner')->create([
            'verification_status' => 'approved', 'archived_at' => null, 'suspended_at' => null, 'is_open' => true,
        ]);
        $proPrice = SubscriptionPlanPrice::query()->whereHas('plan', fn ($query) => $query->where('slug', 'pro'))
            ->where('billing_interval', 'monthly')->firstOrFail();
        $periodEnd = now()->utc()->addDays(2)->toImmutable();
        Subscription::factory()->for($cafe)->for($proPrice, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => $periodEnd->subMonthNoOverflow(),
            'current_period_ends_at' => $periodEnd,
            'billing_anchor_day' => $periodEnd->day,
        ]);

        $promotions = [];
        foreach (['Older', 'Newer', 'Racing'] as $index => $title) {
            $promotion = app(CafePromotionService::class)->createDraft($cafe, $owner, [
                'title' => $title,
                'starts_at' => now()->subMinutes(10 - $index)->toISOString(),
                'ends_at' => now()->addDays(10)->toISOString(),
            ]);
            $promotions[] = $promotion;
        }
        app(CafePromotionService::class)->activate($promotions[0], $owner);
        app(CafePromotionService::class)->activate($promotions[1], $owner);

        app(SubscriptionLifecycle::class)->scheduleDowngrade($owner, 'growth', BillingInterval::MONTHLY);
        $invoice = app(SubscriptionInvoiceEngine::class)->issue(
            $owner,
            'growth',
            BillingInterval::MONTHLY,
            'concurrent-promo-downgrade-'.str()->random(10),
        );
        $payment = new SubscriptionPayment;
        $payment->forceFill([
            'subscription_invoice_id' => $invoice->id,
            'reference' => 'SP-'.str()->ulid(),
            'provider' => 'midtrans',
            'provider_order_id' => 'CF'.str()->ulid(),
            'idempotency_key' => hash('sha256', 'promo-downgrade-'.$invoice->id),
            'payment_method' => 'qris',
            'currency' => 'IDR',
            'amount' => $invoice->total_amount,
            'status' => SubscriptionPaymentStatus::PENDING,
            'application_status' => SubscriptionPaymentApplicationStatus::PENDING,
            'expires_at' => $invoice->expires_at,
        ])->save();
        $providerStatus = [
            'order_id' => $payment->provider_order_id,
            'status_code' => '200',
            'gross_amount' => $invoice->total_amount.'.00',
            'transaction_status' => 'settlement',
            'transaction_id' => 'downgrade-settlement-'.str()->random(10),
            'payment_type' => 'qris',
            'currency' => 'IDR',
            'settlement_time' => $periodEnd->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
            'fraud_status' => 'accept',
        ];
        $this->travelTo($periodEnd);

        $ownerId = (int) $owner->id;
        $racingPromotionId = (int) $promotions[2]->id;
        $paymentId = (int) $payment->id;
        $results = $this->race(
            fn (): string => $this->activateInChild($ownerId, $racingPromotionId),
            fn (): string => $this->applyDowngradeInChild($paymentId, $providerStatus),
        );

        sort($results);
        $this->assertContains($results, [['active', 'applied'], ['applied', 'denied']]);
        $this->assertSame(1, DB::table('cafe_promotions')->where('cafe_id', $cafe->id)->where('status', 'active')->count());
        $this->assertSame(SubscriptionStatus::ACTIVE->value, DB::table('subscriptions')->where('cafe_id', $cafe->id)->value('status'));
        $this->assertSame($invoice->subscription_plan_price_id, DB::table('subscriptions')->where('cafe_id', $cafe->id)->value('subscription_plan_price_id'));
        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'application_status' => SubscriptionPaymentApplicationStatus::APPLIED->value,
        ]);
        $this->assertGreaterThanOrEqual(1, DB::table('cafe_promotions')->where('cafe_id', $cafe->id)->where('status', 'paused')->count());
    }

    public function test_concurrent_owner_selection_and_verified_downgrade_are_applied_or_rejected_atomically(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB/InnoDB and pcntl.');
        }

        config([
            'subscriptions.entitlements_enabled' => true,
            'subscriptions.features.promotional_slots' => true,
            'subscription_billing.enabled' => true,
            'subscription_billing.tax_rate_basis_points' => 0,
            'subscription_billing.invoice_expiration_minutes' => 10080,
        ]);
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        DB::table('subscription_plan_features')->whereIn('subscription_plan_id', function ($query): void {
            $query->select('id')->from('subscription_plans')->whereIn('slug', ['growth', 'pro']);
        })->where('feature_code', SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value)
            ->update(['is_implemented' => true]);

        $owner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now(), 'deactivated_at' => null]);
        $cafe = Cafe::factory()->for($owner, 'owner')->create([
            'verification_status' => 'approved', 'archived_at' => null, 'suspended_at' => null, 'is_open' => true,
        ]);
        $proPrice = SubscriptionPlanPrice::query()->whereHas('plan', fn ($query) => $query->where('slug', 'pro'))
            ->where('billing_interval', 'monthly')->firstOrFail();
        $periodEnd = now()->utc()->addDays(2)->toImmutable();
        Subscription::factory()->for($cafe)->for($proPrice, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => $periodEnd->subMonthNoOverflow(),
            'current_period_ends_at' => $periodEnd,
            'billing_anchor_day' => $periodEnd->day,
        ]);

        $promotions = [];
        foreach (['Fallback older', 'Owner preferred', 'Fallback newer'] as $title) {
            $promotion = app(CafePromotionService::class)->createDraft($cafe, $owner, [
                'title' => $title,
                'starts_at' => now()->subMinute()->toISOString(),
                'ends_at' => now()->addDays(10)->toISOString(),
            ]);
            $promotions[] = app(CafePromotionService::class)->activate($promotion, $owner);
        }

        $subscription = app(SubscriptionLifecycle::class)->scheduleDowngrade($owner, 'growth', BillingInterval::MONTHLY);
        $scheduleKey = (string) $subscription->scheduled_plan_change_key;
        $invoice = app(SubscriptionInvoiceEngine::class)->issue(
            $owner,
            'growth',
            BillingInterval::MONTHLY,
            'selection-race-'.str()->random(14),
        );
        $payment = new SubscriptionPayment;
        $payment->forceFill([
            'subscription_invoice_id' => $invoice->id,
            'reference' => 'SP-'.str()->ulid(),
            'provider' => 'midtrans',
            'provider_order_id' => 'CF'.str()->ulid(),
            'idempotency_key' => hash('sha256', 'selection-race-'.$invoice->id),
            'payment_method' => 'qris',
            'currency' => 'IDR',
            'amount' => $invoice->total_amount,
            'status' => SubscriptionPaymentStatus::PENDING,
            'application_status' => SubscriptionPaymentApplicationStatus::PENDING,
            'expires_at' => $invoice->expires_at,
        ])->save();
        $providerStatus = [
            'order_id' => $payment->provider_order_id,
            'status_code' => '200',
            'gross_amount' => $invoice->total_amount.'.00',
            'transaction_status' => 'settlement',
            'transaction_id' => 'selection-race-settlement-'.str()->random(10),
            'payment_type' => 'qris',
            'currency' => 'IDR',
            'settlement_time' => $periodEnd->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
            'fraud_status' => 'accept',
        ];
        $this->travelTo($periodEnd);

        $ownerId = (int) $owner->id;
        $preferredPromotionId = (int) $promotions[1]->id;
        $paymentId = (int) $payment->id;
        $results = $this->race(
            fn (): string => $this->saveSelectionInChild($ownerId, $scheduleKey, $preferredPromotionId),
            fn (): string => $this->applyDowngradeInChild($paymentId, $providerStatus),
        );

        sort($results);
        $this->assertContains($results, [['applied', 'selected'], ['applied', 'stale']]);
        $this->assertSame(1, DB::table('cafe_promotions')->where('cafe_id', $cafe->id)
            ->where('status', 'active')->count());
        $activePromotionId = (int) DB::table('cafe_promotions')->where('cafe_id', $cafe->id)
            ->where('status', 'active')->value('id');
        $this->assertSame(in_array('selected', $results, true)
            ? $preferredPromotionId
            : (int) $promotions[0]->id, $activePromotionId);
        $this->assertSame(3, DB::table('cafe_promotions')->where('cafe_id', $cafe->id)->count());
        $this->assertDatabaseHas('subscriptions', [
            'id' => $subscription->id,
            'subscription_plan_price_id' => $invoice->subscription_plan_price_id,
            'scheduled_subscription_plan_price_id' => null,
            'scheduled_plan_change_key' => null,
        ]);
        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'application_status' => SubscriptionPaymentApplicationStatus::APPLIED->value,
        ]);
        $this->assertSame(in_array('selected', $results, true) ? 1 : 0,
            DB::table('subscription_downgrade_promotion_selections')->whereNull('deselected_at')->count());
        $this->assertSame(2, DB::table('cafe_promotions')->where('cafe_id', $cafe->id)->where('status', 'paused')->count());
    }

    private function activateInChild(int $ownerId, int $promotionId): string
    {
        DB::disconnect();
        try {
            $owner = User::query()->findOrFail($ownerId);
            $promotion = CafePromotion::query()->findOrFail($promotionId);

            return app(CafePromotionService::class)->activate($promotion, $owner)->status->value;
        } catch (ValidationException) {
            return 'denied';
        }
    }

    /** @param array<string, mixed> $providerStatus */
    private function applyDowngradeInChild(int $paymentId, array $providerStatus): string
    {
        DB::disconnect();

        return app(SubscriptionPaymentApplication::class)->apply($paymentId, $providerStatus)
            ? 'applied'
            : 'not_applied';
    }

    private function saveSelectionInChild(int $ownerId, string $scheduleKey, int $promotionId): string
    {
        DB::disconnect();
        try {
            $owner = User::query()->findOrFail($ownerId);
            app(SubscriptionDowngradePromotionSelectionService::class)
                ->saveSelection($owner, $scheduleKey, [$promotionId]);

            return 'selected';
        } catch (HttpException $exception) {
            return $exception->getStatusCode() === 409 ? 'stale' : 'denied';
        }
    }

    /** @return array{string, string} */
    private function race(callable $first, callable $second): array
    {
        DB::disconnect();
        $paths = [tempnam(sys_get_temp_dir(), 'cafe-promo-race-'), tempnam(sys_get_temp_dir(), 'cafe-promo-race-')];
        $children = [];

        foreach ([$first, $second] as $index => $operation) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::disconnect();
                try {
                    usleep(50_000);
                    file_put_contents($paths[$index], $operation());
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
        $this->assertNotFalse($results[0]);
        $this->assertNotFalse($results[1]);
        $this->assertNotContains('QueryException', $results);
        $this->assertNotContains('RuntimeException', $results);

        return [(string) $results[0], (string) $results[1]];
    }
}
