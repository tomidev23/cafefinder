<?php

namespace App\Services;

use App\Enums\CafePromotionStatus;
use App\Enums\SubscriptionFeatureCode;
use App\Enums\SubscriptionStatus;
use App\Enums\UserRole;
use App\Models\Cafe;
use App\Models\CafePromotion;
use App\Models\PlatformAuditLog;
use App\Models\Subscription;
use App\Models\SubscriptionDowngradePromotionSelection;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanFeature;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SubscriptionDowngradePromotionSelectionService
{
    public function __construct(private readonly SubscriptionEntitlementService $entitlements) {}

    /** @return array<string, mixed> */
    public function ownerSelection(User $authenticatedOwner): array
    {
        $owner = $this->eligibleOwner($authenticatedOwner);
        $cafe = Cafe::query()->where('owner_id', $owner->id)->first();
        abort_unless($cafe instanceof Cafe, 404, 'Gerai tidak ditemukan.');

        $subscription = Subscription::query()->with([
            'price.plan.features',
            'scheduledPrice.plan.features',
        ])->where('cafe_id', $cafe->id)
            ->whereNotNull('scheduled_plan_change_key')
            ->whereNotNull('scheduled_subscription_plan_price_id')
            ->whereNotNull('scheduled_plan_change_at')
            ->latest('id')
            ->first();

        if (! $subscription instanceof Subscription) {
            return $this->emptyOwnerSelection($cafe);
        }

        $isDowngrade = $subscription->scheduledPrice?->plan?->sort_order < $subscription->price?->plan?->sort_order;
        $isEditable = $isDowngrade
            && $subscription->status === SubscriptionStatus::ACTIVE
            && ! $subscription->cancel_at_period_end
            && $subscription->scheduled_plan_change_at?->isFuture() === true;
        $targetLimit = $this->planSlotLimit($subscription->scheduledPrice?->subscription_plan_id);
        $currentLimit = $this->planSlotLimit($subscription->price?->subscription_plan_id);
        $selectedIds = $subscription->downgradePromotionSelections()
            ->where('schedule_key', $subscription->scheduled_plan_change_key)
            ->whereNull('deselected_at')
            ->orderBy('selected_at')->orderBy('cafe_promotion_id')
            ->pluck('cafe_promotion_id')->map(fn ($id): int => (int) $id)->all();
        $candidates = $this->selectablePromotions($cafe);
        $candidateIds = array_fill_keys(array_column($candidates, 'id'), true);
        $activePromotionCount = $this->activePromotionQuery((int) $cafe->id)->count();
        $selectedPromotions = DB::table('subscription_downgrade_promotion_selections as selections')
            ->join('cafe_promotions as promotions', 'promotions.id', '=', 'selections.cafe_promotion_id')
            ->where('selections.subscription_id', $subscription->id)
            ->where('selections.schedule_key', $subscription->scheduled_plan_change_key)
            ->whereNull('selections.deselected_at')
            ->orderBy('selections.selected_at')->orderBy('promotions.id')
            ->get(['promotions.id', 'promotions.title', 'promotions.status'])
            ->map(fn (object $promotion): array => [
                'id' => (int) $promotion->id,
                'title' => (string) $promotion->title,
                'status' => (string) $promotion->status,
                'eligible' => $promotion->status === CafePromotionStatus::ACTIVE->value
                    && isset($candidateIds[(int) $promotion->id]),
            ])->all();

        return [
            'cafeId' => (int) $cafe->id,
            'subscriptionId' => (int) $subscription->id,
            'scheduleKey' => $subscription->scheduled_plan_change_key,
            'editable' => $isEditable,
            'currentPlan' => $subscription->price?->plan?->slug,
            'targetPlan' => $subscription->scheduledPrice?->plan?->slug,
            'effectiveAt' => $this->jakarta($subscription->scheduled_plan_change_at),
            'currentSlotLimit' => $currentLimit,
            'targetSlotLimit' => $targetLimit,
            'activePromotionCount' => $activePromotionCount,
            'selectedPromotionIds' => $selectedIds,
            'selectedPromotions' => $selectedPromotions,
            'predictedPauseCount' => max(0, $activePromotionCount - $targetLimit),
            'candidates' => $candidates,
            'message' => $isEditable
                ? 'Pilihan ini tidak mengubah promosi periode berjalan dan akan divalidasi ulang saat downgrade efektif.'
                : (! $isDowngrade
                    ? 'Jadwal paket ini bukan downgrade promosi yang dapat dipilih.'
                    : 'Jadwal sudah efektif atau tidak dapat diubah; promosi yang dipertahankan ditentukan oleh status dan kuota aktual.'),
        ];
    }

    /** @return list<array{id: int, title: string, activatedAt: ?string, endsAt: ?string}> */
    public function selectablePromotionsForOwner(User $authenticatedOwner): array
    {
        $owner = $this->eligibleOwner($authenticatedOwner);
        $cafe = Cafe::query()->where('owner_id', $owner->id)->first();
        abort_unless($cafe instanceof Cafe, 404, 'Gerai tidak ditemukan.');

        return $this->selectablePromotions($cafe);
    }

    /** @param list<int> $promotionIds
     * @return array<string, mixed>
     */
    public function saveSelection(User $authenticatedOwner, string $scheduleKey, array $promotionIds): array
    {
        return DB::transaction(function () use ($authenticatedOwner, $scheduleKey, $promotionIds): array {
            [$owner, $cafe, $subscription] = $this->lockedOwnerSchedule($authenticatedOwner, $scheduleKey);
            $targetLimit = $this->assertSelectionCanBeManaged($subscription);
            $promotionIds = array_values(array_unique(array_map('intval', $promotionIds)));

            if (count($promotionIds) > $targetLimit) {
                $this->reject('Jumlah promosi pilihan melebihi kuota paket tujuan.');
            }

            $candidates = collect($this->selectablePromotions($cafe))->keyBy('id');
            if (array_diff($promotionIds, $candidates->keys()->map(fn ($id): int => (int) $id)->all()) !== []) {
                $this->reject('Pilih hanya promosi aktif yang memenuhi syarat untuk gerai ini.');
            }

            $previousIds = $this->activeSelectionIds($subscription, $scheduleKey);
            $sortedPrevious = $previousIds;
            $sortedRequested = $promotionIds;
            sort($sortedPrevious);
            sort($sortedRequested);
            if ($sortedPrevious === $sortedRequested) {
                return $this->ownerSelection($owner);
            }

            $now = now()->utc();
            $subscription->downgradePromotionSelections()
                ->where('schedule_key', $scheduleKey)
                ->whereNull('deselected_at')
                ->whereNotIn('cafe_promotion_id', $promotionIds === [] ? [0] : $promotionIds)
                ->lockForUpdate()
                ->get()
                ->each(fn (SubscriptionDowngradePromotionSelection $selection) => $selection->forceFill([
                    'deselected_at' => $now,
                ])->save());

            foreach ($promotionIds as $promotionId) {
                $selection = SubscriptionDowngradePromotionSelection::query()
                    ->where('subscription_id', $subscription->id)
                    ->where('schedule_key', $scheduleKey)
                    ->where('cafe_promotion_id', $promotionId)
                    ->lockForUpdate()
                    ->first();

                if ($selection instanceof SubscriptionDowngradePromotionSelection) {
                    if ($selection->deselected_at !== null) {
                        $selection->forceFill([
                            'selected_by' => $owner->id,
                            'selected_at' => $now,
                            'deselected_at' => null,
                        ])->save();
                    }

                    continue;
                }

                (new SubscriptionDowngradePromotionSelection)->forceFill([
                    'subscription_id' => $subscription->id,
                    'schedule_key' => $scheduleKey,
                    'cafe_promotion_id' => $promotionId,
                    'selected_by' => $owner->id,
                    'selected_at' => $now,
                ])->save();
            }

            $action = $previousIds === []
                ? 'subscription.downgrade.promotion_selection_created'
                : ($promotionIds === []
                    ? 'subscription.downgrade.promotion_selection_cleared'
                    : 'subscription.downgrade.promotion_selection_changed');
            $this->audit($owner, $subscription, $action, [
                'schedule_key' => $scheduleKey,
                'previous_promotion_ids' => $previousIds,
                'promotion_ids' => $promotionIds,
                'target_slot_limit' => $targetLimit,
                'reason_code' => $promotionIds === [] ? 'owner_cleared_selection' : 'owner_updated_selection',
            ]);

            return $this->ownerSelection($owner);
        }, attempts: 3);
    }

    /** @return array<string, mixed> */
    public function clearSelection(User $authenticatedOwner, string $scheduleKey): array
    {
        return $this->saveSelection($authenticatedOwner, $scheduleKey, []);
    }

    /** @return list<int> */
    public function selectionsForApplication(
        Subscription $subscription,
        string $scheduleKey,
        Cafe $cafe,
        int $targetSlotLimit,
    ): array {
        if (DB::transactionLevel() < 1
            || (int) $subscription->cafe_id !== (int) $cafe->id
            || $subscription->scheduled_plan_change_key !== $scheduleKey) {
            throw new \LogicException('Downgrade selections require the matching locked subscription transaction.');
        }

        $selections = SubscriptionDowngradePromotionSelection::query()
            ->where('subscription_id', $subscription->id)
            ->where('schedule_key', $scheduleKey)
            ->whereNull('deselected_at')
            ->orderBy('selected_at')->orderBy('cafe_promotion_id')
            ->lockForUpdate()->get();
        $validCandidates = collect($this->selectablePromotions($cafe))->keyBy('id');
        $valid = [];
        $invalid = [];
        foreach ($selections as $selection) {
            $promotionId = (int) $selection->cafe_promotion_id;
            if ($validCandidates->has($promotionId) && count($valid) < max(0, $targetSlotLimit)) {
                $valid[] = $promotionId;
            } else {
                $invalid[] = $selection;
            }
        }

        if ($invalid !== []) {
            $now = now()->utc();
            foreach ($invalid as $selection) {
                $selection->forceFill(['deselected_at' => $now])->save();
            }
            $this->audit(null, $subscription, 'subscription.downgrade.promotion_selection_invalidated', [
                'schedule_key' => $scheduleKey,
                'promotion_ids' => array_map(fn ($selection): int => (int) $selection->cafe_promotion_id, $invalid),
                'reason_code' => count($valid) >= max(0, $targetSlotLimit) ? 'target_slot_limit_reduced' : 'promotion_no_longer_eligible',
            ]);
        }

        $this->audit(null, $subscription, 'subscription.downgrade.promotion_selection_applied', [
            'schedule_key' => $scheduleKey,
            'promotion_ids' => $valid,
            'target_slot_limit' => max(0, $targetSlotLimit),
            'reason_code' => $valid === [] ? 'deterministic_fallback' : 'owner_selection_validated',
        ]);

        return $valid;
    }

    public function invalidateSchedule(Subscription $subscription, ?User $actor, string $reasonCode): void
    {
        if (DB::transactionLevel() < 1 || $subscription->scheduled_plan_change_key === null) {
            return;
        }

        $scheduleKey = $subscription->scheduled_plan_change_key;
        $rows = $subscription->downgradePromotionSelections()
            ->where('schedule_key', $scheduleKey)->whereNull('deselected_at')
            ->lockForUpdate()->get();
        if ($rows->isEmpty()) {
            return;
        }

        $now = now()->utc();
        $rows->each(fn (SubscriptionDowngradePromotionSelection $selection) => $selection->forceFill([
            'deselected_at' => $now,
        ])->save());
        $this->audit($actor, $subscription, 'subscription.downgrade.promotion_selection_invalidated', [
            'schedule_key' => $scheduleKey,
            'promotion_ids' => $rows->pluck('cafe_promotion_id')->map(fn ($id): int => (int) $id)->all(),
            'reason_code' => $reasonCode,
        ]);
    }

    public function targetPlanSlotLimit(SubscriptionPlanPrice $price): int
    {
        return $this->planSlotLimit((int) $price->subscription_plan_id);
    }

    private function assertSelectionCanBeManaged(Subscription $subscription): int
    {
        $targetPrice = $subscription->scheduledPrice()->with('plan')->first();
        $currentPrice = $subscription->price()->with('plan')->first();
        if (! $targetPrice instanceof SubscriptionPlanPrice
            || ! $currentPrice instanceof SubscriptionPlanPrice
            || $targetPrice->plan->sort_order >= $currentPrice->plan->sort_order) {
            $this->reject('Pilihan retensi promosi hanya tersedia untuk downgrade yang terjadwal.');
        }

        return $this->targetPlanSlotLimit($targetPrice);
    }

    /** @return array{User, Cafe, Subscription} */
    private function lockedOwnerSchedule(User $authenticatedOwner, string $providedScheduleKey): array
    {
        $owner = User::query()->lockForUpdate()->findOrFail($authenticatedOwner->id);
        $owner = $this->eligibleOwner($owner);
        $cafe = Cafe::query()->where('owner_id', $owner->id)->lockForUpdate()->first();
        abort_unless($cafe instanceof Cafe, 404, 'Gerai tidak ditemukan.');
        $subscription = Subscription::query()->where('cafe_id', $cafe->id)
            ->whereNotNull('scheduled_plan_change_key')
            ->lockForUpdate()->first();

        if (! $subscription instanceof Subscription
            || ! hash_equals((string) $subscription->scheduled_plan_change_key, $providedScheduleKey)) {
            abort(409, 'Jadwal downgrade telah berubah. Muat ulang pilihan promosi sebelum menyimpan.');
        }

        if ($subscription->status !== SubscriptionStatus::ACTIVE
            || $subscription->cancel_at_period_end
            || $subscription->scheduled_plan_change_at === null
            || $subscription->scheduled_plan_change_at->lessThanOrEqualTo(now())) {
            abort(409, 'Jadwal downgrade sudah efektif atau tidak lagi dapat diubah.');
        }

        return [$owner, $cafe, $subscription];
    }

    private function eligibleOwner(User $owner): User
    {
        abort_unless($owner->role === UserRole::OWNER_CAFFE->value
            && $owner->deactivated_at === null && $owner->hasVerifiedEmail(), 403);

        return $owner;
    }

    /** @return list<array{id: int, title: string, activatedAt: ?string, endsAt: ?string}> */
    private function selectablePromotions(Cafe $cafe): array
    {
        return DB::table('cafe_promotions as promotions')
            ->leftJoin('menu_items', 'menu_items.id', '=', 'promotions.destination_menu_item_id')
            ->where('promotions.cafe_id', $cafe->id)
            ->where('promotions.status', CafePromotionStatus::ACTIVE->value)
            ->where('promotions.starts_at', '<=', now()->utc())
            ->where('promotions.ends_at', '>', now()->utc())
            ->where(function ($query): void {
                $query->whereNull('promotions.destination_menu_item_id')
                    ->orWhere(function ($menu): void {
                        $menu->whereColumn('menu_items.cafe_id', 'promotions.cafe_id')
                            ->whereNull('menu_items.archived_at')->where('menu_items.in_stock', true);
                    });
            })
            ->orderBy('promotions.activated_at')->orderBy('promotions.id')
            ->limit(100)
            ->get([
                'promotions.id', 'promotions.title', 'promotions.activated_at', 'promotions.ends_at',
            ])
            ->map(fn (object $promotion): array => [
                'id' => (int) $promotion->id,
                'title' => (string) $promotion->title,
                'activatedAt' => $promotion->activated_at === null ? null : $this->jakarta(Carbon::parse($promotion->activated_at)),
                'endsAt' => $promotion->ends_at === null ? null : $this->jakarta(Carbon::parse($promotion->ends_at)),
            ])->all();
    }

    /** @return list<int> */
    private function activeSelectionIds(Subscription $subscription, string $scheduleKey): array
    {
        return $subscription->downgradePromotionSelections()
            ->where('schedule_key', $scheduleKey)->whereNull('deselected_at')
            ->orderBy('selected_at')->orderBy('cafe_promotion_id')
            ->pluck('cafe_promotion_id')->map(fn ($id): int => (int) $id)->all();
    }

    private function planSlotLimit(?int $planId): int
    {
        if ($planId === null) {
            return 0;
        }

        $feature = SubscriptionPlanFeature::query()
            ->where('subscription_plan_id', $planId)
            ->where('feature_code', SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value)
            ->where('is_implemented', true)
            ->first();

        return $feature instanceof SubscriptionPlanFeature && is_int($feature->feature_value)
            ? max(0, $feature->feature_value)
            : 0;
    }

    private function activePromotionQuery(int $cafeId): Builder
    {
        return CafePromotion::query()->where('cafe_id', $cafeId)
            ->where('status', CafePromotionStatus::ACTIVE->value)
            ->where('starts_at', '<=', now()->utc())->where('ends_at', '>', now()->utc());
    }

    /** @return array<string, mixed> */
    private function emptyOwnerSelection(Cafe $cafe): array
    {
        $entitlement = $this->entitlements->forCafe($cafe);
        $subscription = Subscription::query()->with('price.plan')
            ->where('cafe_id', $cafe->id)
            ->whereIn('status', [
                SubscriptionStatus::TRIALING->value,
                SubscriptionStatus::ACTIVE->value,
                SubscriptionStatus::PAST_DUE->value,
            ])->latest('id')->first();
        $currentPlan = $subscription?->price?->plan;

        return [
            'cafeId' => (int) $cafe->id,
            'subscriptionId' => $subscription?->id === null ? null : (int) $subscription->id,
            'scheduleKey' => null,
            'editable' => false,
            'currentPlan' => $currentPlan?->slug ?? ($entitlement['plan'] ?? null),
            'targetPlan' => null,
            'effectiveAt' => null,
            'currentSlotLimit' => $currentPlan instanceof SubscriptionPlan
                ? $this->planSlotLimit((int) $currentPlan->id)
                : (int) ($entitlement['limits'][SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value] ?? 0),
            'targetSlotLimit' => 0,
            'activePromotionCount' => $this->activePromotionQuery((int) $cafe->id)->count(),
            'selectedPromotionIds' => [],
            'selectedPromotions' => [],
            'predictedPauseCount' => 0,
            'candidates' => [],
            'message' => 'Belum ada downgrade yang dapat dipilih.',
        ];
    }

    private function jakarta(?CarbonInterface $value): ?string
    {
        return $value?->timezone('Asia/Jakarta')->toIso8601String();
    }

    /** @param array<string, mixed> $metadata */
    private function audit(?User $actor, Subscription $subscription, string $action, array $metadata): void
    {
        PlatformAuditLog::query()->create([
            'actor_id' => $actor?->id,
            'action' => $action,
            'target_type' => Subscription::class,
            'target_id' => (string) $subscription->id,
            'metadata' => $metadata,
            'created_at' => now()->utc(),
        ]);
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['promotion_ids' => $message]);
    }
}
