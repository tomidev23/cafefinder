<?php

namespace App\Services;

use App\Enums\CafePromotionStatus;
use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Enums\SubscriptionFeatureCode;
use App\Models\Cafe;
use App\Models\CafePromotion;
use App\Models\PlatformAuditLog;
use App\Models\User;
use App\Services\Media\MediaVariantProjection;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

class CafePromotionService
{
    private const REASON_CODES = [
        'manual_pause', 'cafe_ineligible', 'owner_inactive', 'subscription_expired',
        'subscription_downgrade', 'slot_limit', 'promotional_rollout_disabled',
        'entitlements_temporarily_unavailable', 'subscription_required', 'subscription_not_effective',
        'trial_not_effective', 'feature_not_included', 'cafe_archived', 'cafe_suspended',
        'cafe_not_approved', 'cafe_closed', 'owner_unverified', 'destination_unavailable',
    ];

    public function __construct(
        private readonly CafePromotionSlotResolver $slots,
        private readonly MediaVariantProjection $mediaVariants,
    ) {}

    public function ownerCafe(User $owner): Cafe
    {
        $cafe = Cafe::query()->where('owner_id', $owner->id)->first();
        abort_unless($cafe instanceof Cafe, 404, 'Gerai tidak ditemukan.');
        Gate::forUser($owner)->authorize('viewAny', CafePromotion::class);

        return $cafe;
    }

    /** @return array<string, mixed> */
    public function ownerIndex(Cafe $cafe, int $page = 1): array
    {
        $promotions = CafePromotion::query()->where('cafe_id', $cafe->id)
            ->with([
                'creator:id,name',
                'mediaAsset:id,cafe_id,purpose,status,width,height',
                'mediaAsset.variants' => fn ($query) => $query
                    ->where('status', MediaStatus::READY->value)
                    ->select(['id', 'media_asset_id', 'variant_type', 'width', 'height', 'status']),
            ])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(15, ['*'], 'page', max(1, $page));
        $promotionIds = $promotions->getCollection()->modelKeys();
        $menuNames = DB::table('menu_items')->whereIn(
            'id', $promotions->getCollection()->pluck('destination_menu_item_id')->filter()->unique()->all(),
        )->pluck('name', 'id');
        $auditHistory = DB::table('platform_audit_logs')
            ->where('target_type', 'cafe_promotion')->whereIn('target_id', array_map('strval', $promotionIds))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(150)->get([
                'target_id', 'action', 'metadata', 'created_at',
            ])->groupBy('target_id');
        $slot = $this->slots->forCafe($cafe);
        $used = $this->activeQuery((int) $cafe->id, now()->utc())->count();

        return [
            'data' => $promotions->getCollection()->map(fn (CafePromotion $promotion): array => $this->ownerDto(
                $promotion,
                $menuNames->get($promotion->destination_menu_item_id),
                ($auditHistory->get((string) $promotion->id) ?? collect())->take(10)->map(function (object $entry): array {
                    $metadata = is_array($entry->metadata) ? $entry->metadata : json_decode((string) $entry->metadata, true);

                    return [
                        'action' => $entry->action,
                        'statusBefore' => is_array($metadata) ? ($metadata['status_before'] ?? null) : null,
                        'statusAfter' => is_array($metadata) ? ($metadata['status_after'] ?? null) : null,
                        'reason' => is_array($metadata) ? ($metadata['reason_code'] ?? null) : null,
                        'actorType' => is_array($metadata) ? ($metadata['actor_type'] ?? 'system') : 'system',
                        'at' => CarbonImmutable::parse($entry->created_at)->timezone('Asia/Jakarta')->toIso8601String(),
                    ];
                })->values()->all(),
            ))->values(),
            'pagination' => $this->pagination($promotions),
            'slots' => [
                'used' => $used,
                'limit' => $slot['limit'],
                'available' => max(0, $slot['limit'] - $used),
                'eligible' => $slot['eligible'],
                'reason' => $slot['reason'],
                'plan' => $slot['plan'],
                'subscriptionStatus' => $slot['status'],
            ],
        ];
    }

