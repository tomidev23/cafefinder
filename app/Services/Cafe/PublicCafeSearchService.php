<?php

namespace App\Services\Cafe;

use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Enums\SubscriptionFeatureCode;
use App\Models\Cafe;
use App\Services\SubscriptionEntitlementService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use stdClass;

class PublicCafeSearchService
{
    private const EARTH_RADIUS_METERS = 6_371_000;

    private const CANDIDATE_CHUNK_SIZE = 1_000;

    private const MAXIMUM_OFFSET = 10_000;

    public function __construct(private readonly SubscriptionEntitlementService $entitlements) {}

    /**
     * Search all eligible cafe candidates, then return a bounded stable page.
     *
     * @param  array<string, mixed>  $filters
     * @return array{cafes: Collection<int, Cafe>, current_page: int, per_page: int, has_more: bool}
     */
    public function search(array $filters): array
    {
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['per_page'] ?? 20);
        $offset = ($page - 1) * $perPage;

        if ($page < 1 || $perPage < 1 || $perPage > 50 || $offset > self::MAXIMUM_OFFSET) {
            throw ValidationException::withMessages([
                'page' => ['Parameter halaman berada di luar batas operasional.'],
            ]);
        }

        $query = $this->candidateQuery($filters);
        $sort = $filters['sort'] ?? null;
        $hasCoordinates = isset($filters['from_lat'], $filters['from_lng']);
        $needsGlobalOrdering = in_array($sort, ['name', 'distance', 'relevance'], true)
            || isset($filters['radius'])
            || ($sort === null && (isset($filters['q']) || $hasCoordinates || isset($filters['intent']) || isset($filters['area_group'])));

        if (! $needsGlobalOrdering && $sort === 'rating') {
            $rows = $query
                ->orderByRaw('COALESCE(cafes.rating, 0) DESC')
                ->orderBy('cafes.id')
                ->offset($offset)
                ->limit($perPage + 1)
                ->get();

            return $this->pageFromRows($rows, $filters, $page, $perPage);
        }

        if (! $needsGlobalOrdering) {
            $rows = $query
                ->orderBy('cafes.id')
                ->offset($offset)
                ->limit($perPage + 1)
                ->get();

            return $this->pageFromRows($rows, $filters, $page, $perPage);
        }

