<?php

namespace App\Services;

use App\Contracts\VerifiedSubscriptionPayment;
use App\Enums\BillingInterval;
use App\Enums\SubscriptionStatus;
use App\Enums\UserRole;
use App\Models\Cafe;
use App\Models\PlatformAuditLog;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

class SubscriptionLifecycle
{
    /** @var list<string> */
    private const EFFECTIVE_STATUSES = [
        'pending_payment', 'trialing', 'active', 'past_due',
    ];

    public function __construct(
        private readonly SubscriptionPeriod $periods,
        private readonly SubscriptionEntitlementService $entitlements,
        private readonly CafePromotionService $promotions,
        private readonly SubscriptionDowngradePromotionSelectionService $promotionSelections,
        private readonly SubscriptionScheduleInvoiceGuard $scheduleInvoiceGuard,
    ) {}

    public function periodEnd(CarbonImmutable $startsAt, BillingInterval $interval, ?int $billingAnchorDay = null): CarbonImmutable
    {
        return $this->periods->end($startsAt, $interval, $billingAnchorDay);
    }

    public function startGrowthTrial(User $authenticatedOwner): Subscription
    {
        return DB::transaction(function () use ($authenticatedOwner): Subscription {
            $owner = User::query()->lockForUpdate()->findOrFail($authenticatedOwner->id);
            $this->assertEligibleOwner($owner);

            if (! config('subscriptions.trial_rollout_enabled')
                || ! config('subscriptions.growth_trial_benefits_enabled')) {
                $this->reject('Program trial belum tersedia untuk gerai ini.');
            }

            $cafe = Cafe::query()->where('owner_id', $owner->id)->lockForUpdate()->first();
            if (! $cafe instanceof Cafe || ! $cafe->canReceiveNewOperations()) {
                $this->reject('Trial hanya tersedia untuk gerai approved dengan owner aktif.');
            }

            $trial = Subscription::query()
                ->where('cafe_id', $cafe->id)
                ->whereNotNull('trial_starts_at')
                ->lockForUpdate()
                ->first();

            if ($trial instanceof Subscription) {
                if ($trial->status === SubscriptionStatus::TRIALING
                    && $trial->trial_ends_at?->isFuture()) {
                    return $trial;
                }

                $this->reject('Gerai ini sudah pernah menggunakan trial.');
            }

            $effective = Subscription::query()
                ->where('cafe_id', $cafe->id)
                ->whereIn('status', self::EFFECTIVE_STATUSES)
                ->lockForUpdate()
                ->first();

            if ($effective instanceof Subscription) {
                $this->reject('Gerai sudah memiliki subscription yang masih efektif.');
            }

            $price = SubscriptionPlanPrice::query()
                ->where('billing_interval', BillingInterval::MONTHLY->value)
                ->where('currency', 'IDR')
                ->where('is_available', true)
                ->where('effective_from', '<=', now())
                ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>', now()))
                ->whereHas('plan', fn ($query) => $query->where('slug', 'growth')->where('status', 'active'))
                ->orderByDesc('version')
                ->lockForUpdate()
                ->first();

            if (! $price instanceof SubscriptionPlanPrice) {
                $this->reject('Paket Growth belum tersedia untuk trial.');
            }

            $now = CarbonImmutable::instance(now());
            $subscription = new Subscription;
            $subscription->forceFill([
                'cafe_id' => $cafe->id,
                'subscription_plan_price_id' => $price->id,
                'status' => SubscriptionStatus::TRIALING,
                'trial_starts_at' => $now,
                'trial_ends_at' => $now->addDays((int) config('subscriptions.trial_days', 14)),
                'cancel_at_period_end' => false,
            ])->save();

            $this->recordTransition(null, $subscription, 'subscription.trial_started', $owner->id);

            return $subscription->refresh();
        }, attempts: 3);
    }

