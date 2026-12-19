<?php

namespace App\Services\Cafe;

use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Enums\SubscriptionFeatureCode;
use App\Models\Cafe;
use App\Models\User;
use App\Services\CafePromotionService;
use App\Services\Media\MediaVariantProjection;
use App\Services\ReviewVisibility;
use App\Services\SubscriptionEntitlementService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PublicCafePageData
{
    public function __construct(
        private readonly CafeCardPresenter $cards,
        private readonly CafeMenuCategoryJoin $categoryJoin,
        private readonly ReviewVisibility $reviews,
        private readonly SubscriptionEntitlementService $entitlements,
        private readonly CafePromotionService $promotions,
        private readonly MediaVariantProjection $mediaVariants,
    ) {}

    /** @return array<string, mixed> */
    public function home(): array
    {
        $reviewVisibility = $this->reviews;
        $recommendationRecords = $this->publicCafes(12);
        $recommendationIds = $recommendationRecords->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $entitlementMap = config('subscriptions.entitlements_enabled')
            && config('subscriptions.features.search_priority')
            ? $this->entitlements->forCafes($recommendationIds)
            : collect();
        $cafes = $recommendationRecords->map(function (Cafe $cafe) use ($entitlementMap): array {
            $hasSearchPriority = $cafe->is_open
                && $cafe->owner_id !== null
                && $cafe->owner?->deactivated_at === null
                && $cafe->owner?->email_verified_at !== null
                && ($entitlementMap->get((int) $cafe->id)['features'][SubscriptionFeatureCode::SEARCH_PRIORITY->value] ?? false);

            return [
                ...$this->cards->present($cafe),
                'searchPriorityEligible' => (bool) $hasSearchPriority,
            ];
        })->values()->all();
        $spotlightSelections = $this->spotlightSelections();
        $spotlightRecords = $spotlightSelections === []
            ? collect()
            : Cafe::query()
                ->select([
                    'id', 'owner_id', 'slug', 'name', 'area', 'address', 'latitude', 'longitude', 'maps_url',
                    'rating', 'reviews_count', 'wifi_speed', 'wifi_rating', 'price_min', 'price_max',
                    'coworking', 'long_table', 'smoking', 'mushola', 'is_open', 'note', 'image',
                    'profile_media_id',
                ])
                ->with([
                    'owner:id,deactivated_at,email_verified_at',
                    'profileMedia' => fn ($query) => $query
                        ->where('purpose', MediaPurpose::CAFE_PROFILE->value)
                        ->where('status', MediaStatus::READY->value),
                    'profileMedia.variants' => fn ($query) => $query
                        ->where('status', MediaStatus::READY->value)
                        ->select(['id', 'media_asset_id', 'variant_type', 'width', 'height', 'status']),
                ])
                ->whereIn('id', array_keys($spotlightSelections))
                ->get()
                ->keyBy('id');
        $featured = [];
        $featuredCafes = [];
        if ($spotlightSelections !== []) {
            foreach ($spotlightSelections as $cafeId => $status) {
                $cafe = $spotlightRecords->get($cafeId);
                if (! $cafe instanceof Cafe) {
                    continue;
                }
                $isTrial = $status === 'trialing';
                $featured[] = [
                    'id' => (int) $cafe->id,
                    'placement' => $isTrial ? 'trial' : 'sponsored',
                    'isSponsored' => ! $isTrial,
                ];
                $featuredCafes[] = $this->cards->present($cafe);
            }
        } else {
            foreach (array_slice($cafes, 0, 3) as $cafe) {
                $featured[] = [
                    'id' => (int) $cafe['id'],
                    'placement' => 'organic',
                    'isSponsored' => false,
                ];
                $featuredCafes[] = $cafe;
            }
        }

        $userId = Auth::id();
        $featuredCafeIds = array_column($featured, 'id');
        $favoriteCafeIds = $userId && $featuredCafeIds !== []
            ? DB::table('favorites')
                ->where('user_id', $userId)
                ->whereIn('cafe_id', $featuredCafeIds)
                ->pluck('cafe_id')
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all()
            : [];

        $cafeStats = DB::table('cafes')->whereNull('archived_at')->whereNull('suspended_at')
            ->where('verification_status', 'approved')
            ->selectRaw('COUNT(*) as cafe_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN coworking = 1 THEN 1 ELSE 0 END), 0) as coworking_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN long_table = 1 THEN 1 ELSE 0 END), 0) as long_table_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN mushola = 1 THEN 1 ELSE 0 END), 0) as mushola_count')
            ->selectRaw('MIN(CASE WHEN price_min > 0 THEN price_min ELSE NULL END) as minimum_price')
            ->selectRaw('MIN(latitude) as south')
            ->selectRaw('MIN(longitude) as west')
            ->selectRaw('MAX(latitude) as north')
            ->selectRaw('MAX(longitude) as east')
            ->first();

        return [
            'cafes' => $cafes,
            'featured' => $featured,
            'featuredCafes' => $featuredCafes,
            'promotionalPlacements' => $this->promotions->publicPlacements(),
            'favoriteCafeIds' => $favoriteCafeIds,
            'stats' => [
                'cafeCount' => (int) ($cafeStats->cafe_count ?? 0),
                'reviewCount' => (int) $reviewVisibility->publicReviews()->count(),
                'orderCount' => (int) DB::table('orders')->count(),
                'coworkingCount' => (int) ($cafeStats->coworking_count ?? 0),
                'longTableCount' => (int) ($cafeStats->long_table_count ?? 0),
                'musholaCount' => (int) ($cafeStats->mushola_count ?? 0),
                'minimumPrice' => $cafeStats?->minimum_price === null ? null : (int) $cafeStats->minimum_price,
                'mapBounds' => $cafeStats?->south === null ? null : [
                    (float) $cafeStats->south,
                    (float) $cafeStats->west,
                    (float) $cafeStats->north,
                    (float) $cafeStats->east,
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function visitor(?User $user): array
    {
        $reviewVisibility = $this->reviews;
        $cafes = $this->visitorCafes(12)->map(fn (Cafe $cafe): array => $this->visitorCard($cafe))->values()->all();
        $cafeStats = DB::table('cafes')
            ->whereNull('archived_at')
            ->whereNull('suspended_at')
            ->where('verification_status', 'approved')
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN is_open = 1 THEN 1 ELSE 0 END), 0) as open_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN coworking = 1 THEN 1 ELSE 0 END), 0) as coworking_count')
            ->first();
        $ordersCount = $user
            ? (int) DB::table('orders')->where('user_id', $user->id)->count()
            : 0;
        $visitedCafesCount = $user
            ? (int) DB::table('orders')->where('user_id', $user->id)->distinct()->count('cafe_id')
            : 0;
        $recommendationIds = array_column($cafes, 'id');
        $favoriteCafeIds = $user && $recommendationIds !== []
            ? DB::table('favorites')->where('user_id', $user->id)->whereIn('cafe_id', $recommendationIds)
                ->pluck('cafe_id')->map(fn ($id): int => (int) $id)->all()
            : [];

        $stamps = $user
            ? DB::table('loyalty_stamps')
                ->where('user_id', $user->id)
                ->get()
                ->map(fn (object $stamp): array => [
                    ...((array) $stamp),
                    'stamped' => true,
                ])
                ->values()
                ->all()
            : [];

        $latestReview = $user
            ? $reviewVisibility->publicReviews()
                ->join('cafes', 'cafes.id', '=', 'reviews.cafe_id')
                ->where('reviews.user_id', $user->id)
                ->latest('reviews.published_at')
                ->select(
                    'reviews.id',
                    'reviews.cafe_id',
                    'reviews.rating',
                    'reviews.category',
                    'reviews.content',
                    'reviews.verified',
                    'reviews.helpful_count',
                    'reviews.published_at',
                    'cafes.name as cafe_name',
                    'cafes.area as cafe_area',
                    'cafes.image as cafe_image',
                )
                ->first()
            : null;
        $reviewComments = $latestReview
            ? $reviewVisibility->publicReplies((int) $latestReview->id)
                ->leftJoin('users', 'users.id', '=', 'review_replies.user_id')
                ->orderBy('review_replies.replied_at')
                ->select(
                    'review_replies.id',
                    'review_replies.content',
                    'review_replies.replied_at',
                    'users.name as author_name',
                )
                ->get()
                ->map(fn (object $comment): array => [
                    'id' => $comment->id,
                    'authorName' => $comment->author_name ?? 'Pengunjung',
                    'content' => $comment->content,
                    'createdAt' => $comment->replied_at,
                ])
                ->values()
                ->all()
            : [];
        $hasVotedHelpful = $latestReview && $user
            ? DB::table('review_votes')
                ->where('review_id', $latestReview->id)
                ->where('user_id', $user->id)
                ->where('helpful', true)
                ->exists()
            : false;

        return [
            'visitorCafes' => $cafes,
            'visitorStamps' => $stamps,
            'visitorStats' => [
                'stampsCount' => count($stamps),
                'pointsBalance' => 0,
                'visitedCafesCount' => $visitedCafesCount,
                'ordersCount' => $ordersCount,
                'totalCafesCount' => (int) ($cafeStats->total_count ?? 0),
                'openCafesCount' => (int) ($cafeStats->open_count ?? 0),
                'wfcCafesCount' => (int) ($cafeStats->coworking_count ?? 0),
            ],
            'visitorFavoriteCafeIds' => $favoriteCafeIds,
            'latestVerifiedReview' => $latestReview ? [
                'id' => $latestReview->id,
                'cafeId' => $latestReview->cafe_id,
                'cafeName' => $latestReview->cafe_name,
                'cafeArea' => $latestReview->cafe_area,
                'cafeImage' => $latestReview->cafe_image,
                'rating' => (int) $latestReview->rating,
                'category' => $latestReview->category,
                'content' => $latestReview->content,
                'verified' => (bool) $latestReview->verified,
                'helpfulCount' => (int) $latestReview->helpful_count,
                'hasVotedHelpful' => $hasVotedHelpful,
                'publishedAt' => $latestReview->published_at,
                'commentsCount' => count($reviewComments),
                'comments' => $reviewComments,
            ] : null,
        ];
    }

    /** @return array<string, mixed>|null */
    public function visitorCafeByIdentifier(string $identifier): ?array
    {
        $cafe = Cafe::query()
            ->select([
                'id', 'owner_id', 'slug', 'name', 'area', 'address', 'latitude', 'longitude', 'maps_url',
                'rating', 'reviews_count', 'wifi_speed', 'wifi_rating', 'price_min', 'price_max',
                'coworking', 'long_table', 'smoking', 'mushola', 'is_open', 'note', 'image',
                'verification_status', 'archived_at', 'suspended_at', 'profile_media_id',
            ])
            ->with([
                'owner:id,deactivated_at,email_verified_at',
                'profileMedia' => fn ($query) => $query
                    ->where('purpose', MediaPurpose::CAFE_PROFILE->value)
                    ->where('status', MediaStatus::READY->value),
                'profileMedia.variants' => fn ($query) => $query
                    ->where('status', MediaStatus::READY->value)
                    ->select(['id', 'media_asset_id', 'variant_type', 'width', 'height', 'status']),
            ])
            ->whereNull('archived_at')
            ->whereNull('suspended_at')
            ->where('verification_status', 'approved')
            ->where(fn (Builder $query) => ctype_digit($identifier)
                ? $query->whereKey((int) $identifier)
                : $query->where('slug', $identifier))
            ->first();

        return $cafe ? $this->visitorCard($cafe) : null;
    }

    /** @return array{menuItems: list<array<string, mixed>>, tables: list<array<string, mixed>>} */
    public function orderCatalog(Cafe $cafe): array
    {
        $menuRecords = DB::table('menu_items')
            ->leftJoin('menu_categories', $this->categoryJoin->apply(...))
            ->leftJoin('media_assets as menu_media', function (JoinClause $join): void {
                $join->on('menu_media.id', '=', 'menu_items.image_media_id')
                    ->on('menu_media.cafe_id', '=', 'menu_items.cafe_id')
                    ->where('menu_media.purpose', MediaPurpose::MENU_ITEM->value)
                    ->where('menu_media.status', MediaStatus::READY->value);
            })
            ->where('menu_items.cafe_id', $cafe->id)
            ->where('menu_items.in_stock', true)
            ->whereNull('menu_items.archived_at')
            ->orderByDesc('menu_items.barista_recommendation')
            ->orderBy('menu_items.name')
            ->get([
                'menu_items.id', 'menu_items.name', 'menu_items.description', 'menu_items.price',
                'menu_items.serving_temperature', 'menu_items.barista_recommendation', 'menu_items.image',
                'menu_categories.name as category_name',
                'menu_media.id as managed_image_media_id',
                'menu_media.width as managed_image_width',
                'menu_media.height as managed_image_height',
            ])
            ->values();
        $menuVariantMap = $this->mediaVariants->variantsFor($menuRecords->pluck('managed_image_media_id'));
        $menuItems = $menuRecords->map(fn (object $item, int $index): array => [
            'id' => (string) $item->id,
            'name' => $item->name,
            'image' => $item->managed_image_media_id !== null
                ? route('media.menu-item.show', [
                    'menuItem' => $item->id,
                    'mediaAsset' => $item->managed_image_media_id,
                ], absolute: false)
                : $item->image,
            'imageSrcSet' => $item->managed_image_media_id !== null
                ? $this->mediaVariants->srcSet(
                    'media.menu-item.show',
                    ['menuItem' => $item->id, 'mediaAsset' => $item->managed_image_media_id],
                    MediaPurpose::MENU_ITEM,
                    (int) $item->managed_image_width,
                    $menuVariantMap[$item->managed_image_media_id] ?? [],
                )
                : null,
            'imageWidth' => $item->managed_image_width,
            'imageHeight' => $item->managed_image_height,
            'category' => $item->category_name ?? 'Signature',
            'price' => (float) $item->price,
            'description' => $item->description ?: 'Racikan spesial dari barista '.$cafe->name.'.',
            'tags' => array_values(array_filter([
                $item->barista_recommendation ? 'Best Seller' : null,
                $item->category_name,
            ])),
            'temp' => ucfirst((string) ($item->serving_temperature ?? 'Hot')),
            'qty' => $index === 0 ? 1 : 0,
        ])->all();

        $tables = DB::table('cafe_tables')
            ->join('table_zones', 'table_zones.id', '=', 'cafe_tables.zone_id')
            ->where('table_zones.cafe_id', $cafe->id)
            ->orderBy('cafe_tables.id')
            ->get([
                'cafe_tables.id', 'cafe_tables.table_number', 'cafe_tables.capacity',
                'cafe_tables.status', 'table_zones.name as zone_name',
            ])
            ->map(fn (object $table): array => [
                'id' => (string) $table->table_number,
                'tableId' => (int) $table->id,
                'name' => 'Meja #'.$table->table_number,
                'seats' => $table->capacity.' Kursi',
                'tag' => $table->zone_name ?? 'Indoor',
                'isAvailable' => $table->status !== 'occupied',
            ])
            ->all();

        return ['menuItems' => $menuItems, 'tables' => $tables];
    }

    /** @return EloquentCollection<int, Cafe> */
    private function visitorCafes(?int $limit = null): EloquentCollection
    {
        return $this->publicCafes($limit);
    }

    /** @return EloquentCollection<int, Cafe> */
    private function publicCafes(?int $limit = null): EloquentCollection
    {
        return Cafe::query()
            ->select([
                'id', 'owner_id', 'slug', 'name', 'area', 'address', 'latitude', 'longitude', 'maps_url',
                'rating', 'reviews_count', 'wifi_speed', 'wifi_rating', 'price_min', 'price_max',
                'coworking', 'long_table', 'smoking', 'mushola', 'is_open', 'note', 'image',
                'verification_status', 'archived_at', 'suspended_at', 'profile_media_id',
            ])
            ->with([
                'owner:id,deactivated_at,email_verified_at',
                'profileMedia' => fn ($query) => $query
                    ->where('purpose', MediaPurpose::CAFE_PROFILE->value)
                    ->where('status', MediaStatus::READY->value),
                'profileMedia.variants' => fn ($query) => $query
                    ->where('status', MediaStatus::READY->value)
                    ->select(['id', 'media_asset_id', 'variant_type', 'width', 'height', 'status']),
            ])
            ->whereNull('archived_at')
            ->whereNull('suspended_at')
            ->where('verification_status', 'approved')
            ->orderByDesc('rating')
            ->orderBy('id')
            ->when($limit !== null, fn ($query) => $query->limit($limit))
            ->get();
    }

    /** @return array<int, string> Cafe ids mapped to their effective subscription status. */
    private function spotlightSelections(): array
    {
        if (! config('subscriptions.entitlements_enabled') || ! config('subscriptions.features.homepage_spotlight')) {
            return [];
        }

        $candidateQuery = $this->spotlightCandidateQuery();
        $eligibleCount = 0;
        $candidateQuery()->chunkById(400, function (EloquentCollection $cafes) use (&$eligibleCount): void {
            $entitlements = $this->entitlements->forCafes($cafes->pluck('id')->map(fn ($id): int => (int) $id)->all());
            foreach ($cafes as $cafe) {
                if ($entitlements->get((int) $cafe->id)['features'][SubscriptionFeatureCode::HOMEPAGE_SPOTLIGHT->value] ?? false) {
                    $eligibleCount++;
                }
            }
        }, 'cafes.id', 'id');

        if ($eligibleCount === 0) {
            return [];
        }

        $rotation = (int) now()->timezone((string) config('subscriptions.display_timezone', 'Asia/Jakarta'))->format('Ymd') % $eligibleCount;
        $desiredPositions = [];
        for ($offset = 0; $offset < min(3, $eligibleCount); $offset++) {
            $desiredPositions[] = ($rotation + $offset) % $eligibleCount;
        }
        $desiredPositionSet = array_fill_keys($desiredPositions, true);
        $eligibleIndex = 0;
        $selected = [];
        $candidateQuery()->chunkById(400, function (EloquentCollection $cafes) use (&$eligibleIndex, &$selected, $desiredPositionSet): void {
            $entitlements = $this->entitlements->forCafes($cafes->pluck('id')->map(fn ($id): int => (int) $id)->all());
            foreach ($cafes as $cafe) {
                $resolution = $entitlements->get((int) $cafe->id);
                if (! ($resolution['features'][SubscriptionFeatureCode::HOMEPAGE_SPOTLIGHT->value] ?? false)) {
                    continue;
                }
                if (isset($desiredPositionSet[$eligibleIndex])) {
                    $selected[$eligibleIndex] = [(int) $cafe->id, (string) ($resolution['status'] ?? 'active')];
                }
                $eligibleIndex++;
            }
        }, 'cafes.id', 'id');

        $ordered = [];
        foreach ($desiredPositions as $position) {
            if (isset($selected[$position])) {
                [$cafeId, $status] = $selected[$position];
                $ordered[$cafeId] = $status;
            }
        }

        return $ordered;
    }

    /** @return \Closure(): Builder<Cafe> */
    private function spotlightCandidateQuery(): \Closure
    {
        return fn () => Cafe::query()
            ->select(['cafes.id', 'cafes.owner_id'])
            ->join('users as spotlight_owners', 'spotlight_owners.id', '=', 'cafes.owner_id')
            ->whereNull('cafes.archived_at')->whereNull('cafes.suspended_at')
            ->where('cafes.verification_status', 'approved')->where('cafes.is_open', true)
            ->whereNull('spotlight_owners.deactivated_at')->whereNotNull('spotlight_owners.email_verified_at')
            ->orderBy('cafes.id');
    }

    /** @return array<string, mixed> */
    private function visitorCard(Cafe $cafe): array
    {
        $hasEligibleOwner = $cafe->owner_id !== null && $cafe->owner?->deactivated_at === null;

        return [
            ...$this->cards->present($cafe),
            'canOrderNow' => $cafe->verification_status === 'approved'
                && $cafe->archived_at === null && $cafe->suspended_at === null
                && (bool) ($cafe->is_open ?? true) && $hasEligibleOwner,
            'canReserve' => $cafe->verification_status === 'approved'
                && $cafe->archived_at === null && $cafe->suspended_at === null && $hasEligibleOwner,
        ];
    }
}
