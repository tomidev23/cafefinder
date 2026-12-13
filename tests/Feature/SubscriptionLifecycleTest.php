<?php

namespace Tests\Feature;

use App\Contracts\VerifiedSubscriptionPayment;
use App\Enums\BillingInterval;
use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\PlatformAuditLog;
use App\Models\Subscription;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use App\Services\SubscriptionLifecycle;
use App\Services\SubscriptionPeriod;
use Carbon\CarbonImmutable;
use Database\Seeders\SubscriptionPlanCatalogSeeder;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class SubscriptionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SubscriptionPlanCatalogSeeder::class);
    }

    public function test_growth_trial_is_disabled_by_default_and_creates_no_subscription(): void
    {
        [$owner] = $this->ownerWithCafe();

        try {
            app(SubscriptionLifecycle::class)->startGrowthTrial($owner);
            $this->fail('Trial rollout must default to disabled.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('subscriptions', 0);
        }
    }

    public function test_growth_trial_is_idempotent_verified_and_exactly_fourteen_days(): void
    {
        $trialStartsAt = now()->addMinute()->startOfSecond();
        $this->travelTo($trialStartsAt);
        config([
            'subscriptions.trial_rollout_enabled' => true,
            'subscriptions.growth_trial_benefits_enabled' => true,
        ]);
        [$owner, $cafe] = $this->ownerWithCafe();

        $lifecycle = app(SubscriptionLifecycle::class);
        $first = $lifecycle->startGrowthTrial($owner);
        $retry = $lifecycle->startGrowthTrial($owner);

        $this->assertSame($first->id, $retry->id);
        $this->assertSame(SubscriptionStatus::TRIALING, $first->status);
        $this->assertSame('growth', $first->price->plan->slug);
        $this->assertSame(
            $trialStartsAt->copy()->addDays(14)->utc()->format('Y-m-d H:i:s'),
            $first->trial_ends_at->utc()->format('Y-m-d H:i:s'),
        );
        $this->assertNull($first->current_period_starts_at);
        $this->assertDatabaseCount('subscriptions', 1);
        $this->assertDatabaseCount('platform_audit_logs', 1);
        $this->assertSame($cafe->id, $first->cafe_id);
    }

    public function test_trial_requires_an_active_verified_owner_and_approved_operational_cafe(): void
    {
        config([
            'subscriptions.trial_rollout_enabled' => true,
            'subscriptions.growth_trial_benefits_enabled' => true,
        ]);
        [$unverifiedOwner, $unverifiedCafe] = $this->ownerWithCafe([], ['email_verified_at' => null]);
        [$inactiveOwner] = $this->ownerWithCafe([], ['deactivated_at' => now()]);
        [$pendingOwner, $pendingCafe] = $this->ownerWithCafe(['verification_status' => 'pending']);
        [$suspendedOwner] = $this->ownerWithCafe(['suspended_at' => now()]);
        [$archivedOwner] = $this->ownerWithCafe(['archived_at' => now()]);

        foreach ([$unverifiedOwner, $inactiveOwner] as $owner) {
            try {
                app(SubscriptionLifecycle::class)->startGrowthTrial($owner);
                $this->fail('An ineligible owner or cafe must not receive a trial.');
            } catch (HttpExceptionInterface) {
                $this->assertDatabaseCount('subscriptions', 0);
            }
        }

        foreach ([$pendingOwner, $suspendedOwner, $archivedOwner] as $owner) {
            try {
                app(SubscriptionLifecycle::class)->startGrowthTrial($owner);
                $this->fail('An ineligible owner or cafe must not receive a trial.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('subscriptions', 0);
            }
        }

        $this->assertNotSame($unverifiedCafe->id, $pendingCafe->id);
    }

    public function test_an_expired_trial_remains_recorded_and_cannot_be_restarted(): void
    {
        config([
            'subscriptions.trial_rollout_enabled' => true,
            'subscriptions.growth_trial_benefits_enabled' => true,
        ]);
        [$owner, $cafe] = $this->ownerWithCafe();
        $trial = app(SubscriptionLifecycle::class)->startGrowthTrial($owner);

        $this->travelTo($trial->trial_ends_at);
        $summary = app(SubscriptionLifecycle::class)->ownerSummary($owner);
        $this->assertSame('expired', $summary['subscription']['status']);
        $this->assertSame(0, $summary['subscription']['trialRemainingDays']);
        $this->assertSame($trial->trial_ends_at->toISOString(), $summary['subscription']['expiresAt']);
        app(SubscriptionLifecycle::class)->processDueTransitions();

        $this->assertDatabaseHas('subscriptions', [
            'id' => $trial->id,
            'cafe_id' => $cafe->id,
            'status' => SubscriptionStatus::EXPIRED->value,
            'trial_starts_at' => $trial->trial_starts_at,
        ]);

        try {
            app(SubscriptionLifecycle::class)->startGrowthTrial($owner);
            $this->fail('An expired trial must remain a used trial.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('subscriptions', 1);
        }
    }

    public function test_trial_expiration_is_exact_and_does_not_start_grace_period(): void
    {
        config([
            'subscriptions.trial_rollout_enabled' => true,
            'subscriptions.growth_trial_benefits_enabled' => true,
        ]);
        [$owner] = $this->ownerWithCafe();
        $trial = app(SubscriptionLifecycle::class)->startGrowthTrial($owner);

        $this->travelTo($trial->trial_ends_at->subSecond());
        $this->assertSame(0, app(SubscriptionLifecycle::class)->processDueTransitions());
        $this->assertDatabaseHas('subscriptions', ['id' => $trial->id, 'status' => 'trialing']);

        $this->travelTo($trial->trial_ends_at);
        $this->assertSame(1, app(SubscriptionLifecycle::class)->processDueTransitions());
        $this->assertDatabaseHas('subscriptions', [
            'id' => $trial->id,
            'status' => 'expired',
            'grace_period_ends_at' => null,
        ]);
        $this->assertDatabaseCount('platform_audit_logs', 2);
    }

    public function test_paid_period_expiration_starts_exactly_seven_days_of_grace(): void
    {
        $this->travelTo('2026-12-12 03:00:00');
        [$owner, $cafe] = $this->ownerWithCafe();
        $subscription = $this->paidSubscription($cafe, '2026-12-20 00:00:00');
        $subscription->forceFill(['billing_anchor_day' => 31])->save();
        $lifecycle = app(SubscriptionLifecycle::class);

        $this->travelTo('2026-12-20 00:00:00');
        $summary = $lifecycle->ownerSummary($owner);
        $this->assertSame('past_due', $summary['subscription']['status']);
        $this->assertSame('2026-12-27T00:00:00.000000Z', $summary['subscription']['graceEndsAt']);
        $this->assertSame(1, $lifecycle->processDueTransitions());
        $this->assertDatabaseHas('subscriptions', [
            'id' => $subscription->id,
            'status' => 'past_due',
            'grace_period_ends_at' => '2026-12-27 00:00:00',
            'billing_anchor_day' => 31,
        ]);

        $this->travelTo('2026-12-27 00:00:00');
        $this->assertSame(1, $lifecycle->processDueTransitions());
        $this->assertDatabaseHas('subscriptions', [
            'id' => $subscription->id,
            'status' => 'expired',
            'billing_anchor_day' => 31,
        ]);
    }

    public function test_delayed_scheduler_expires_subscription_without_extending_grace(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        $subscription = $this->paidSubscription($cafe, now()->subDays(10));

        $this->assertSame(2, app(SubscriptionLifecycle::class)->processDueTransitions());
        $this->assertDatabaseHas('subscriptions', [
            'id' => $subscription->id,
            'status' => 'expired',
            'grace_period_ends_at' => $subscription->current_period_ends_at->addDays(7)->toDateTimeString(),
        ]);
        $this->assertDatabaseCount('platform_audit_logs', 2);
        $this->assertSame(0, app(SubscriptionLifecycle::class)->processDueTransitions());
        $this->assertNotNull($owner->fresh());
    }

    public function test_scheduled_cancellation_can_be_withdrawn_idempotently_and_skips_grace(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        $subscription = $this->paidSubscription($cafe, now()->addDays(3));
        $lifecycle = app(SubscriptionLifecycle::class);

        $scheduled = $lifecycle->scheduleCancellation($owner);
        $this->assertTrue($scheduled->cancel_at_period_end);
        $this->assertSame($scheduled->current_period_ends_at->toISOString(), $scheduled->cancellation_scheduled_at->toISOString());
        $this->assertSame($scheduled->id, $lifecycle->scheduleCancellation($owner)->id);

        $withdrawn = $lifecycle->withdrawCancellation($owner);
        $this->assertFalse($withdrawn->cancel_at_period_end);
        $this->assertNull($withdrawn->cancellation_scheduled_at);
        $this->assertSame($withdrawn->id, $lifecycle->withdrawCancellation($owner)->id);

        $lifecycle->scheduleCancellation($owner);
        $this->travelTo($subscription->current_period_ends_at);
        $this->assertSame(1, $lifecycle->processDueTransitions());
        $this->assertDatabaseHas('subscriptions', [
            'id' => $subscription->id,
            'status' => 'canceled',
            'grace_period_ends_at' => null,
        ]);
    }

    public function test_subscription_periods_use_calendar_intervals_without_month_overflow(): void
    {
        $periods = app(SubscriptionPeriod::class);

        $this->assertSame('2024-02-29T12:00:00+00:00', $periods->end(
            CarbonImmutable::parse('2024-01-31 12:00:00', 'UTC'), BillingInterval::MONTHLY,
        )->toIso8601String());
        $this->assertSame('2023-02-28T12:00:00+00:00', $periods->end(
            CarbonImmutable::parse('2023-01-31 12:00:00', 'UTC'), BillingInterval::MONTHLY,
        )->toIso8601String());
        $this->assertSame('2025-02-28T12:00:00+00:00', $periods->end(
            CarbonImmutable::parse('2024-02-29 12:00:00', 'UTC'), BillingInterval::ANNUAL, 29,
        )->toIso8601String());
    }

    public function test_monthly_billing_anchor_survives_short_months(): void
    {
        $periods = app(SubscriptionPeriod::class);
        $start = CarbonImmutable::parse('2025-01-31 10:00:00', 'UTC');
        $february = $periods->end($start, BillingInterval::MONTHLY, 31);
        $march = $periods->end($february, BillingInterval::MONTHLY, 31);

        $this->assertSame('2025-02-28T10:00:00+00:00', $february->toIso8601String());
        $this->assertSame('2025-03-31T10:00:00+00:00', $march->toIso8601String());

        $april = $periods->end(CarbonImmutable::parse('2025-03-31 10:00:00', 'UTC'), BillingInterval::MONTHLY, 31);
        $may = $periods->end($april, BillingInterval::MONTHLY, 31);

        $this->assertSame('2025-04-30T10:00:00+00:00', $april->toIso8601String());
        $this->assertSame('2025-05-31T10:00:00+00:00', $may->toIso8601String());
    }

    public function test_annual_february_29_anchor_returns_on_the_next_leap_year(): void
    {
        $periods = app(SubscriptionPeriod::class);
        $start = CarbonImmutable::parse('2024-02-29 10:00:00', 'UTC');
        $nonLeapYear = $periods->end($start, BillingInterval::ANNUAL, 29);
        $nextYear = $periods->end($nonLeapYear, BillingInterval::ANNUAL, 29);
        $followingYear = $periods->end($nextYear, BillingInterval::ANNUAL, 29);
        $leapYear = $periods->end($followingYear, BillingInterval::ANNUAL, 29);

        $this->assertSame('2025-02-28T10:00:00+00:00', $nonLeapYear->toIso8601String());
        $this->assertSame('2026-02-28T10:00:00+00:00', $nextYear->toIso8601String());
        $this->assertSame('2027-02-28T10:00:00+00:00', $followingYear->toIso8601String());
        $this->assertSame('2028-02-29T10:00:00+00:00', $leapYear->toIso8601String());
    }

    public function test_owner_can_schedule_replace_and_cancel_downgrade_without_changing_current_plan(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        $proPrice = SubscriptionPlanPrice::query()
            ->where('billing_interval', BillingInterval::MONTHLY->value)
            ->whereHas('plan', fn ($query) => $query->where('slug', 'pro'))
            ->firstOrFail();
        $subscription = Subscription::factory()->for($cafe)->for($proPrice, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => now()->subMonth(),
            'current_period_ends_at' => now()->addDays(10),
            'billing_anchor_day' => 31,
        ]);
        $lifecycle = app(SubscriptionLifecycle::class);

        $scheduled = $lifecycle->scheduleDowngrade($owner, 'growth', BillingInterval::MONTHLY);
        $firstScheduleKey = $scheduled->scheduled_plan_change_key;
        $this->assertIsString($firstScheduleKey);
        $growthPrice = $scheduled->scheduledPrice;
        $this->assertSame($proPrice->id, $scheduled->subscription_plan_price_id);
        $this->assertSame('active', $scheduled->status->value);
        $this->assertSame($scheduled->current_period_ends_at->toISOString(), $scheduled->scheduled_plan_change_at->toISOString());
        $this->assertSame(31, $scheduled->billing_anchor_day);
        $this->assertSame('growth', $growthPrice->plan->slug);
        $this->assertSame('growth', app(SubscriptionLifecycle::class)->ownerSummary($owner)['subscription']['scheduledDowngrade']['plan']);

        $replacement = $lifecycle->scheduleDowngrade($owner, 'starter', BillingInterval::MONTHLY);
        $this->assertSame($proPrice->id, $replacement->subscription_plan_price_id);
        $this->assertSame('starter', $replacement->scheduledPrice->plan->slug);
        $this->assertNotSame($firstScheduleKey, $replacement->scheduled_plan_change_key);
        $this->assertDatabaseCount('platform_audit_logs', 2);

        $canceled = $lifecycle->cancelScheduledDowngrade($owner);
        $this->assertNull($canceled->scheduled_subscription_plan_price_id);
        $this->assertNull($canceled->scheduled_plan_change_at);
        $this->assertNull($canceled->scheduled_plan_change_key);
        $this->assertDatabaseCount('platform_audit_logs', 3);
    }

    public function test_downgrade_is_idempotent_and_conflicts_with_scheduled_cancellation(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        $subscription = $this->paidSubscription($cafe, now()->addDays(10));
        $lifecycle = app(SubscriptionLifecycle::class);

        $first = $lifecycle->scheduleDowngrade($owner, 'starter', BillingInterval::MONTHLY);
        $scheduleKey = $first->scheduled_plan_change_key;
        $auditCount = PlatformAuditLog::query()->count();
        $retry = $lifecycle->scheduleDowngrade($owner, 'starter', BillingInterval::MONTHLY);

        $this->assertSame($first->id, $retry->id);
        $this->assertSame($scheduleKey, $retry->scheduled_plan_change_key);
        $this->assertSame($auditCount, PlatformAuditLog::query()->count());
        $this->assertSame($subscription->subscription_plan_price_id, $retry->subscription_plan_price_id);

        try {
            $lifecycle->scheduleCancellation($owner);
            $this->fail('Cancellation must not overwrite a scheduled downgrade.');
        } catch (ValidationException) {
            $this->assertNotNull($retry->fresh()->scheduled_subscription_plan_price_id);
        }
    }

    public function test_invalid_upgrade_interval_and_cross_cafe_downgrade_are_rejected(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        [, $otherCafe] = $this->ownerWithCafe();
        $proPrice = SubscriptionPlanPrice::query()
            ->where('billing_interval', BillingInterval::MONTHLY->value)
            ->whereHas('plan', fn ($query) => $query->where('slug', 'pro'))
            ->firstOrFail();
        Subscription::factory()->for($cafe)->for($proPrice, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => now()->subMonth(),
            'current_period_ends_at' => now()->addDays(10),
        ]);

        foreach ([['pro', BillingInterval::MONTHLY], ['starter', BillingInterval::ANNUAL]] as [$slug, $interval]) {
            try {
                app(SubscriptionLifecycle::class)->scheduleDowngrade($owner, $slug, $interval);
                $this->fail('Invalid downgrade targets and interval changes must be rejected.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('platform_audit_logs', 0);
            }
        }

        $starterPrice = SubscriptionPlanPrice::query()
            ->where('billing_interval', BillingInterval::MONTHLY->value)
            ->whereHas('plan', fn ($query) => $query->where('slug', 'starter'))
            ->firstOrFail();
        $starterPrice->forceFill(['effective_until' => now()->addDays(2)])->save();

        try {
            app(SubscriptionLifecycle::class)->scheduleDowngrade($owner, 'starter', BillingInterval::MONTHLY);
            $this->fail('A price version expiring before renewal must not be scheduled.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('platform_audit_logs', 0);
        }

        $otherOwner = User::query()->findOrFail($otherCafe->owner_id);
        try {
            app(SubscriptionLifecycle::class)->scheduleDowngrade($otherOwner, 'starter', BillingInterval::MONTHLY);
            $this->fail('An owner cannot schedule a change for another cafe.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('platform_audit_logs', 0);
        }
    }

    public function test_renewal_price_uses_scheduled_price_without_applying_it(): void
    {
        [, $cafe] = $this->ownerWithCafe();
        $proPrice = SubscriptionPlanPrice::query()
            ->where('billing_interval', BillingInterval::MONTHLY->value)
            ->whereHas('plan', fn ($query) => $query->where('slug', 'pro'))
            ->firstOrFail();
        $subscription = Subscription::factory()->for($cafe)->for($proPrice, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => now()->subMonth(),
            'current_period_ends_at' => now()->addDays(10),
            'billing_anchor_day' => 31,
        ]);
        $owner = User::query()->findOrFail($cafe->owner_id);
        app(SubscriptionLifecycle::class)->scheduleDowngrade($owner, 'starter', BillingInterval::MONTHLY);
        $target = app(SubscriptionLifecycle::class)->renewalPrice($subscription->fresh());

        $this->assertSame('starter', $target->plan->slug);
        $this->assertSame($proPrice->id, $subscription->fresh()->subscription_plan_price_id);
        $this->assertSame('active', $subscription->fresh()->status->value);

        $this->travelTo($subscription->current_period_ends_at);
        $this->assertSame(1, app(SubscriptionLifecycle::class)->processDueTransitions());
        $this->assertSame('pro', $subscription->fresh()->price->plan->slug);
        $this->assertSame('starter', $subscription->fresh()->scheduledPrice->plan->slug);
    }

    public function test_verified_payment_period_keeps_anchor_and_rejects_unverified_context(): void
    {
        [, $cafe] = $this->ownerWithCafe();
        $price = SubscriptionPlanPrice::query()
            ->where('billing_interval', BillingInterval::MONTHLY->value)
            ->whereHas('plan', fn ($query) => $query->where('slug', 'growth'))
            ->firstOrFail();
        $subscription = Subscription::factory()->for($cafe)->for($price, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => CarbonImmutable::parse('2027-01-31 08:00:00', 'UTC'),
            'current_period_ends_at' => CarbonImmutable::parse('2027-02-28 08:00:00', 'UTC'),
            'billing_anchor_day' => 31,
        ]);
        $payment = new class($subscription->id, $price->amount) implements VerifiedSubscriptionPayment
        {
            public function __construct(private readonly int $id, private readonly int $amount) {}

            public function subscriptionId(): int
            {
                return $this->id;
            }

            public function amountInRupiah(): int
            {
                return $this->amount;
            }

            public function currency(): string
            {
                return 'IDR';
            }

            public function paidAt(): CarbonImmutable
            {
                return CarbonImmutable::parse('2027-02-20 08:00:00', 'UTC');
            }

            public function providerReference(): string
            {
                return 'provider-ref-test';
            }
        };

        $this->travelTo('2027-02-20 08:00:00');
        $period = app(SubscriptionLifecycle::class)->prepareVerifiedPaymentPeriod($subscription, $payment);
        $this->assertSame('2027-02-28T08:00:00+00:00', $period['startsAt']->toIso8601String());
        $this->assertSame('2027-03-31T08:00:00+00:00', $period['endsAt']->toIso8601String());
        $this->assertSame(31, $period['billingAnchorDay']);
        $this->assertSame('active', $subscription->fresh()->status->value);
        $this->assertSame('2027-02-28 08:00:00', $subscription->fresh()->current_period_ends_at->toDateTimeString());

        $latePayment = new class($subscription->id, $price->amount) implements VerifiedSubscriptionPayment
        {
            public function __construct(private readonly int $id, private readonly int $amount) {}

            public function subscriptionId(): int
            {
                return $this->id;
            }

            public function amountInRupiah(): int
            {
                return $this->amount;
            }

            public function currency(): string
            {
                return 'IDR';
            }

            public function paidAt(): CarbonImmutable
            {
                return CarbonImmutable::parse('2027-03-01 08:00:00', 'UTC');
            }

            public function providerReference(): string
            {
                return 'late-provider-ref-test';
            }
        };

        $graceRenewal = app(SubscriptionLifecycle::class)->prepareVerifiedPaymentPeriod($subscription, $latePayment);
        $this->assertSame('2027-02-28T08:00:00+00:00', $graceRenewal['startsAt']->toIso8601String());
        $this->assertSame('2027-03-31T08:00:00+00:00', $graceRenewal['endsAt']->toIso8601String());
        $this->assertSame(31, $subscription->fresh()->billing_anchor_day);
        $this->assertSame('active', $subscription->fresh()->status->value);
        $this->assertSame('2027-02-28 08:00:00', $subscription->fresh()->current_period_ends_at->toDateTimeString());

        $afterGracePayment = new class($subscription->id, $price->amount) implements VerifiedSubscriptionPayment
        {
            public function __construct(private readonly int $id, private readonly int $amount) {}

            public function subscriptionId(): int
            {
                return $this->id;
            }

            public function amountInRupiah(): int
            {
                return $this->amount;
            }

            public function currency(): string
            {
                return 'IDR';
            }

            public function paidAt(): CarbonImmutable
            {
                return CarbonImmutable::parse('2027-03-08 08:00:00', 'UTC');
            }

            public function providerReference(): string
            {
                return 'after-grace-provider-ref-test';
            }
        };

        try {
            app(SubscriptionLifecycle::class)->prepareVerifiedPaymentPeriod($subscription, $afterGracePayment);
            $this->fail('A payment after grace must start a new subscription instead of extending this period.');
        } catch (ValidationException) {
            $this->assertSame('2027-02-28 08:00:00', $subscription->fresh()->current_period_ends_at->toDateTimeString());
        }

        [, $pendingCafe] = $this->ownerWithCafe();
        $pendingSubscription = Subscription::factory()->for($pendingCafe)->for($price, 'price')->create();
        $incorrectAmount = new class($pendingSubscription->id, $price->amount + 1) implements VerifiedSubscriptionPayment
        {
            public function __construct(private readonly int $id, private readonly int $amount) {}

            public function subscriptionId(): int
            {
                return $this->id;
            }

            public function amountInRupiah(): int
            {
                return $this->amount;
            }

            public function currency(): string
            {
                return 'IDR';
            }

            public function paidAt(): CarbonImmutable
            {
                return CarbonImmutable::parse('2027-02-20 08:00:00', 'UTC');
            }

            public function providerReference(): string
            {
                return 'incorrect-amount-ref-test';
            }
        };

        try {
            app(SubscriptionLifecycle::class)->prepareVerifiedPaymentPeriod($pendingSubscription, $incorrectAmount);
            $this->fail('An amount mismatch must not prepare a paid period.');
        } catch (ValidationException) {
            $this->assertSame(SubscriptionStatus::PENDING_PAYMENT, $pendingSubscription->fresh()->status);
            $this->assertNull($pendingSubscription->fresh()->current_period_starts_at);
            $this->assertNull($pendingSubscription->fresh()->billing_anchor_day);
        }
    }

    public function test_database_constraints_and_rollback_guard_preserve_billing_fields(): void
    {
        [, $cafe] = $this->ownerWithCafe();
        $subscription = $this->paidSubscription($cafe, now()->addDays(10));
        $planPriceId = SubscriptionPlanPrice::query()->whereHas('plan', fn ($query) => $query->where('slug', 'starter'))->value('id');

        try {
            DB::table('subscriptions')->where('id', $subscription->id)->update([
                'scheduled_subscription_plan_price_id' => $planPriceId,
            ]);
            $this->fail('The scheduled price and effective time must be paired.');
        } catch (QueryException) {
            $this->assertDatabaseHas('subscriptions', [
                'id' => $subscription->id,
                'scheduled_subscription_plan_price_id' => null,
                'scheduled_plan_change_at' => null,
            ]);
        }

        try {
            DB::table('subscriptions')->where('id', $subscription->id)->update([
                'billing_anchor_day' => 32,
            ]);
            $this->fail('The billing anchor must stay within calendar day bounds.');
        } catch (QueryException) {
            $this->assertNull($subscription->fresh()->billing_anchor_day);
        }

        try {
            DB::table('subscriptions')->where('id', $subscription->id)->update([
                'scheduled_subscription_plan_price_id' => 999999,
                'scheduled_plan_change_at' => now()->addDay(),
            ]);
            $this->fail('The scheduled price must reference a retained price version.');
        } catch (QueryException) {
            $this->assertNull($subscription->fresh()->scheduled_subscription_plan_price_id);
        }

        $subscription->forceFill(['billing_anchor_day' => 31])->save();
        $migration = require database_path('migrations/2026_12_11_212324_add_billing_anchor_and_scheduled_changes_to_subscriptions_table.php');

        try {
            $migration->down();
            $this->fail('Rollback must refuse to drop populated billing fields.');
        } catch (\RuntimeException) {
            $this->assertTrue(Schema::hasColumn('subscriptions', 'billing_anchor_day'));
            $this->assertSame(31, $subscription->fresh()->billing_anchor_day);
        }
    }

    public function test_downgrade_and_audit_log_are_rolled_back_together(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        $subscription = $this->paidSubscription($cafe, now()->addDays(10));
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_starts_with(strtolower(ltrim($query)), 'insert')
                && str_contains(strtolower($query), 'platform_audit_logs')) {
                throw new \RuntimeException('Simulated audit storage failure.');
            }
        });

        try {
            app(SubscriptionLifecycle::class)->scheduleDowngrade($owner, 'starter', BillingInterval::MONTHLY);
            $this->fail('A failed audit log must abort the scheduled change.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated audit storage failure.', $exception->getMessage());
            $this->assertNull($subscription->fresh()->scheduled_subscription_plan_price_id);
            $this->assertNull($subscription->fresh()->scheduled_plan_change_at);
            $this->assertNull($subscription->fresh()->scheduled_plan_change_key);
            $this->assertDatabaseCount('platform_audit_logs', 0);
        }
    }

    public function test_subscription_status_enum_rejects_illegal_transitions(): void
    {
        $this->assertFalse(SubscriptionStatus::PENDING_PAYMENT->canTransitionTo(SubscriptionStatus::ACTIVE));
        $this->assertTrue(SubscriptionStatus::ACTIVE->canTransitionTo(SubscriptionStatus::PAST_DUE));
        $this->assertFalse(SubscriptionStatus::PAST_DUE->canTransitionTo(SubscriptionStatus::ACTIVE));
        $this->assertFalse(SubscriptionStatus::TRIALING->canTransitionTo(SubscriptionStatus::ACTIVE));
        $this->assertFalse(SubscriptionStatus::EXPIRED->canTransitionTo(SubscriptionStatus::ACTIVE));
        $this->assertFalse(SubscriptionStatus::CANCELED->canTransitionTo(SubscriptionStatus::ACTIVE));
    }

    public function test_only_owner_can_access_subscription_data_contract_and_actions(): void
    {
        [$owner] = $this->ownerWithCafe();
        $visitor = User::factory()->create(['role' => 'visitor']);
        $cashierCafe = Cafe::factory()->create(['store_code' => 'SUB-STORE01']);
        $cashier = User::factory()->create([
            'role' => 'cashier',
            'cafe_id' => $cashierCafe->id,
            'store_code' => $cashierCafe->store_code,
            'cashier_pin' => 'hashed-pin-fingerprint-test',
        ]);
        $admin = User::factory()->create(['role' => 'admin']);

        foreach ([$visitor, $cashier] as $user) {
            $authenticated = $user->role === 'cashier'
                ? $this->actingAsWithCashierSession($user)
                : $this->actingAs($user);
            $authenticated->getJson(route('owner.subscription.show'))->assertForbidden();

            $authenticated = $user->role === 'cashier'
                ? $this->actingAsWithCashierSession($user)
                : $this->actingAs($user);
            $authenticated->post(route('owner.subscription.trial.start'))->assertForbidden();
        }

        $this->actingAsAdmin($admin)->getJson(route('owner.subscription.show'))->assertForbidden();
        $this->actingAsAdmin($admin)->post(route('owner.subscription.trial.start'))->assertForbidden();

        $this->actingAs($owner)
            ->getJson(route('owner.subscription.show'))
            ->assertOk()
            ->assertJsonPath('data.subscription', null)
            ->assertJsonMissingPath('data.email')
            ->assertJsonPath('data.trialEligible', false);
    }

    public function test_owner_cannot_manage_another_cafes_subscription_by_submitting_an_id(): void
    {
        config([
            'subscriptions.trial_rollout_enabled' => true,
            'subscriptions.growth_trial_benefits_enabled' => true,
        ]);
        [$ownerA, $cafeA] = $this->ownerWithCafe();
        [, $cafeB] = $this->ownerWithCafe();

        $this->actingAs($ownerA)
            ->post(route('owner.subscription.trial.start'), ['cafe_id' => $cafeB->id])
            ->assertRedirect();

        $this->assertDatabaseHas('subscriptions', ['cafe_id' => $cafeA->id]);
        $this->assertDatabaseMissing('subscriptions', ['cafe_id' => $cafeB->id]);
    }

    public function test_owner_downgrade_endpoint_accepts_only_a_backend_plan_identifier(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        $proPrice = SubscriptionPlanPrice::query()
            ->where('billing_interval', BillingInterval::MONTHLY->value)
            ->whereHas('plan', fn ($query) => $query->where('slug', 'pro'))
            ->firstOrFail();
        $subscription = Subscription::factory()->for($cafe)->for($proPrice, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => now()->subMonth(),
            'current_period_ends_at' => now()->addDays(10),
        ]);

        $this->actingAs($owner)->patch(route('owner.subscription.downgrade.schedule'), [
            'plan' => 'starter',
            'billing_interval' => 'monthly',
            'amount' => 1,
            'subscription_id' => 9999,
        ])->assertRedirect()->assertSessionHas('status');

        $this->assertSame($proPrice->id, $subscription->fresh()->subscription_plan_price_id);
        $this->assertSame('starter', $subscription->fresh()->scheduledPrice->plan->slug);
        $this->assertDatabaseCount('platform_audit_logs', 1);

        $this->actingAs($owner)->patch(route('owner.subscription.downgrade.schedule'), [
            'plan' => 'pro',
            'billing_interval' => 'monthly',
        ])->assertSessionHasErrors('subscription');
        $this->assertDatabaseCount('platform_audit_logs', 1);
    }

    public function test_subscription_status_and_period_fields_are_not_mass_assignable(): void
    {
        $this->expectException(MassAssignmentException::class);

        Subscription::query()->create([
            'cafe_id' => 1,
            'subscription_plan_price_id' => 1,
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => now(),
            'current_period_ends_at' => now()->addYear(),
        ]);
    }

    public function test_subscription_model_rejects_illegal_transitions_and_price_reassignment(): void
    {
        [, $cafe] = $this->ownerWithCafe();
        $subscription = $this->paidSubscription($cafe, now()->addDays(5));
        $newPrice = SubscriptionPlanPrice::query()
            ->where('billing_interval', BillingInterval::ANNUAL->value)
            ->whereHas('plan', fn ($query) => $query->where('slug', 'pro'))
            ->firstOrFail();

        try {
            $subscription->forceFill(['status' => SubscriptionStatus::EXPIRED])->save();
            $this->fail('A direct active-to-expired transition must be rejected.');
        } catch (LogicException) {
            $this->assertDatabaseHas('subscriptions', ['id' => $subscription->id, 'status' => 'active']);
        }

        $this->expectException(LogicException::class);
        $subscription->forceFill(['subscription_plan_price_id' => $newPrice->id])->save();
    }

    public function test_subscription_history_and_related_cafe_survive_expiration(): void
    {
        [$owner, $cafe] = $this->ownerWithCafe();
        $subscription = $this->paidSubscription($cafe, now()->subDays(10));

        app(SubscriptionLifecycle::class)->processDueTransitions();

        $this->assertModelExists($subscription->fresh());
        $this->assertModelExists($cafe->fresh());
        $this->assertModelExists($owner->fresh());
        $this->assertDatabaseHas('subscriptions', ['id' => $subscription->id, 'status' => 'expired']);
    }

    public function test_cafe_archive_or_suspension_prevents_trial_activation(): void
    {
        config([
            'subscriptions.trial_rollout_enabled' => true,
            'subscriptions.growth_trial_benefits_enabled' => true,
        ]);
        [$owner, $cafe] = $this->ownerWithCafe(['suspended_at' => now()]);

        try {
            app(SubscriptionLifecycle::class)->startGrowthTrial($owner);
            $this->fail('Suspended cafes cannot start a trial.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('subscriptions', 0);
        }

        $cafe->forceFill(['suspended_at' => null, 'archived_at' => now()])->save();
        try {
            app(SubscriptionLifecycle::class)->startGrowthTrial($owner);
            $this->fail('Archived cafes cannot start a trial.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('subscriptions', 0);
        }
    }

    private function ownerWithCafe(array $cafeAttributes = [], array $ownerAttributes = []): array
    {
        $owner = User::factory()->create([
            'role' => 'owner',
            'deactivated_at' => null,
            'email_verified_at' => now(),
            ...$ownerAttributes,
        ]);
        $cafe = Cafe::factory()->create([
            'owner_id' => $owner->id,
            'verification_status' => 'approved',
            'suspended_at' => null,
            'archived_at' => null,
            ...$cafeAttributes,
        ]);

        return [$owner, $cafe];
    }

    private function paidSubscription(Cafe $cafe, mixed $periodEnd): Subscription
    {
        $price = SubscriptionPlanPrice::query()
            ->where('billing_interval', BillingInterval::MONTHLY->value)
            ->whereHas('plan', fn ($query) => $query->where('slug', 'growth'))
            ->firstOrFail();

        return Subscription::factory()->for($cafe)->for($price, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => now()->subMonth(),
            'current_period_ends_at' => $periodEnd,
        ]);
    }
}