    public function scheduleCancellation(User $authenticatedOwner): Subscription
    {
        return DB::transaction(function () use ($authenticatedOwner): Subscription {
            $owner = User::query()->lockForUpdate()->findOrFail($authenticatedOwner->id);
            $this->assertEligibleOwner($owner);
            $cafe = $this->lockedCafeForOwner($owner);
            $subscription = $this->lockedEffectiveSubscription($cafe);

            if ($subscription->scheduled_subscription_plan_price_id !== null) {
                $this->reject('Batalkan atau selesaikan downgrade terjadwal sebelum menjadwalkan pembatalan.');
            }

            if ($subscription->cancel_at_period_end) {
                return $subscription;
            }

            if ($subscription->status !== SubscriptionStatus::ACTIVE
                || $subscription->current_period_ends_at === null
                || $subscription->current_period_ends_at->lessThanOrEqualTo(now())) {
                $this->reject('Pembatalan akhir periode hanya tersedia untuk subscription berbayar yang masih aktif.');
            }

            $this->scheduleInvoiceGuard->assertNoUnresolvedInvoiceForChange($subscription);
            $before = $this->state($subscription);
            $subscription->forceFill([
                'cancel_at_period_end' => true,
                'cancellation_scheduled_at' => $subscription->current_period_ends_at,
            ])->save();
            $this->recordTransition($before, $subscription, 'subscription.cancellation_scheduled', $owner->id);

            return $subscription->refresh();
        }, attempts: 3);
    }

    public function withdrawCancellation(User $authenticatedOwner): Subscription
    {
        return DB::transaction(function () use ($authenticatedOwner): Subscription {
            $owner = User::query()->lockForUpdate()->findOrFail($authenticatedOwner->id);
            $this->assertEligibleOwner($owner);
            $cafe = $this->lockedCafeForOwner($owner);
            $subscription = $this->lockedEffectiveSubscription($cafe);

            if (! $subscription->cancel_at_period_end) {
                return $subscription;
            }

            if ($subscription->status !== SubscriptionStatus::ACTIVE
                || $subscription->current_period_ends_at === null
                || $subscription->current_period_ends_at->lessThanOrEqualTo(now())) {
                $this->reject('Pembatalan tidak dapat ditarik setelah periode berakhir.');
            }

            $before = $this->state($subscription);
            $subscription->forceFill([
                'cancel_at_period_end' => false,
                'cancellation_scheduled_at' => null,
            ])->save();
            $this->recordTransition($before, $subscription, 'subscription.cancellation_withdrawn', $owner->id);

            return $subscription->refresh();
        }, attempts: 3);
    }

    public function scheduleDowngrade(
        User $authenticatedOwner,
        string $targetPlanSlug,
        BillingInterval $targetInterval,
    ): Subscription {
        return DB::transaction(function () use ($authenticatedOwner, $targetPlanSlug, $targetInterval): Subscription {
            $owner = User::query()->lockForUpdate()->findOrFail($authenticatedOwner->id);
            $this->assertEligibleOwner($owner);
            $cafe = $this->lockedCafeForOwner($owner);
            $subscription = $this->lockedEffectiveSubscription($cafe);
            $this->assertCanSchedulePlanChange($subscription);

            $currentPrice = SubscriptionPlanPrice::query()->with('plan')->lockForUpdate()->findOrFail(
                $subscription->subscription_plan_price_id,
            );

            if ($targetInterval !== $currentPrice->billing_interval) {
                $this->reject('Perubahan interval bulanan/tahunan belum didukung.');
            }

            $targetPlan = SubscriptionPlan::query()
                ->where('slug', $targetPlanSlug)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if ($targetPlan === null || $targetPlan->sort_order >= $currentPrice->plan->sort_order) {
                $this->reject('Pilih paket aktif dengan tingkat yang lebih rendah.');
            }

            $targetPrice = SubscriptionPlanPrice::query()
                ->where('subscription_plan_id', $targetPlan->id)
                ->where('currency', 'IDR')
                ->where('billing_interval', $currentPrice->billing_interval->value)
                ->where('is_available', true)
                ->where('effective_from', '<=', $subscription->current_period_ends_at)
                ->where(fn ($query) => $query->whereNull('effective_until')
                    ->orWhere('effective_until', '>', $subscription->current_period_ends_at))
                ->orderByDesc('version')
                ->lockForUpdate()
                ->first();

            if (! $targetPrice instanceof SubscriptionPlanPrice) {
                $this->reject('Harga paket tujuan tidak berlaku sampai tanggal renewal.');
            }

            if ((int) $subscription->scheduled_subscription_plan_price_id === (int) $targetPrice->id
                && $subscription->scheduled_plan_change_at?->equalTo($subscription->current_period_ends_at)) {
                if ($subscription->scheduled_plan_change_key === null) {
                    $this->reject('Identitas jadwal downgrade belum dapat direkonsiliasi.');
                }

                return $subscription;
            }

            $this->scheduleInvoiceGuard->assertNoUnresolvedInvoiceForChange($subscription);
            $before = $this->state($subscription);
            $this->promotionSelections->invalidateSchedule($subscription, $owner, 'schedule_replaced');
            $subscription->forceFill([
                'scheduled_subscription_plan_price_id' => $targetPrice->id,
                'scheduled_plan_change_at' => $subscription->current_period_ends_at,
                'scheduled_plan_change_key' => (string) Str::uuid(),
            ])->save();
            $this->recordTransition(
                $before,
                $subscription,
                $before['scheduled_subscription_plan_price_id'] === null
                    ? 'subscription.downgrade_scheduled'
                    : 'subscription.downgrade_target_changed',
                $owner->id,
            );

            return $subscription->refresh();
        }, attempts: 3);
    }