    /** @param array<string, mixed> $data */
    public function createDraft(Cafe $cafe, User $actor, array $data): CafePromotion
    {
        Gate::forUser($actor)->authorize('create', CafePromotion::class);

        return DB::transaction(function () use ($cafe, $actor, $data): CafePromotion {
            $lockedCafe = Cafe::query()->lockForUpdate()->findOrFail($cafe->id);
            $this->assertDestination($lockedCafe, $data['destination_menu_item_id'] ?? null);
            $promotion = (new CafePromotion)->forceFill([
                'cafe_id' => $lockedCafe->id,
                'created_by' => $actor->id,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'destination_menu_item_id' => $data['destination_menu_item_id'] ?? null,
                'status' => CafePromotionStatus::DRAFT,
                'starts_at' => $this->parseDate($data['starts_at'] ?? null),
                'ends_at' => $this->parseDate($data['ends_at'] ?? null),
            ]);
            $promotion->save();
            $this->audit($actor, $promotion, 'promotion.created', null, 'draft', 'created');

            return $promotion->refresh();
        }, attempts: 3);
    }

    /** @param array<string, mixed> $data */
    public function updateDraft(CafePromotion $promotion, User $actor, array $data): CafePromotion
    {
        return $this->mutate($promotion, $actor, function (CafePromotion $locked) use ($data): array {
            $this->assertState($locked, [CafePromotionStatus::DRAFT]);
            $this->assertDestination($locked->cafe, $data['destination_menu_item_id'] ?? $locked->destination_menu_item_id);
            $attributes = array_intersect_key($data, array_flip(['title', 'description', 'destination_menu_item_id']));
            if (array_key_exists('starts_at', $data)) {
                $attributes['starts_at'] = $this->parseDate($data['starts_at']);
            }
            if (array_key_exists('ends_at', $data)) {
                $attributes['ends_at'] = $this->parseDate($data['ends_at']);
            }
            $this->validateSchedule($attributes['starts_at'] ?? $locked->starts_at, $attributes['ends_at'] ?? $locked->ends_at, false);

            $before = $locked->status->value;
            $locked->forceFill($attributes)->save();

            return ['promotion.updated', $before, $locked->status->value, 'content_updated'];
        });
    }

    public function schedule(CafePromotion $promotion, User $actor): CafePromotion
    {
        return $this->mutate($promotion, $actor, function (CafePromotion $locked): array {
            $this->assertState($locked, [CafePromotionStatus::DRAFT, CafePromotionStatus::PAUSED]);
            $this->validateSchedule($locked->starts_at, $locked->ends_at, true);
            if ($locked->starts_at->lessThanOrEqualTo(now()->utc())) {
                $this->reject('Jadwal promosi harus dimulai di masa mendatang.');
            }
            $this->assertFeatureRolloutAvailable($locked->cafe);
            $before = $locked->status->value;
            $locked->forceFill(['status' => CafePromotionStatus::SCHEDULED, 'paused_at' => null, 'pause_reason_code' => null])->save();

            return ['promotion.scheduled', $before, $locked->status->value, 'owner_scheduled'];
        });
    }

    public function activate(CafePromotion $promotion, User $actor): CafePromotion
    {
        return $this->mutate($promotion, $actor, function (CafePromotion $locked): array {
            $this->assertState($locked, [CafePromotionStatus::DRAFT, CafePromotionStatus::PAUSED]);
            $now = now()->utc();
            $startsAt = $locked->starts_at ?? $now;
            $this->validateSchedule($startsAt, $locked->ends_at, true);
            if ($startsAt->isFuture()) {
                $this->assertFeatureRolloutAvailable($locked->cafe);
                $before = $locked->status->value;
                $locked->forceFill(['starts_at' => $startsAt, 'status' => CafePromotionStatus::SCHEDULED])->save();

                return ['promotion.scheduled', $before, 'scheduled', 'owner_scheduled'];
            }
            $this->assertSlotAvailable($locked->cafe, $locked->id);
            $before = $locked->status->value;
            $locked->forceFill([
                'starts_at' => $startsAt,
                'status' => CafePromotionStatus::ACTIVE,
                'activated_at' => $locked->activated_at ?? $now,
                'paused_at' => null,
                'pause_reason_code' => null,
            ])->save();

            return ['promotion.activated', $before, $locked->status->value, 'owner_activated'];
        });
    }