        return $this->streamOrderedCandidates($query, $filters, $page, $perPage, $offset);
    }

    /**
     * Return bounded cafe markers in a map viewport.
     *
     * @param  array<string, mixed>  $bounds
     * @param  array<string, mixed>  $filters
     * @return array{cafes: Collection<int, array<string, mixed>>, limited: bool, limit: int}
     */
    public function viewport(array $bounds, array $filters): array
    {
        $query = $this->candidateQuery([
            ...$filters,
            'search_context' => 'map',
        ]);
        $west = (float) $bounds['west'];
        $east = (float) $bounds['east'];
        $south = (float) $bounds['south'];
        $north = (float) $bounds['north'];

        $query->whereBetween('cafes.latitude', [$south, $north]);
        if ($west <= $east) {
            $query->whereBetween('cafes.longitude', [$west, $east]);
        } else {
            $query->where(function (Builder $longitudeQuery) use ($west, $east): void {
                $longitudeQuery->where('cafes.longitude', '>=', $west)
                    ->orWhere('cafes.longitude', '<=', $east);
            });
        }

        $rows = $query
            ->when(isset($filters['selected_id']), fn (Builder $markerQuery) => $markerQuery
                ->orderByRaw('CASE WHEN cafes.id = ? THEN 0 ELSE 1 END', [(int) $filters['selected_id']]))
            ->orderBy('cafes.id')
            ->limit(201)
            ->get([
                'cafes.id', 'cafes.name', 'cafes.latitude', 'cafes.longitude',
                'cafes.rating', 'cafes.reviews_count', 'cafes.image', 'cafes.is_open',
            ]);
        $limited = $rows->count() > 200;

        return [
            'cafes' => $rows->take(200)->map(fn (Cafe $cafe): array => [
                'id' => (int) $cafe->id,
                'name' => (string) $cafe->name,
                'lat' => $cafe->latitude,
                'lng' => $cafe->longitude,
                'rating' => (int) $cafe->reviews_count > 0 ? $cafe->rating : null,
                'image' => $cafe->image,
                'is_open' => (bool) $cafe->is_open,
            ])->values(),
            'limited' => $limited,
            'limit' => 200,
        ];
    }

    /** @param array<string, mixed> $filters */
    private function candidateQuery(array $filters, bool $lightweight = false): Builder
    {
        $query = Cafe::query()
            ->select($this->candidateColumns($lightweight))
            ->leftJoin('users as public_cafe_owners', 'public_cafe_owners.id', '=', 'cafes.owner_id')
            ->addSelect([
                'public_cafe_owners.deactivated_at as _public_owner_deactivated_at',
                'public_cafe_owners.email_verified_at as _public_owner_email_verified_at',
            ])
            ->whereNull('cafes.archived_at')
            ->whereNull('cafes.suspended_at')
            ->where('cafes.verification_status', 'approved');

        if (($filters['search_context'] ?? null) !== 'hero') {
            $query->whereNotNull('cafes.latitude')->whereNotNull('cafes.longitude');
        }

        if (isset($filters['q']) && $filters['q'] !== '') {
            $search = (string) $filters['q'];
            $query->where(function (Builder $searchQuery) use ($search, $filters): void {
                $searchQuery->where('cafes.name', 'like', "%{$search}%")
                    ->orWhere('cafes.area', 'like', "%{$search}%")
                    ->orWhere('cafes.address', 'like', "%{$search}%");

                if (($filters['search_context'] ?? null) === 'hero') {
                    $searchQuery->orWhere('cafes.note', 'like', "%{$search}%");
                }
            });
        }

        if (isset($filters['category'])) {
            $query->whereExists(function ($categoryQuery) use ($filters): void {
                $categoryQuery->selectRaw('1')
                    ->from('menu_items')
                    ->join('menu_categories', 'menu_categories.id', '=', 'menu_items.category_id')
                    ->whereColumn('menu_items.cafe_id', 'cafes.id')
                    ->whereColumn('menu_categories.cafe_id', 'menu_items.cafe_id')
                    ->whereNull('menu_items.archived_at')
                    ->where('menu_categories.name', $filters['category']);
            });
        }

        foreach ([
            'coworking' => 'coworking',
            'long_table' => 'long_table',
            'smoking' => 'smoking',
            'mushola' => 'mushola',
        ] as $filter => $column) {
            if (($filters[$filter] ?? false) === true) {
                $query->where("cafes.{$column}", true);
            }
        }

        if (($filters['wifi'] ?? false) === true) {
            $query->where(fn (Builder $wifiQuery) => $wifiQuery
                ->where('cafes.wifi_rating', '>=', 4)
                ->orWhere('cafes.wifi_speed', '>=', 100));
        }

        if (($filters['open_now'] ?? false) === true) {
            $query->where('cafes.is_open', true);
        }

        if (($filters['available_table'] ?? false) === true) {
            $query->whereExists(function ($tableQuery): void {
                $tableQuery->selectRaw('1')
                    ->from('cafe_tables')
                    ->join('table_zones', 'table_zones.id', '=', 'cafe_tables.zone_id')
                    ->whereColumn('table_zones.cafe_id', 'cafes.id')
                    ->where('cafe_tables.status', 'available');
            });
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{cafes: Collection<int, Cafe>, current_page: int, per_page: int, has_more: bool}
     */
    private function streamOrderedCandidates(Builder $query, array $filters, int $page, int $perPage, int $offset): array
    {
        $requiredCount = $offset + $perPage + 1;
        $retained = [];
        $search = (string) ($filters['q'] ?? '');
        $searchWasProvided = array_key_exists('q', $filters) && $filters['q'] !== null;
        $normalizedSearch = mb_strtolower($search);
        $sort = $filters['sort'] ?? null;
        $hasCoordinates = isset($filters['from_lat'], $filters['from_lng']);
        $originLat = $hasCoordinates ? (float) $filters['from_lat'] : null;
        $originLng = $hasCoordinates ? (float) $filters['from_lng'] : null;
        $priorityIsRelevant = $sort === null && ($search !== ''
            || ($searchWasProvided && $search === '')
            || ($hasCoordinates && ! isset($filters['intent'], $filters['area_group'])));
        $priorityAvailable = $priorityIsRelevant
            && (bool) config('subscriptions.entitlements_enabled')
            && (bool) config('subscriptions.features.search_priority');
        $compareCandidates = fn (object $first, object $second): int => $this->compare(
            $first,
            $second,
            $search,
            $searchWasProvided,
            $sort,
            $hasCoordinates,
            $filters,
        );

        $query->select($this->candidateColumns(true))
            ->addSelect([
                'public_cafe_owners.deactivated_at as _public_owner_deactivated_at',
                'public_cafe_owners.email_verified_at as _public_owner_email_verified_at',
            ])
            ->orderBy('cafes.id')
            ->toBase()
            ->chunkById(self::CANDIDATE_CHUNK_SIZE, function (Collection $cafes) use (&$retained, $requiredCount, $filters, $search, $normalizedSearch, $hasCoordinates, $originLat, $originLng, $priorityAvailable, $compareCandidates): void {
                $cafeIds = $cafes->map(fn (stdClass $cafe): int => (int) $cafe->id)->all();
                $priorityByCafe = $priorityAvailable ? $this->entitlements->forCafes($cafeIds) : collect();

                foreach ($cafes as $cafe) {
                    if (! $this->matchesIntent($cafe, $filters['intent'] ?? null)
                        || ! $this->matchesAreaGroup((string) ($cafe->area ?: $cafe->address ?: ''), $filters['area_group'] ?? null)) {
                        continue;
                    }

                    $distance = null;
                    if ($hasCoordinates && $cafe->latitude !== null && $cafe->longitude !== null) {
                        $distance = $this->distanceMeters($cafe, $originLat, $originLng);
                    }

                    if (isset($filters['radius']) && ($distance === null || round($distance) > (float) $filters['radius'])) {
                        continue;
                    }

                    if ($priorityAvailable) {
                        $cafe->_search_priority = $this->hasSearchPriority($cafe, $priorityByCafe);
                    } else {
                        $cafe->_search_priority = false;
                    }
                    if ($search !== '') {
                        $cafe->_relevance_tier = $this->relevanceTier(
                            $cafe,
                            $normalizedSearch,
                            (string) ($filters['search_context'] ?? 'api'),
                        );
                    }
                    if ($distance !== null) {
                        $cafe->distance = round($distance);
                        $cafe->distance_formatted = $distance < 1000
                            ? round($distance).' m'
                            : number_format($distance / 1000, 1).' km';
                        $cafe->_distance_raw = $distance;
                    }

                    $this->retainTopCandidate($retained, $cafe, $requiredCount, $compareCandidates);
                }
            }, 'cafes.id', 'id');

        usort($retained, $compareCandidates);

        $hasMore = count($retained) > $offset + $perPage;
        $orderedCandidates = array_slice($retained, $offset, $perPage);
        $cafeIds = array_map(fn (stdClass $cafe): int => (int) $cafe->id, $orderedCandidates);
        $cafesById = $cafeIds === []
            ? collect()
            : $this->candidateQuery($filters)->whereIn('cafes.id', $cafeIds)->get()->keyBy('id');
        $cafes = collect($orderedCandidates)->map(function (stdClass $candidate) use ($cafesById): ?Cafe {
            $cafe = $cafesById->get((int) $candidate->id);
            if (! $cafe instanceof Cafe) {
                return null;
            }

            $cafe->setAttribute('_search_priority', (bool) $candidate->_search_priority);
            if (isset($candidate->_relevance_tier)) {
                $cafe->setAttribute('_relevance_tier', (int) $candidate->_relevance_tier);
            }
            if (isset($candidate->_distance_raw)) {
                $cafe->setAttribute('distance', $candidate->distance);
                $cafe->setAttribute('distance_formatted', $candidate->distance_formatted);
                $cafe->setAttribute('_distance_raw', (float) $candidate->_distance_raw);
            }

            return $cafe;
        })->filter(fn (?Cafe $cafe): bool => $cafe instanceof Cafe)->values();

        return [
            'cafes' => $this->loadProfileMedia($cafes->map(function (Cafe $cafe): Cafe {
                $cafe->offsetUnset('_distance_raw');

                return $cafe;
            })->values()),
            'current_page' => $page,
            'per_page' => $perPage,
            'has_more' => $hasMore,
        ];
    }

    /** @param Collection<int, Cafe> $rows
     * @param  array<string, mixed>  $filters
     * @return array{cafes: Collection<int, Cafe>, current_page: int, per_page: int, has_more: bool}
     */
    private function pageFromRows(Collection $rows, array $filters, int $page, int $perPage): array
    {
        $hasMore = $rows->count() > $perPage;
        $cafes = $this->loadProfileMedia($rows->take($perPage));
        if (isset($filters['from_lat'], $filters['from_lng'])) {
            $cafes = $cafes->map(function (Cafe $cafe) use ($filters): Cafe {
                $distance = $this->distanceMeters($cafe, (float) $filters['from_lat'], (float) $filters['from_lng']);
                $cafe->setAttribute('distance', round($distance));
                $cafe->setAttribute('distance_formatted', $distance < 1000
                    ? round($distance).' m'
                    : number_format($distance / 1000, 1).' km');

                return $cafe;
            });
        }

        return [
            'cafes' => $cafes->values(),
            'current_page' => $page,
            'per_page' => $perPage,
            'has_more' => $hasMore,
        ];
    }

    /** @param Collection<int, Cafe> $cafes
     * @return EloquentCollection<int, Cafe>
     */
    private function loadProfileMedia(Collection $cafes): EloquentCollection
    {
        $cafeRecords = EloquentCollection::make($cafes->values()->all());
        if ($cafeRecords->isEmpty()) {
            return $cafeRecords;
        }

        $cafeRecords->load([
            'profileMedia' => fn ($query) => $query
                ->where('purpose', MediaPurpose::CAFE_PROFILE->value)
                ->where('status', MediaStatus::READY->value)
                ->select(['id', 'cafe_id', 'purpose', 'status', 'width', 'height']),
            'profileMedia.variants' => fn ($query) => $query
                ->where('status', MediaStatus::READY->value)
                ->select(['id', 'cafe_id', 'media_asset_id', 'variant_type', 'width', 'height', 'status']),
        ]);

        return $cafeRecords;
    }

    /** @param Collection<int, array<string, mixed>> $priorityByCafe */
    private function hasSearchPriority(object $cafe, Collection $priorityByCafe): bool
    {
        if ($cafe->owner_id === null || $cafe->_public_owner_deactivated_at !== null
            || $cafe->_public_owner_email_verified_at === null || ! (bool) $cafe->is_open) {
            return false;
        }

        return (bool) ($priorityByCafe->get((int) $cafe->id)['features'][SubscriptionFeatureCode::SEARCH_PRIORITY->value] ?? false);
    }

    private function compare(object $first, object $second, string $search, bool $searchWasProvided, ?string $sort, bool $hasCoordinates, array $filters): int
    {
        if ($sort === 'rating') {
            return (($second->rating ?? 0) <=> ($first->rating ?? 0)) ?: ($first->id <=> $second->id);
        }

        if ($sort === 'name') {
            return strcasecmp((string) $first->name, (string) $second->name) ?: ((int) $first->id <=> (int) $second->id);
        }

        if ($sort === 'distance') {
            return (($first->_distance_raw ?? INF) <=> ($second->_distance_raw ?? INF))
                ?: ((int) $first->id <=> (int) $second->id);
        }

        if ($search !== '') {
            $firstTier = (int) $first->_relevance_tier;
            $secondTier = (int) $second->_relevance_tier;
            if ($firstTier !== $secondTier) {
                return $firstTier <=> $secondTier;
            }

            if ($sort === null) {
                $priorityOrder = (int) $second->_search_priority <=> (int) $first->_search_priority;
                if ($priorityOrder !== 0) {
                    return $priorityOrder;
                }
            }
        } elseif ($searchWasProvided && $sort === null) {
            $priorityOrder = (int) $second->_search_priority <=> (int) $first->_search_priority;
            if ($priorityOrder !== 0) {
                return $priorityOrder;
            }

            if ($hasCoordinates) {
                $distanceOrder = ($first->_distance_raw ?? INF) <=> ($second->_distance_raw ?? INF);
                if ($distanceOrder !== 0) {
                    return $distanceOrder;
                }
            }

            return (int) $first->id <=> (int) $second->id;
        } elseif ($sort === null && $hasCoordinates && ! isset($filters['intent'], $filters['area_group'])) {
            $distanceOrder = ($first->_distance_raw ?? INF) <=> ($second->_distance_raw ?? INF);
            if ($distanceOrder !== 0) {
                return $distanceOrder;
            }

            $priorityOrder = (int) $second->_search_priority <=> (int) $first->_search_priority;
            if ($priorityOrder !== 0) {
                return $priorityOrder;
            }

            return (int) $first->id <=> (int) $second->id;
        }

        if ($hasCoordinates && ($sort === null || $sort === 'relevance')) {
            $distanceOrder = ($first->_distance_raw ?? INF) <=> ($second->_distance_raw ?? INF);
            if ($distanceOrder !== 0) {
                return $distanceOrder;
            }
        }

        return (int) $first->id <=> (int) $second->id;
    }

    private function relevanceTier(object $cafe, string $normalizedSearch, string $context): int
    {
        $name = mb_strtolower((string) $cafe->name);

        if ($name === $normalizedSearch) {
            return 0;
        }
        if (str_starts_with($name, $normalizedSearch)) {
            return 1;
        }
        if (str_contains($name, $normalizedSearch)) {
            return 2;
        }
        if (str_contains(mb_strtolower((string) $cafe->area), $normalizedSearch)
            || str_contains(mb_strtolower((string) $cafe->address), $normalizedSearch)) {
            return 3;
        }
        if ($context === 'hero' && str_contains(mb_strtolower((string) $cafe->note), $normalizedSearch)) {
            return 4;
        }

        return 4;
    }

    private function matchesIntent(object $cafe, mixed $intent): bool
    {
        if ($intent === null) {
            return true;
        }

        $wifi = $cafe->wifi ?? 0;
        $onlineOrder = (bool) ($cafe->is_open ?? true);

        return match ($intent) {
            'wfh' => (bool) $cafe->coworking || (bool) $cafe->long_table || (int) $cafe->wifi_speed >= 100 || $wifi >= 4,
            'meeting' => (bool) $cafe->long_table || (bool) $cafe->coworking,
            'hangout' => (bool) $cafe->smoking || (bool) $cafe->outdoor || (! $cafe->coworking && ! $cafe->long_table),
            'takeaway' => $onlineOrder,
            default => true,
        };
    }

    private function matchesAreaGroup(string $area, mixed $group): bool
    {
        if ($group === null) {
            return true;
        }

        $text = mb_strtolower($area);
        $matchedGroup = match (true) {
            $text === '' => 'batam',
            str_contains($text, 'batam center') || str_contains($text, 'greenland') || str_contains($text, 'galael') || str_contains($text, 'mega legenda') => 'batam-center',
            str_contains($text, 'nagoya') || str_contains($text, 'pelita') || str_contains($text, 'penuin') || str_contains($text, 'jasa') => 'nagoya-penuin',
            str_contains($text, 'tiban') || str_contains($text, 'sekupang') => 'tiban-sekupang',
            str_contains($text, 'bengkong') || str_contains($text, 'pasir putih') || str_contains($text, 'golden prawn') => 'bengkong-pasir-putih',
            str_contains($text, 'batu aji') || str_contains($text, 'tembesi') || str_contains($text, 'trans barelang') => 'batu-aji-tembesi',
            str_contains($text, 'batam kota') || str_contains($text, 'sungai panas') => 'sungai-panas',
            default => 'lainnya',
        };

        return $matchedGroup === $group;
    }

    private function distanceMeters(object $cafe, float $targetLatitude, float $targetLongitude): float
    {
        $latitudeFrom = deg2rad((float) $cafe->latitude);
        $longitudeFrom = deg2rad((float) $cafe->longitude);
        $latitudeTo = deg2rad($targetLatitude);
        $longitudeTo = deg2rad($targetLongitude);
        $latitudeDelta = $latitudeTo - $latitudeFrom;
        $longitudeDelta = $longitudeTo - $longitudeFrom;
        $haversine = sin($latitudeDelta / 2) ** 2
            + cos($latitudeFrom) * cos($latitudeTo) * sin($longitudeDelta / 2) ** 2;
        $angle = 2 * asin(sqrt(min(1, max(0, $haversine))));

        return $angle * self::EARTH_RADIUS_METERS;
    }

    /**
     * Retain the best candidates in a max-heap whose root is the worst retained row.
     *
     * @param  array<int, stdClass>  $heap
     */
    private function retainTopCandidate(array &$heap, stdClass $candidate, int $maximum, Closure $compare): void
    {
        if (count($heap) < $maximum) {
            $heap[] = $candidate;
            $index = count($heap) - 1;
            while ($index > 0) {
                $parent = intdiv($index - 1, 2);
                if ($compare($heap[$parent], $heap[$index]) >= 0) {
                    break;
                }

                [$heap[$parent], $heap[$index]] = [$heap[$index], $heap[$parent]];
                $index = $parent;
            }

            return;
        }

        if ($maximum < 1 || $compare($candidate, $heap[0]) >= 0) {
            return;
        }

        $heap[0] = $candidate;
        $index = 0;
        $count = count($heap);
        while (true) {
            $left = ($index * 2) + 1;
            if ($left >= $count) {
                break;
            }

            $right = $left + 1;
            $worseChild = $right < $count && $compare($heap[$left], $heap[$right]) < 0 ? $right : $left;
            if ($compare($heap[$index], $heap[$worseChild]) >= 0) {
                break;
            }

            [$heap[$index], $heap[$worseChild]] = [$heap[$worseChild], $heap[$index]];
            $index = $worseChild;
        }
    }

    /** @return list<string> */
    private function candidateColumns(bool $lightweight): array
    {
        if ($lightweight) {
            return [
                'cafes.id', 'cafes.owner_id', 'cafes.name', 'cafes.area', 'cafes.address',
                'cafes.latitude', 'cafes.longitude', 'cafes.rating', 'cafes.wifi_speed',
                'cafes.wifi_rating', 'cafes.coworking', 'cafes.long_table', 'cafes.smoking',
                'cafes.mushola', 'cafes.is_open', 'cafes.note',
            ];
        }

        return [
            'cafes.id', 'cafes.owner_id', 'cafes.name', 'cafes.slug', 'cafes.area', 'cafes.address',
            'cafes.latitude', 'cafes.longitude', 'cafes.maps_url', 'cafes.rating', 'cafes.reviews_count',
            'cafes.wifi_speed', 'cafes.wifi_rating', 'cafes.price_min', 'cafes.price_max', 'cafes.coworking',
            'cafes.long_table', 'cafes.smoking', 'cafes.mushola', 'cafes.is_open', 'cafes.note', 'cafes.image',
            'cafes.profile_media_id',
        ];
    }
}