    public function cancelScheduledDowngrade(User $authenticatedOwner): Subscription
    {
        return DB::transaction(function () use ($authenticatedOwner): Subscription {
            $owner = User::query()->lockForUpdate()->findOrFail($authenticatedOwner->id);
            $this->assertEligibleOwner($owner);
            $cafe = $this->lockedCafeForOwner($owner);
            $subscription = $this->lockedEffectiveSubscription($cafe);

            if ($subscription->scheduled_subscription_plan_price_id === null) {
                return $subscription;
            }

            $this->assertCanSchedulePlanChange($subscription);
            $this->scheduleInvoiceGuard->assertNoUnresolvedInvoiceForChange($subscription);
            $before = $this->state($subscription);
            $this->promotionSelections->invalidateSchedule($subscription, $owner, 'schedule_canceled');
            $subscription->forceFill([
                'scheduled_subscription_plan_price_id' => null,
                'scheduled_plan_change_at' => null,
                'scheduled_plan_change_key' => null,
            ])->save();
            $this->recordTransition($before, $subscription, 'subscription.downgrade_canceled', $owner->id);

            return $subscription->refresh();
        }, attempts: 3);
    }

    /** Selects the backend price version for a future invoice; it never activates or changes a subscription. */
    public function renewalPrice(Subscription $subscription): SubscriptionPlanPrice
    {
        $subscription->loadMissing(['price.plan', 'scheduledPrice.plan']);
        $currentPrice = $subscription->price;

        if (! $currentPrice instanceof SubscriptionPlanPrice) {
            $this->reject('Harga subscription saat ini tidak ditemukan.');
        }

        $targetPrice = $subscription->scheduledPrice ?? $currentPrice;
        $effectiveAt = $subscription->scheduled_plan_change_at ?? $subscription->current_period_ends_at;
        $hasScheduledPrice = $subscription->scheduledPrice !== null;

        if ($subscription->cancel_at_period_end && $subscription->scheduledPrice !== null) {
            $this->reject('Renewal tidak dapat memuat downgrade dan pembatalan sekaligus.');
        }

        if ($effectiveAt === null
            || ($hasScheduledPrice && (! $targetPrice->is_available
                || $targetPrice->effective_from->greaterThan(now())
                || ($targetPrice->effective_until !== null && $targetPrice->effective_until->lessThanOrEqualTo(now()))))) {
            $this->reject('Versi harga renewal tidak lagi berlaku; diperlukan keputusan harga sebelum invoice dibuat.');
        }

        if ($hasScheduledPrice && $targetPrice->plan->status->value !== 'active') {
            $this->reject('Paket renewal tidak aktif.');
        }

        return $targetPrice;
    }