    public function pause(CafePromotion $promotion, User $actor): CafePromotion
    {
        return $this->mutate($promotion, $actor, function (CafePromotion $locked): array {
            $this->assertState($locked, [CafePromotionStatus::SCHEDULED, CafePromotionStatus::ACTIVE]);
            $before = $locked->status->value;
            $locked->forceFill([
                'status' => CafePromotionStatus::PAUSED,
                'paused_at' => now()->utc(),
                'pause_reason_code' => 'manual_pause',
            ])->save();

            return ['promotion.paused', $before, $locked->status->value, 'manual_pause'];
        });
    }

    public function resume(CafePromotion $promotion, User $actor): CafePromotion
    {
        return $this->mutate($promotion, $actor, function (CafePromotion $locked): array {
            $this->assertState($locked, [CafePromotionStatus::PAUSED]);
            $this->validateSchedule($locked->starts_at, $locked->ends_at, true);
            $this->assertFeatureRolloutAvailable($locked->cafe);
            if ($locked->ends_at->lessThanOrEqualTo(now()->utc())) {
                $this->reject('Promosi yang sudah berakhir tidak dapat dilanjutkan.');
            }
            $before = $locked->status->value;
            if ($locked->starts_at->isFuture()) {
                $locked->forceFill(['status' => CafePromotionStatus::SCHEDULED, 'paused_at' => null, 'pause_reason_code' => null])->save();

                return ['promotion.scheduled', $before, 'scheduled', 'owner_resumed'];
            }
            $this->assertSlotAvailable($locked->cafe, $locked->id);
            $locked->forceFill([
                'status' => CafePromotionStatus::ACTIVE,
                'activated_at' => now()->utc(),
                'paused_at' => null,
                'pause_reason_code' => null,
            ])->save();

            return ['promotion.resumed', $before, 'active', 'owner_resumed'];
        });
    }

    public function cancel(CafePromotion $promotion, User $actor): CafePromotion
    {
        return $this->mutate($promotion, $actor, function (CafePromotion $locked): array {
            if ($locked->status->isTerminal()) {
                $this->reject('Promosi yang sudah berakhir atau dibatalkan tidak dapat diubah.');
            }
            $before = $locked->status->value;
            $locked->forceFill(['status' => CafePromotionStatus::CANCELED])->save();

            return ['promotion.canceled', $before, 'canceled', 'owner_canceled'];
        });
    }

    /** Pause active records after an administrative cafe/owner transition; caller already holds the cafe lock. */
    public function pauseCafe(Cafe $cafe, string $reason, ?User $actor = null): void
    {
        if (! in_array($reason, ['cafe_ineligible', 'owner_inactive'], true)) {
            throw new \InvalidArgumentException('Unsupported administrative pause reason.');
        }

        $promotions = CafePromotion::query()->where('cafe_id', $cafe->id)
            ->whereIn('status', [CafePromotionStatus::ACTIVE->value, CafePromotionStatus::SCHEDULED->value])
            ->orderBy('id')->lockForUpdate()->get();

        foreach ($promotions as $promotion) {
            $before = $promotion->status->value;
            $promotion->forceFill([
                'status' => CafePromotionStatus::PAUSED,
                'paused_at' => now()->utc(),
                'pause_reason_code' => $reason,
            ])->save();
            $this->audit($actor, $promotion, 'promotion.paused', $before, 'paused', $reason, $actor === null ? 'system' : 'administrative_workflow');
        }
    }

