<?php

namespace App\Services;

use App\Enums\SubscriptionFeatureCode;
use App\Enums\SubscriptionStatus;
use App\Enums\UserRole;
use App\Models\Cafe;
use App\Models\Subscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class SubscriptionEntitlementService
{
    /** @var array<string, string> */
    private const FEATURE_FLAGS = [
        'homepage_spotlight' => 'subscriptions.features.homepage_spotlight',
        'monthly_insights' => 'subscriptions.features.owner_insights',
        'weekly_reports' => 'subscriptions.features.owner_insights',
        'weekly_insights' => 'subscriptions.features.owner_insights',
        'search_priority' => 'subscriptions.features.search_priority',
        'active_spotlight_slots' => 'subscriptions.features.promotional_slots',
    ];

    /**
     * @param  list<int>  $cafeIds
     * @return Collection<int, array<string, mixed>>
     */
    public function forCafes(array $cafeIds): Collection
    {
        $cafeIds = array_values(array_unique(array_map('intval', $cafeIds)));
        $now = CarbonImmutable::instance(now())->utc();

        $subscriptions = Subscription::query()
            ->with(['price.plan.features'])
            ->whereIn('cafe_id', $cafeIds)
            ->whereIn('status', [
                SubscriptionStatus::TRIALING->value,
                SubscriptionStatus::ACTIVE->value,
                SubscriptionStatus::PAST_DUE->value,
            ])
            ->orderByDesc('id')
            ->get()
            ->keyBy('cafe_id');

        return collect($cafeIds)->mapWithKeys(function (int $cafeId) use ($subscriptions, $now): array {
            return [$cafeId => $this->resolveSubscription($subscriptions->get($cafeId), $now)];
        });
    }

    /** @return array<string, mixed> */
    public function forCafe(Cafe $cafe): array
    {
        $resolution = $this->forCafes([(int) $cafe->id])->get((int) $cafe->id, $this->emptyResolution());
        $owner = $cafe->owner;

        return [
            ...$resolution,
            'trialEligibility' => $owner instanceof User
                ? $this->trialEligibility($cafe, $owner)
                : ['eligible' => false, 'reason' => 'owner_unavailable'],
        ];
    }

    public function allows(Cafe $cafe, SubscriptionFeatureCode $feature): bool
    {
        return $this->featureEligibility($cafe, $feature)['eligible'];
    }

    /** @return array{eligible: bool, reason: ?string, plan: ?string, effectiveUntil: ?string} */
    public function featureEligibility(Cafe $cafe, SubscriptionFeatureCode $feature): array
    {
        $resolution = $this->forCafe($cafe);
        $isFeatureRolloutEnabled = self::FEATURE_FLAGS[$feature->value] ?? null;
        $eligible = (bool) ($resolution['features'][$feature->value] ?? false);
        $reason = match (true) {
            ! config('subscriptions.entitlements_enabled') => 'entitlements_temporarily_unavailable',
            $isFeatureRolloutEnabled !== null && ! config($isFeatureRolloutEnabled) => 'feature_temporarily_unavailable',
            $resolution['plan'] === null => $resolution['denialReason'] ?? 'subscription_required',
            $eligible => null,
            ! in_array($resolution['status'], [
                SubscriptionStatus::TRIALING->value,
                SubscriptionStatus::ACTIVE->value,
                SubscriptionStatus::PAST_DUE->value,
            ], true) => 'subscription_not_effective',
            default => 'feature_not_included',
        };

        return [
            'eligible' => $eligible,
            'reason' => $reason,
            'plan' => $resolution['plan'],
            'effectiveUntil' => $resolution['effectiveUntil'],
        ];
    }

    /** @return array{eligible: bool, reason: ?string} */
    public function trialEligibility(Cafe $cafe, User $owner): array
    {
        if (! config('subscriptions.trial_rollout_enabled')
            || ! config('subscriptions.growth_trial_benefits_enabled')) {
            return ['eligible' => false, 'reason' => 'trial_rollout_disabled'];
        }

        if ($owner->role !== UserRole::OWNER_CAFFE->value
            || $owner->deactivated_at !== null
            || ! $owner->hasVerifiedEmail()
            || (int) $cafe->owner_id !== (int) $owner->id) {
            return ['eligible' => false, 'reason' => 'owner_not_eligible'];
        }

        if ($cafe->verification_status !== 'approved'
            || $cafe->archived_at !== null
            || $cafe->suspended_at !== null) {
            return ['eligible' => false, 'reason' => 'cafe_not_eligible'];
        }

        if (Subscription::query()->where('cafe_id', $cafe->id)->whereNotNull('trial_starts_at')->exists()) {
            return ['eligible' => false, 'reason' => 'trial_already_used'];
        }

        if (Subscription::query()->where('cafe_id', $cafe->id)->whereIn('status', [
            SubscriptionStatus::PENDING_PAYMENT->value,
            SubscriptionStatus::TRIALING->value,
            SubscriptionStatus::ACTIVE->value,
            SubscriptionStatus::PAST_DUE->value,
        ])->exists()) {
            return ['eligible' => false, 'reason' => 'subscription_exists'];
        }

        return ['eligible' => true, 'reason' => null];
    }

    /** @return array<string, mixed> */
    private function resolveSubscription(?Subscription $subscription, CarbonImmutable $now): array
    {
        if (! $subscription instanceof Subscription) {
            return $this->emptyResolution('subscription_required');
        }

        if (! config('subscriptions.entitlements_enabled')) {
            return $this->emptyResolution('entitlements_temporarily_unavailable');
        }

        $plan = $subscription->price?->plan;
        $status = $subscription->status;
        $periodEndsAt = $subscription->current_period_ends_at;
        $effectiveUntil = $periodEndsAt;
        $effectiveFrom = $subscription->current_period_starts_at;
        $isTrial = $status === SubscriptionStatus::TRIALING;
        $gracePeriodEligible = false;

        if ($isTrial) {
            if ($subscription->trial_starts_at === null
                || $subscription->trial_ends_at === null
                || $subscription->trial_starts_at->greaterThan($now)
                || $subscription->trial_ends_at->lessThanOrEqualTo($now)
                || $plan?->slug !== 'growth'
                || ! config('subscriptions.trial_rollout_enabled')
                || ! config('subscriptions.growth_trial_benefits_enabled')) {
                return $this->emptyResolution('trial_not_effective');
            }

            $effectiveUntil = $subscription->trial_ends_at;
            $effectiveFrom = $subscription->trial_starts_at;
        } elseif ($status === SubscriptionStatus::ACTIVE) {
            if ($periodEndsAt === null || $subscription->current_period_starts_at === null
                || $subscription->current_period_starts_at->greaterThan($now)) {
                return $this->emptyResolution();
            }

            if ($periodEndsAt->lessThanOrEqualTo($now)) {
                if ($subscription->cancel_at_period_end) {
                    return $this->emptyResolution();
                }

                $effectiveUntil = $subscription->grace_period_ends_at
                    ?? $periodEndsAt->addDays((int) config('subscriptions.grace_period_days', 7));

                if ($effectiveUntil->lessThanOrEqualTo($now)) {
                    return $this->emptyResolution();
                }

                $status = SubscriptionStatus::PAST_DUE;
                $gracePeriodEligible = true;
            }
        } elseif ($status === SubscriptionStatus::PAST_DUE) {
            $effectiveUntil = $subscription->grace_period_ends_at;

            if ($effectiveUntil === null || $effectiveUntil->lessThanOrEqualTo($now)) {
                return $this->emptyResolution();
            }

            $gracePeriodEligible = true;
        } else {
            return $this->emptyResolution();
        }

        if ($plan === null) {
            return $this->emptyResolution();
        }

        $features = [];
        $limits = [];
        foreach ($plan->features as $planFeature) {
            $code = SubscriptionFeatureCode::tryFrom((string) $planFeature->feature_code);
            if ($code === null || ! $planFeature->is_implemented) {
                continue;
            }

            $enabled = is_bool($planFeature->feature_value)
                ? $planFeature->feature_value
                : (is_int($planFeature->feature_value) && $planFeature->feature_value > 0);

            if ($isTrial && in_array($code, [
                SubscriptionFeatureCode::SEARCH_PRIORITY,
                SubscriptionFeatureCode::WEEKLY_REPORTS,
                SubscriptionFeatureCode::WEEKLY_INSIGHTS,
            ], true)) {
                $enabled = false;
            }

            $flag = self::FEATURE_FLAGS[$code->value] ?? null;
            if ($flag !== null && (! config($flag) || ! config('subscriptions.entitlements_enabled'))) {
                $enabled = false;
            }

            $features[$code->value] = $enabled;
            if ($enabled && is_int($planFeature->feature_value)) {
                $limits[$code->value] = $planFeature->feature_value;
            }
        }

        return [
            'subscriptionId' => (int) $subscription->id,
            'plan' => $plan->slug,
            'status' => $status->value,
            'features' => $features,
            'limits' => $limits,
            'effectivePeriod' => [
                'startsAt' => $effectiveFrom?->toISOString(),
                'endsAt' => $effectiveUntil?->toISOString(),
            ],
            'effectiveUntil' => $effectiveUntil?->toISOString(),
            'gracePeriodEligible' => $gracePeriodEligible,
            'denialReason' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function emptyResolution(string $reason = 'subscription_not_effective'): array
    {
        return [
            'subscriptionId' => null,
            'plan' => null,
            'status' => null,
            'features' => [],
            'limits' => [],
            'effectivePeriod' => ['startsAt' => null, 'endsAt' => null],
            'effectiveUntil' => null,
            'gracePeriodEligible' => false,
            'denialReason' => $reason,
        ];
    }
}