    /**
     * Prepares period values only after an internal caller supplies a verified payment.
     * This method never persists a status, price, or period change.
     *
     * @return array{startsAt: CarbonImmutable, endsAt: CarbonImmutable, billingAnchorDay: int}
     */
    public function prepareVerifiedPaymentPeriod(
        Subscription $subscription,
        VerifiedSubscriptionPayment $payment,
        ?int $expectedInvoiceTotal = null,
        ?SubscriptionPlanPrice $invoicePrice = null,
    ): array {
        if ($payment->subscriptionId() !== (int) $subscription->id || $payment->currency() !== 'IDR') {
            $this->reject('Pembayaran terverifikasi tidak cocok dengan subscription.');
        }

        if ($subscription->status === SubscriptionStatus::PENDING_PAYMENT) {
            $price = $invoicePrice ?? $subscription->price()->with('plan')->first();
            if ($invoicePrice !== null && (int) $invoicePrice->id !== (int) $subscription->subscription_plan_price_id) {
                $this->reject('Harga invoice tidak cocok dengan pembelian subscription yang menunggu pembayaran.');
            }
            $startsAt = $payment->paidAt()->utc();
            $anchorDay = $startsAt->day;
        } elseif (in_array($subscription->status, [SubscriptionStatus::ACTIVE, SubscriptionStatus::PAST_DUE], true)) {
            $expectedPrice = $subscription->scheduledPrice ?? $subscription->price;
            if ($invoicePrice !== null && (int) $invoicePrice->id !== (int) $expectedPrice?->id) {
                $this->reject('Harga invoice tidak cocok dengan target renewal yang berlaku.');
            }
            $price = $invoicePrice ?? $this->renewalPrice($subscription);
            $startsAt = $subscription->current_period_ends_at === null
                ? null
                : CarbonImmutable::instance($subscription->current_period_ends_at)->utc();
            $anchorDay = $subscription->billing_anchor_day;

            $graceEndsAt = $subscription->grace_period_ends_at
                ?? $subscription->current_period_ends_at?->addDays((int) config('subscriptions.grace_period_days', 7));
            if ($startsAt === null || $graceEndsAt === null || $payment->paidAt()->greaterThan($graceEndsAt)) {
                $this->reject('Pembayaran setelah grace period harus memulai subscription baru.');
            }

            if ($anchorDay === null) {
                $this->reject('Billing anchor subscription lama belum dapat dipastikan; renewal memerlukan rekonsiliasi terlebih dahulu.');
            }
        } else {
            $this->reject('Status subscription belum dapat menerima pembayaran periode.');
        }

        if (! $price instanceof SubscriptionPlanPrice
            || $payment->amountInRupiah() !== ($expectedInvoiceTotal ?? (int) $price->amount)
            || ! is_int($anchorDay)
            || $anchorDay < 1
            || $anchorDay > 31) {
            $this->reject('Nominal pembayaran atau billing anchor tidak valid.');
        }

        return [
            'startsAt' => $startsAt,
            'endsAt' => $this->periodEnd($startsAt, $price->billing_interval, $anchorDay),
            'billingAnchorDay' => $anchorDay,
        ];
    }