    /** @return list<array<string, mixed>> */
    public function publicPlacements(int $limit = 6): array
    {
        if (! config('subscriptions.entitlements_enabled')
            || ! config('subscriptions.features.promotional_slots')) {
            return [];
        }

        $now = now()->utc();
        $query = DB::table('cafe_promotions as promotions')
            ->join('cafes', 'cafes.id', '=', 'promotions.cafe_id')
            ->join('users as owners', 'owners.id', '=', 'cafes.owner_id')
            ->leftJoin('menu_items', 'menu_items.id', '=', 'promotions.destination_menu_item_id')
            ->leftJoin('media_assets as promotion_media', function (JoinClause $join): void {
                $join->on('promotion_media.id', '=', 'promotions.media_asset_id')
                    ->on('promotion_media.cafe_id', '=', 'promotions.cafe_id')
                    ->where('promotion_media.purpose', MediaPurpose::PROMOTION->value)
                    ->where('promotion_media.status', MediaStatus::READY->value);
            })
            ->where('promotions.status', CafePromotionStatus::ACTIVE->value)
            ->where('promotions.starts_at', '<=', $now)
            ->where('promotions.ends_at', '>', $now)
            ->where('cafes.verification_status', 'approved')
            ->whereNull('cafes.archived_at')->whereNull('cafes.suspended_at')
            ->where('cafes.is_open', true)
            ->whereNull('owners.deactivated_at')->whereNotNull('owners.email_verified_at')
            ->where(function ($query): void {
                $query->whereNull('promotions.destination_menu_item_id')
                    ->orWhere(function ($menuQuery): void {
                        $menuQuery->whereNull('menu_items.archived_at')->where('menu_items.in_stock', true)
                            ->whereColumn('menu_items.cafe_id', 'cafes.id');
                    });
            });
        $candidateCount = (int) (clone $query)->count('promotions.id');
        if ($candidateCount === 0) {
            return [];
        }

        $candidateWindow = min(200, $candidateCount);
        $dailyOffset = (int) now()->timezone((string) config('subscriptions.display_timezone', 'Asia/Jakarta'))->format('Yz') % $candidateCount;
        $orderedQuery = fn () => (clone $query)
            ->orderBy('promotions.cafe_id')->orderBy('promotions.activated_at')->orderBy('promotions.id');
        $selectColumns = [
            'promotions.id', 'promotions.cafe_id', 'promotions.title', 'promotions.description',
            'promotions.destination_menu_item_id', 'promotions.activated_at',
            'cafes.name as cafe_name', 'cafes.slug as cafe_slug', 'cafes.area as cafe_area',
            'menu_items.name as menu_name', 'menu_items.id as menu_id',
            'promotion_media.id as media_id', 'promotion_media.width as media_width',
            'promotion_media.height as media_height',
        ];
        $rows = $orderedQuery()->offset($dailyOffset)->limit($candidateWindow)->get($selectColumns);
        if ($rows->count() < $candidateWindow) {
            $rows = $rows->concat($orderedQuery()->limit($candidateWindow - $rows->count())->get($selectColumns))->values();
        }

        if ($rows->isEmpty()) {
            return [];
        }

        $cafeIds = $rows->pluck('cafe_id')->unique()->map(fn ($id): int => (int) $id)->all();
        $cafeMap = Cafe::query()->whereIn('id', $cafeIds)->with('owner:id,deactivated_at,email_verified_at')->get()->keyBy('id');
        $entitlements = app(SubscriptionEntitlementService::class)->forCafes($cafeIds);
        $perCafeCounts = [];
        $eligible = [];
        foreach ($rows as $row) {
            $cafe = $cafeMap->get((int) $row->cafe_id);
            $resolution = $entitlements->get((int) $row->cafe_id, []);
            $slotLimit = (int) ($resolution['limits'][SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value] ?? 0);
            $isEligible = $cafe instanceof Cafe
                && $cafe->verification_status === 'approved'
                && $cafe->archived_at === null
                && $cafe->suspended_at === null
                && $cafe->is_open
                && $cafe->owner_id !== null
                && $cafe->owner?->deactivated_at === null
                && $cafe->owner?->hasVerifiedEmail()
                && (bool) ($resolution['features'][SubscriptionFeatureCode::ACTIVE_SPOTLIGHT_SLOTS->value] ?? false)
                && $slotLimit > 0;
            if (! $isEligible || ($perCafeCounts[$row->cafe_id] ?? 0) >= $slotLimit) {
                continue;
            }
            $perCafeCounts[$row->cafe_id] = ($perCafeCounts[$row->cafe_id] ?? 0) + 1;
            $isTrial = ($resolution['status'] ?? null) === 'trialing';
            $eligible[] = [
                'id' => (int) $row->id,
                'cafeName' => $row->cafe_name,
                'cafeSlug' => $row->cafe_slug,
                'area' => $row->cafe_area,
                'title' => $row->title,
                'description' => $row->description,
                'menuName' => $row->menu_name,
                'media' => $row->media_id === null ? null : [
                    'mediaAssetId' => (string) $row->media_id,
                    'src' => route('media.promotion.show', [
                        'promotion' => (int) $row->id,
                        'mediaAsset' => $row->media_id,
                    ], absolute: false),
                    'width' => (int) $row->media_width,
                    'height' => (int) $row->media_height,
                    'alt' => $row->title,
                ],
                'label' => $isTrial ? 'Promosi trial' : 'Promosi berbayar',
                'destination' => '/dashboard/visitor?tab=orders&cafe='.urlencode((string) $row->cafe_slug)
                    .($row->menu_id ? '&menu='.(int) $row->menu_id : ''),
            ];
        }

        if ($eligible === []) {
            return [];
        }

        $rotation = (int) now()->timezone((string) config('subscriptions.display_timezone', 'Asia/Jakarta'))->format('Ymd') % count($eligible);
        $rotated = array_merge(array_slice($eligible, $rotation), array_slice($eligible, 0, $rotation));

        $placements = array_slice($rotated, 0, max(1, min(12, $limit)));
        $mediaAssetIds = collect($placements)
            ->pluck('media.mediaAssetId')
            ->filter()
            ->values();
        $variantsByMedia = $this->mediaVariants->variantsFor($mediaAssetIds);

        foreach ($placements as &$placement) {
            if (! is_array($placement['media'])) {
                continue;
            }

            $media = $placement['media'];
            $media['srcSet'] = $this->mediaVariants->srcSet(
                'media.promotion.show',
                ['promotion' => $placement['id'], 'mediaAsset' => $media['mediaAssetId']],
                MediaPurpose::PROMOTION,
                $media['width'],
                $variantsByMedia[$media['mediaAssetId']] ?? [],
            );
            unset($media['mediaAssetId']);
            $placement['media'] = $media;
        }
        unset($placement);

        return $placements;
    }

