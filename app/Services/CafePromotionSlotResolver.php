<?php

namespace App\Services;

use App\Enums\SubscriptionFeatureCode;
use App\Models\Cafe;
use App\Models\User;

class CafePromotionSlotResolver
{
    public function __construct(private readonly SubscriptionEntitlementService $entitlements) {}

    /** @return array{limit: int, eligible: bool, reason: ?string, plan: ?string, status: ?string} */
    public function forCafe(Cafe $cafe): array
    {
        $owner = $cafe->owner;
        $eligibility = match (true) {
            $cafe->archived_at !== null => ['eligible' => false, 'reason' => 'cafe_archived'],
            $cafe->suspended_at !== null => ['eligible' => false, 'reason' => 'cafe_suspended'],
            $cafe->verification_status !== 'approved' => ['eligible' => false, 'reason' => 'cafe_not_approved'],
            ! $cafe->is_open => ['eligible' => false, 'reason' => 'cafe_closed'],
            ! $owner instanceof User || $owner->deactivated_at !== null => ['eligible' => false, 'reason' => 'owner_inactive'],
            ! $owner->hasVerifiedEmail() => ['eligible' => false, 'reason' => 'owner_unverified'],
            default => ['eligible' => true, 'reason' => null],
        };

        $resolution = $this->entitlements->forCafe($cafe);
        $limit = (int) ($resolution['limits'][SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value] ?? 0);
        $hasFeature = (bool) ($resolution['features'][SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value] ?? false);
        $reason = $eligibility['reason'] ?? match (true) {
            ! config('subscriptions.entitlements_enabled') => 'entitlements_temporarily_unavailable',
            ! config('subscriptions.features.promotional_slots') => 'promotional_rollout_disabled',
            $resolution['plan'] === null => $resolution['denialReason'] ?? 'subscription_required',
            ! $hasFeature || $limit < 1 => 'feature_not_included',
            default => null,
        };

        return [
            'limit' => $reason === null ? $limit : 0,
            'eligible' => $reason === null,
            'reason' => $reason,
            'plan' => $resolution['plan'],
            'status' => $resolution['status'],
        ];
    }
}