    /** @return array<string, mixed>|null */
    public function ownerSummary(User $owner): ?array
    {
        $cafe = Cafe::query()->where('owner_id', $owner->id)->first();

        if (! $cafe instanceof Cafe) {
            return null;
        }

        $subscription = Subscription::query()
            ->with('price.plan')
            ->where('cafe_id', $cafe->id)
            ->whereIn('status', self::EFFECTIVE_STATUSES)
            ->first();

        if (! $subscription instanceof Subscription) {
            $subscription = Subscription::query()
                ->with('price.plan')
                ->where('cafe_id', $cafe->id)
                ->latest('id')
                ->first();
        }

        $trialEligible = $this->isTrialEligible($owner, $cafe);

        if (! $subscription instanceof Subscription) {
            return [
                'cafeId' => $cafe->id,
                'displayTimezone' => (string) config('subscriptions.display_timezone', 'Asia/Jakarta'),
                'subscription' => null,
                'trialEligible' => $trialEligible,
            ];
        }

        $subscription->loadMissing('scheduledPrice.plan');
        $status = $this->effectiveStatus($subscription, CarbonImmutable::instance(now()));
        $trialEndsAt = $subscription->trial_ends_at;
        $isTrialRecord = $trialEndsAt !== null && $subscription->current_period_starts_at === null;
        $graceEndsAt = $subscription->grace_period_ends_at;

        if ($graceEndsAt === null
            && $subscription->current_period_ends_at !== null
            && ! $subscription->cancel_at_period_end
            && $subscription->current_period_ends_at->lessThanOrEqualTo(now())) {
            $graceEndsAt = $subscription->current_period_ends_at?->addDays((int) config('subscriptions.grace_period_days', 7));
        }

        return [
            'cafeId' => $cafe->id,
            'displayTimezone' => (string) config('subscriptions.display_timezone', 'Asia/Jakarta'),
            'subscription' => [
                'id' => $subscription->id,
                'plan' => $subscription->price?->plan?->slug,
                'status' => $status->value,
                'trialRemainingDays' => $isTrialRecord && $status === SubscriptionStatus::TRIALING
                    ? $this->remainingDays($trialEndsAt)
                    : ($isTrialRecord && $status === SubscriptionStatus::EXPIRED ? 0 : null),
                'expiresAt' => ($isTrialRecord ? $trialEndsAt : $subscription->current_period_ends_at)?->toISOString(),
                'graceEndsAt' => $graceEndsAt?->toISOString(),
                'graceRemainingDays' => $graceEndsAt === null ? null : $this->remainingDays($graceEndsAt),
                'cancellationScheduled' => $subscription->cancel_at_period_end,
                'cancellationAt' => $subscription->cancellation_scheduled_at?->toISOString(),
                'scheduledDowngrade' => $subscription->scheduledPrice === null ? null : [
                    'plan' => $subscription->scheduledPrice->plan->slug,
                    'price' => (string) $subscription->scheduledPrice->amount,
                    'currency' => $subscription->scheduledPrice->currency,
                    'interval' => $subscription->scheduledPrice->billing_interval->value,
                    'effectiveAt' => $subscription->scheduled_plan_change_at?->toISOString(),
                    'scheduleKey' => $subscription->scheduled_plan_change_key,
                ],
                'renewalEligible' => $subscription->current_period_starts_at !== null,
            ],
            'trialEligible' => $trialEligible,
        ];
    }

    public function processDueTransitions(?int $batchSize = null): int
    {
        $batchSize = min(1000, max(1, $batchSize ?? (int) config('subscriptions.lifecycle_batch_size', 100)));
        $now = CarbonImmutable::instance(now());
        $ids = Subscription::query()
            ->where(function ($query) use ($now): void {
                $query->where(fn ($query) => $query->where('status', SubscriptionStatus::TRIALING->value)
                    ->whereNotNull('trial_ends_at')->where('trial_ends_at', '<=', $now))
                    ->orWhere(fn ($query) => $query->where('status', SubscriptionStatus::ACTIVE->value)
                        ->whereNotNull('current_period_ends_at')->where('current_period_ends_at', '<=', $now))
                    ->orWhere(fn ($query) => $query->where('status', SubscriptionStatus::PAST_DUE->value)
                        ->whereNotNull('grace_period_ends_at')->where('grace_period_ends_at', '<=', $now));
            })
            ->orderBy('id')
            ->limit($batchSize)
            ->pluck('id');

        $transitions = 0;

        foreach ($ids as $id) {
            $transitions += $this->processOne((int) $id);
        }

        return $transitions;
    }

    public function processSubscription(int $subscriptionId): int
    {
        return $this->processOne($subscriptionId);
    }

    private function processOne(int $subscriptionId): int
    {
        return DB::transaction(function () use ($subscriptionId): int {
            $pointer = Subscription::query()->find($subscriptionId, ['id', 'cafe_id']);

            if (! $pointer instanceof Subscription) {
                return 0;
            }

            $cafe = Cafe::query()->lockForUpdate()->find($pointer->cafe_id);
            if (! $cafe instanceof Cafe) {
                return 0;
            }

            $subscription = Subscription::query()->whereKey($pointer->id)
                ->where('cafe_id', $cafe->id)->lockForUpdate()->first();
            if (! $subscription instanceof Subscription) {
                return 0;
            }

            $now = CarbonImmutable::instance(now());
            $count = 0;

            while (($next = $this->dueTransition($subscription, $now)) !== null) {
                $attributes = [];
                $action = 'subscription.status_changed';

                if ($next === SubscriptionStatus::PAST_DUE) {
                    $attributes['grace_period_ends_at'] = $subscription->current_period_ends_at
                        ->addDays((int) config('subscriptions.grace_period_days', 7));
                    $action = 'subscription.grace_period_started';
                } elseif (in_array($next, [SubscriptionStatus::EXPIRED, SubscriptionStatus::CANCELED], true)) {
                    $attributes['ended_at'] = $now;
                    if ($next === SubscriptionStatus::CANCELED) {
                        $attributes['canceled_at'] = $now;
                        $action = 'subscription.canceled';
                    } else {
                        $action = $subscription->status === SubscriptionStatus::TRIALING
                            ? 'subscription.trial_expired'
                            : 'subscription.expired';
                    }
                }

                $this->transition($subscription, $next, $attributes, $action);
                $count++;
            }

            if ($count > 0) {
                $this->promotions->reconcileLockedCafe($cafe);
            }

            return $count;
        }, attempts: 3);
    }