    /** Process one bounded slice of cafes and return the next cursor. */
    public function processBatch(int $limit, int $afterCafeId): array
    {
        $batchSize = max(1, min(100, $limit));
        $cafeIds = CafePromotion::query()->whereIn('status', [CafePromotionStatus::ACTIVE->value, CafePromotionStatus::SCHEDULED->value])
            ->where('cafe_id', '>', max(0, $afterCafeId))->select('cafe_id')->distinct()->orderBy('cafe_id')
            ->limit($batchSize)->pluck('cafe_id')->map(fn ($id): int => (int) $id)->all();
        if ($cafeIds === []) {
            $cafeIds = CafePromotion::query()->whereIn('status', [CafePromotionStatus::ACTIVE->value, CafePromotionStatus::SCHEDULED->value])
                ->select('cafe_id')->distinct()->orderBy('cafe_id')->limit($batchSize)->pluck('cafe_id')->map(fn ($id): int => (int) $id)->all();
        }

        foreach ($cafeIds as $cafeId) {
            $this->reconcileCafe($cafeId);
        }

        return ['processed' => count($cafeIds), 'cursor' => $cafeIds === [] ? 0 : max($cafeIds)];
    }

    public function reconcileCafe(int $cafeId): void
    {
        DB::transaction(function () use ($cafeId): void {
            $cafe = Cafe::query()->lockForUpdate()->find($cafeId);
            if (! $cafe instanceof Cafe) {
                return;
            }
            $this->reconcileLockedCafe($cafe);
        }, attempts: 3);
    }