    private function dueTransition(Subscription $subscription, CarbonImmutable $now): ?SubscriptionStatus
    {
        if ($subscription->status === SubscriptionStatus::TRIALING
            && $subscription->trial_ends_at?->lessThanOrEqualTo($now)) {
            return SubscriptionStatus::EXPIRED;
        }

        if ($subscription->status === SubscriptionStatus::ACTIVE
            && $subscription->current_period_ends_at?->lessThanOrEqualTo($now)) {
            return $subscription->cancel_at_period_end
                ? SubscriptionStatus::CANCELED
                : SubscriptionStatus::PAST_DUE;
        }

        if ($subscription->status === SubscriptionStatus::PAST_DUE
            && $subscription->grace_period_ends_at?->lessThanOrEqualTo($now)) {
            return SubscriptionStatus::EXPIRED;
        }

        return null;
    }

    /** @param array<string, mixed> $additionalAttributes */
    private function transition(
        Subscription $subscription,
        SubscriptionStatus $next,
        array $additionalAttributes,
        string $action,
    ): void {
        if (! $subscription->status->canTransitionTo($next)) {
            throw new LogicException("Illegal subscription transition: {$subscription->status->value} -> {$next->value}.");
        }

        $before = $this->state($subscription);
        $subscription->forceFill([...$additionalAttributes, 'status' => $next])->save();
        $this->recordTransition($before, $subscription, $action);
    }

    public function effectiveStatus(Subscription $subscription, CarbonImmutable $now): SubscriptionStatus
    {
        if ($subscription->status === SubscriptionStatus::TRIALING
            && $subscription->trial_ends_at?->lessThanOrEqualTo($now)) {
            return SubscriptionStatus::EXPIRED;
        }

        if ($subscription->status === SubscriptionStatus::ACTIVE
            && $subscription->current_period_ends_at?->lessThanOrEqualTo($now)) {
            if ($subscription->cancel_at_period_end) {
                return SubscriptionStatus::CANCELED;
            }

            $graceEndsAt = $subscription->current_period_ends_at
                ->addDays((int) config('subscriptions.grace_period_days', 7));

            return $graceEndsAt->lessThanOrEqualTo($now)
                ? SubscriptionStatus::EXPIRED
                : SubscriptionStatus::PAST_DUE;
        }

        if ($subscription->status === SubscriptionStatus::PAST_DUE
            && $subscription->grace_period_ends_at?->lessThanOrEqualTo($now)) {
            return SubscriptionStatus::EXPIRED;
        }

        return $subscription->status;
    }

    /**
     * Return the SQL projection equivalent of effectiveStatus for bounded monitoring aggregates.
     * The alias is restricted to an identifier so callers cannot inject SQL through this method.
     */
    public function effectiveStatusSqlExpression(string $tableAlias, CarbonImmutable $now): string
    {
        if (preg_match('/\\A[a-zA-Z_][a-zA-Z0-9_]*\\z/', $tableAlias) !== 1) {
            throw new LogicException('Subscription monitoring requires a valid table alias.');
        }

        $table = '`'.$tableAlias.'`';
        $timestamp = "'".$now->utc()->format('Y-m-d H:i:s')."'";
        $gracePeriodDays = max(0, (int) config('subscriptions.grace_period_days', 7));
        $graceExpiration = DB::getDriverName() === 'sqlite'
            ? "datetime({$table}.current_period_ends_at, '+{$gracePeriodDays} days') <= {$timestamp}"
            : "DATE_ADD({$table}.current_period_ends_at, INTERVAL {$gracePeriodDays} DAY) <= {$timestamp}";

        return "CASE
            WHEN {$table}.status = 'trialing' AND {$table}.trial_ends_at <= {$timestamp} THEN 'expired'
            WHEN {$table}.status = 'active' AND {$table}.current_period_ends_at <= {$timestamp}
                AND {$table}.cancel_at_period_end = 1 THEN 'canceled'
            WHEN {$table}.status = 'active' AND {$table}.current_period_ends_at <= {$timestamp}
                AND {$table}.cancel_at_period_end = 0 AND {$graceExpiration} THEN 'expired'
            WHEN {$table}.status = 'active' AND {$table}.current_period_ends_at <= {$timestamp}
                AND {$table}.cancel_at_period_end = 0 THEN 'past_due'
            WHEN {$table}.status = 'past_due' AND {$table}.grace_period_ends_at <= {$timestamp} THEN 'expired'
            ELSE {$table}.status
        END";
    }