    /** Reconcile a cafe's promotions while the caller holds its row lock in a transaction. */
    /** @param list<int> $preferredPromotionIds */
    public function reconcileLockedCafe(Cafe $cafe, array $preferredPromotionIds = []): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Cafe promotions must be reconciled within the cafe transaction.');
        }

        $now = now()->utc();
        $promotions = CafePromotion::query()->where('cafe_id', $cafe->id)
            ->whereIn('status', [CafePromotionStatus::ACTIVE->value, CafePromotionStatus::SCHEDULED->value])
            ->orderByRaw('CASE WHEN activated_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('activated_at')->orderBy('id')->lockForUpdate()->get();
        $destinationMenuIds = $promotions->pluck('destination_menu_item_id')->filter()
            ->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $availableDestinationIds = $destinationMenuIds === []
            ? []
            : array_fill_keys(DB::table('menu_items')->whereIn('id', $destinationMenuIds)
                ->where('cafe_id', $cafe->id)->whereNull('archived_at')->where('in_stock', true)
                ->pluck('id')->map(fn ($id): int => (int) $id)->all(), true);
        $eligibility = $this->slots->forCafe($cafe);
        $active = [];
        $scheduledDue = [];

        foreach ($promotions as $promotion) {
            if ($promotion->destination_menu_item_id !== null
                && ! isset($availableDestinationIds[(int) $promotion->destination_menu_item_id])) {
                $this->pauseSystem($promotion, 'destination_unavailable');

                continue;
            }
            if ($promotion->ends_at !== null && $promotion->ends_at->lessThanOrEqualTo($now)) {
                $this->setStatus($promotion, CafePromotionStatus::ENDED, null, 'promotion.ended', 'scheduled_end');

                continue;
            }
            if ($promotion->status === CafePromotionStatus::SCHEDULED
                && $promotion->starts_at !== null && $promotion->starts_at->lessThanOrEqualTo($now)) {
                if (! $eligibility['eligible']) {
                    $this->pauseSystem($promotion, $eligibility['reason'] ?? 'subscription_expired');

                    continue;
                }
                $scheduledDue[] = $promotion;

                continue;
            }
            if ($promotion->status === CafePromotionStatus::ACTIVE) {
                $active[] = $promotion;
            }
        }

        if (! $eligibility['eligible']) {
            foreach ($active as $promotion) {
                $this->pauseSystem($promotion, $eligibility['reason'] ?? 'subscription_expired');
            }

            return;
        }

        $preferredOrder = array_flip(array_map('intval', $preferredPromotionIds));
        usort($active, function (CafePromotion $left, CafePromotion $right) use ($preferredOrder): int {
            $leftId = (int) $left->id;
            $rightId = (int) $right->id;
            $leftPreferred = $preferredOrder[$leftId] ?? PHP_INT_MAX;
            $rightPreferred = $preferredOrder[$rightId] ?? PHP_INT_MAX;

            if ($leftPreferred !== $rightPreferred) {
                return $leftPreferred <=> $rightPreferred;
            }

            $activationOrder = ($left->activated_at?->getTimestamp() ?? PHP_INT_MAX)
                <=> ($right->activated_at?->getTimestamp() ?? PHP_INT_MAX);

            return $activationOrder !== 0 ? $activationOrder : $leftId <=> $rightId;
        });

        $retainedActive = array_slice($active, 0, $eligibility['limit']);
        foreach (array_slice($active, $eligibility['limit']) as $promotion) {
            $this->pauseSystem($promotion, 'slot_limit');
        }

        $availableSlots = max(0, $eligibility['limit'] - count($retainedActive));
        foreach ($scheduledDue as $promotion) {
            if ($availableSlots < 1) {
                $this->pauseSystem($promotion, 'slot_limit');

                continue;
            }

            $promotion->forceFill([
                'status' => CafePromotionStatus::ACTIVE,
                'activated_at' => $promotion->activated_at ?? $now,
                'paused_at' => null,
                'pause_reason_code' => null,
            ])->save();
            $this->audit(null, $promotion, 'promotion.activated', 'scheduled', 'active', 'scheduled_start', 'system');
            $availableSlots--;
        }
    }

    private function mutate(CafePromotion $promotion, User $actor, callable $transition): CafePromotion
    {
        Gate::forUser($actor)->authorize('update', $promotion);

        return DB::transaction(function () use ($promotion, $actor, $transition): CafePromotion {
            $cafe = Cafe::query()->lockForUpdate()->findOrFail($promotion->cafe_id);
            $locked = CafePromotion::query()->where('cafe_id', $cafe->id)->lockForUpdate()->findOrFail($promotion->id);
            Gate::forUser($actor)->authorize('update', $locked);
            $result = $transition($locked);
            [$action, $before, $after, $reason] = $result;
            $this->audit($actor, $locked, $action, $before, $after, $reason);

            return $locked->refresh();
        }, attempts: 3);
    }

    private function assertSlotAvailable(Cafe $cafe, int $ignorePromotionId): void
    {
        $eligibility = $this->slots->forCafe($cafe->fresh(['owner']));
        if (! $eligibility['eligible']) {
            $this->reject('Promosi belum dapat diaktifkan: '.$eligibility['reason'].'.');
        }
        $activeCount = $this->activeQuery((int) $cafe->id, now()->utc())->where('id', '<>', $ignorePromotionId)->count();
        if ($activeCount >= $eligibility['limit']) {
            $this->reject('Kuota slot promosi aktif pada paket gerai sudah penuh.');
        }
    }

    private function assertFeatureRolloutAvailable(Cafe $cafe): void
    {
        $eligibility = $this->slots->forCafe($cafe->fresh(['owner']));
        if (! $eligibility['eligible']) {
            $this->reject('Promotional placement belum tersedia: '.$eligibility['reason'].'.');
        }
    }

    private function activeQuery(int $cafeId, \DateTimeInterface $now): Builder
    {
        return CafePromotion::query()->where('cafe_id', $cafeId)
            ->where('status', CafePromotionStatus::ACTIVE->value)
            ->where('starts_at', '<=', $now)->where('ends_at', '>', $now);
    }

    private function assertDestination(Cafe $cafe, mixed $menuItemId): void
    {
        if ($menuItemId === null) {
            return;
        }
        $menu = DB::table('menu_items')->where('id', $menuItemId)->first(['id', 'cafe_id', 'archived_at', 'in_stock']);
        if ($menu === null || (int) $menu->cafe_id !== (int) $cafe->id
            || $menu->archived_at !== null || ! (bool) $menu->in_stock) {
            $this->reject('Tujuan promosi harus merupakan menu aktif milik gerai yang sama.');
        }
    }

    private function assertState(CafePromotion $promotion, array $allowed): void
    {
        if (! in_array($promotion->status, $allowed, true)) {
            $this->reject('Status promosi tidak mengizinkan tindakan ini.');
        }
    }

    private function validateSchedule(mixed $startsAt, mixed $endsAt, bool $required): void
    {
        if (! $startsAt instanceof CarbonImmutable && $startsAt !== null) {
            $startsAt = CarbonImmutable::parse($startsAt)->utc();
        }
        if (! $endsAt instanceof CarbonImmutable && $endsAt !== null) {
            $endsAt = CarbonImmutable::parse($endsAt)->utc();
        }
        if ($required && (! $startsAt || ! $endsAt)) {
            $this->reject('Jadwal mulai dan berakhir wajib diisi.');
        }
        if ($startsAt && $endsAt && $endsAt->lessThanOrEqualTo($startsAt)) {
            $this->reject('Waktu berakhir harus setelah waktu mulai.');
        }
    }

    private function parseDate(mixed $value): ?CarbonImmutable
    {
        return $value === null || $value === '' ? null : CarbonImmutable::parse($value)->utc();
    }

    private function pauseSystem(CafePromotion $promotion, string $reason): void
    {
        if (! in_array($reason, self::REASON_CODES, true)) {
            $reason = 'cafe_ineligible';
        }
        $before = $promotion->status->value;
        $promotion->forceFill([
            'status' => CafePromotionStatus::PAUSED,
            'paused_at' => now()->utc(),
            'pause_reason_code' => $reason,
        ])->save();
        $this->audit(null, $promotion, 'promotion.paused', $before, 'paused', $reason, 'system');
    }

    private function setStatus(CafePromotion $promotion, CafePromotionStatus $status, ?string $reason, string $action, string $reasonCode): void
    {
        $before = $promotion->status->value;
        $promotion->forceFill(['status' => $status, 'pause_reason_code' => $reason])->save();
        $this->audit(null, $promotion, $action, $before, $status->value, $reasonCode, 'system');
    }

    private function audit(?User $actor, CafePromotion $promotion, string $action, ?string $before, string $after, string $reason, string $actorType = 'owner'): void
    {
        PlatformAuditLog::query()->create([
            'actor_id' => $actor?->id,
            'action' => $action,
            'target_type' => 'cafe_promotion',
            'target_id' => (string) $promotion->id,
            'metadata' => [
                'cafe_id' => (int) $promotion->cafe_id,
                'actor_type' => $actorType,
                'status_before' => $before,
                'status_after' => $after,
                'reason_code' => $reason,
            ],
            'created_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function ownerDto(CafePromotion $promotion, ?string $destinationMenuName = null, array $statusHistory = []): array
    {
        return [
            'id' => $promotion->id,
            'title' => $promotion->title,
            'description' => $promotion->description,
            'destinationMenuItemId' => $promotion->destination_menu_item_id,
            'destinationMenuItemName' => $destinationMenuName,
            'status' => $promotion->status->value,
            'startsAt' => $promotion->starts_at?->timezone('Asia/Jakarta')->toIso8601String(),
            'endsAt' => $promotion->ends_at?->timezone('Asia/Jakarta')->toIso8601String(),
            'activatedAt' => $promotion->activated_at?->timezone('Asia/Jakarta')->toIso8601String(),
            'pausedAt' => $promotion->paused_at?->timezone('Asia/Jakarta')->toIso8601String(),
            'pauseReason' => $promotion->pause_reason_code,
            'statusHistory' => $statusHistory,
            'createdAt' => $promotion->created_at?->timezone('Asia/Jakarta')->toIso8601String(),
            'imageUrl' => $this->ownerMediaUrl($promotion),
            'imageSrcSet' => $this->ownerMediaSrcSet($promotion),
            'imageWidth' => $this->ownerMediaDimension($promotion, 'width'),
            'imageHeight' => $this->ownerMediaDimension($promotion, 'height'),
        ];
    }

    private function ownerMediaUrl(CafePromotion $promotion): ?string
    {
        $asset = $promotion->mediaAsset;
        if ($asset === null
            || (int) $asset->cafe_id !== (int) $promotion->cafe_id
            || $asset->purpose !== MediaPurpose::PROMOTION
            || $asset->status !== MediaStatus::READY) {
            return null;
        }

        return route('owner.promotions.media.show', ['promotion' => $promotion->getKey()], absolute: false);
    }

    private function ownerMediaDimension(CafePromotion $promotion, string $dimension): ?int
    {
        $asset = $promotion->mediaAsset;
        if ($asset === null
            || (int) $asset->cafe_id !== (int) $promotion->cafe_id
            || $asset->purpose !== MediaPurpose::PROMOTION
            || $asset->status !== MediaStatus::READY) {
            return null;
        }

        return $dimension === 'width' ? $asset->width : $asset->height;
    }

    private function ownerMediaSrcSet(CafePromotion $promotion): ?string
    {
        $asset = $promotion->mediaAsset;
        if ($asset === null
            || (int) $asset->cafe_id !== (int) $promotion->cafe_id
            || $asset->purpose !== MediaPurpose::PROMOTION
            || $asset->status !== MediaStatus::READY) {
            return null;
        }

        $variants = $asset->relationLoaded('variants')
            ? $asset->variants->map(fn ($variant): array => [
                'type' => $variant->variant_type,
                'width' => (int) $variant->width,
                'height' => (int) $variant->height,
            ])->all()
            : [];

        return $this->mediaVariants->srcSet(
            'owner.promotions.media.show',
            ['promotion' => $promotion->getKey()],
            MediaPurpose::PROMOTION,
            (int) $asset->width,
            $variants,
        );
    }

    /** @return array<string, int> */
    private function pagination(LengthAwarePaginator $paginator): array
    {
        return [
            'currentPage' => $paginator->currentPage(),
            'lastPage' => $paginator->lastPage(),
            'perPage' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['promotion' => $message]);
    }
}