    private function lockedCafeForOwner(User $owner): Cafe
    {
        $cafe = Cafe::query()->where('owner_id', $owner->id)->lockForUpdate()->first();

        if (! $cafe instanceof Cafe) {
            $this->reject('Gerai owner tidak ditemukan.');
        }

        return $cafe;
    }

    private function lockedEffectiveSubscription(Cafe $cafe): Subscription
    {
        $subscription = Subscription::query()
            ->where('cafe_id', $cafe->id)
            ->whereIn('status', self::EFFECTIVE_STATUSES)
            ->lockForUpdate()
            ->first();

        if (! $subscription instanceof Subscription) {
            $this->reject('Gerai tidak memiliki subscription yang dapat dikelola.');
        }

        return $subscription;
    }

    private function assertCanSchedulePlanChange(Subscription $subscription): void
    {
        if ($subscription->status !== SubscriptionStatus::ACTIVE
            || $subscription->current_period_ends_at === null
            || $subscription->current_period_ends_at->lessThanOrEqualTo(now())
            || $subscription->cancel_at_period_end
            || ($subscription->scheduled_plan_change_at !== null
                && $subscription->scheduled_plan_change_at->lessThanOrEqualTo(now()))) {
            $this->reject('Perubahan paket hanya dapat dijadwalkan untuk subscription aktif sebelum renewal.');
        }
    }

    private function assertEligibleOwner(User $owner): void
    {
        if ($owner->role !== UserRole::OWNER_CAFFE->value
            || $owner->deactivated_at !== null
            || ! $owner->hasVerifiedEmail()) {
            abort(403);
        }
    }

    private function isTrialEligible(User $owner, Cafe $cafe): bool
    {
        return $this->entitlements->trialEligibility($cafe, $owner)['eligible'];
    }

    private function remainingDays(?Carbon $endsAt): ?int
    {
        if ($endsAt === null || $endsAt->lessThanOrEqualTo(now())) {
            return $endsAt === null ? null : 0;
        }

        $seconds = (int) now()->diffInSeconds($endsAt);

        return intdiv($seconds + 86_399, 86_400);
    }

    /** @return array<string, mixed> */
    private function state(Subscription $subscription): array
    {
        return [
            'status' => $subscription->status->value,
            'cancel_at_period_end' => $subscription->cancel_at_period_end,
            'cancellation_scheduled_at' => $subscription->cancellation_scheduled_at?->toISOString(),
            'grace_period_ends_at' => $subscription->grace_period_ends_at?->toISOString(),
            'scheduled_subscription_plan_price_id' => $subscription->scheduled_subscription_plan_price_id,
            'scheduled_plan_change_at' => $subscription->scheduled_plan_change_at?->toISOString(),
            'scheduled_plan_change_key' => $subscription->scheduled_plan_change_key,
        ];
    }

    /** @param array<string, mixed>|null $before */
    private function recordTransition(?array $before, Subscription $subscription, string $action, ?int $actorId = null): void
    {
        PlatformAuditLog::query()->create([
            'actor_id' => $actorId,
            'action' => $action,
            'target_type' => Subscription::class,
            'target_id' => (string) $subscription->id,
            'metadata' => [
                'before' => $before,
                'after' => $this->state($subscription),
                'trial_ends_at' => $subscription->trial_ends_at?->toISOString(),
                'current_period_ends_at' => $subscription->current_period_ends_at?->toISOString(),
            ],
            'created_at' => now(),
        ]);
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['subscription' => $message]);
    }
}
