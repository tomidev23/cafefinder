<?php

namespace App\Http\Controllers\Api;

use App\Enums\SubscriptionFeatureCode;
use App\Http\Controllers\Controller;
use App\Http\Resources\PublicCafeResource;
use App\Models\Cafe;
use App\Services\Cafe\PublicCafeSearchService;
use App\Services\SubscriptionEntitlementService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CafeController extends Controller
{
    /**
     * Display a listing of cafes with coordinates and filters.
     */
    public function index(Request $request, SubscriptionEntitlementService $entitlements): JsonResponse
    {
        $boolean = static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_scalar($value) || filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null) {
                $fail('validation.boolean')->translate();
            }
        };
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:80'],
            'sort' => ['nullable', 'string', 'in:relevance,distance,rating,name'],
            'wifi' => ['sometimes', 'required', $boolean],
            'coworking' => ['sometimes', 'required', $boolean],
            'long_table' => ['sometimes', 'required', $boolean],
            'smoking' => ['sometimes', 'required', $boolean],
            'mushola' => ['sometimes', 'required', $boolean],
            'from_lat' => ['bail', 'required_with:from_lng,radius', 'numeric', 'between:-90,90'],
            'from_lng' => ['bail', 'required_with:from_lat,radius', 'numeric', 'between:-180,180'],
            'radius' => ['bail', 'sometimes', 'required', 'numeric', 'between:0,20100000'],
        ]);
        $query = Cafe::query()->whereNull('archived_at')->whereNull('suspended_at')
            ->where('verification_status', 'approved')->whereNotNull('latitude')->whereNotNull('longitude')
            ->with('owner:id,deactivated_at,email_verified_at');

        // Text search
        $search = $validated['q'] ?? null;
        if ($search !== null) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('area', 'like', "%{$search}%")
                    ->orWhere('address', 'like', "%{$search}%");
            });
        }

        if (isset($validated['category'])) {
            $query->whereExists(function ($categoryQuery) use ($validated): void {
                $categoryQuery->selectRaw('1')
                    ->from('menu_items')
                    ->join('menu_categories', 'menu_categories.id', '=', 'menu_items.category_id')
                    ->whereColumn('menu_items.cafe_id', 'cafes.id')
                    ->whereColumn('menu_categories.cafe_id', 'menu_items.cafe_id')
                    ->whereNull('menu_items.archived_at')
                    ->where('menu_categories.name', $validated['category']);
            });
        }

        // Feature filters
        if ($request->boolean('wifi')) {
            $query->where(function ($q) {
                $q->where('wifi_rating', '>=', 4)
                    ->orWhere('wifi_speed', '>=', 100);
            });
        }

        if ($request->boolean('coworking')) {
            $query->where('coworking', true);
        }

        if ($request->boolean('long_table')) {
            $query->where('long_table', true);
        }

        if ($request->boolean('smoking')) {
            $query->where('smoking', true);
        }

        if ($request->boolean('mushola')) {
            $query->where('mushola', true);
        }

        $cafes = $query->get();

        if (($validated['sort'] ?? null) === 'distance'
            && (! isset($validated['from_lat']) || ! isset($validated['from_lng']))) {
            abort(422, 'Koordinat diperlukan untuk mengurutkan berdasarkan jarak.');
        }

        if (($validated['sort'] ?? null) === 'relevance' && empty($validated['q'])) {
            abort(422, 'Kata pencarian diperlukan untuk mengurutkan berdasarkan relevansi.');
        }

        if (isset($validated['from_lat'], $validated['from_lng'])) {
            $fromLat = (float) $validated['from_lat'];
            $fromLng = (float) $validated['from_lng'];
            $cafes = $cafes->map(function (Cafe $cafe) use ($fromLat, $fromLng) {
                $distance = $cafe->distanceTo($fromLat, $fromLng);
                $cafe->setAttribute('_distance_raw', $distance);
                $cafe->distance = round($distance);
                $cafe->distance_formatted = $distance < 1000
                    ? round($distance).' m'
                    : number_format($distance / 1000, 1).' km';

                return $cafe;
            })->values();

            // Optional radius filter in meters
            if (isset($validated['radius'])) {
                $radiusMeters = (float) $validated['radius'];
                $cafes = $cafes->filter(fn (Cafe $c) => ($c->distance ?? 0) <= $radiusMeters)->values();
            }
        }

        $sort = $validated['sort'] ?? null;
        if ($sort === 'distance') {
            $cafes = $cafes->sort(fn (Cafe $first, Cafe $second): int => ($first->getAttribute('_distance_raw') <=> $second->getAttribute('_distance_raw')) ?: ($first->id <=> $second->id)
            )->values();
        } elseif (isset($validated['from_lat'], $validated['from_lng']) && $sort === null && $search === null) {
            $priority = $entitlements->forCafes($cafes->pluck('id')->map(fn ($id): int => (int) $id)->all());
            $cafes = $cafes->sort(function (Cafe $first, Cafe $second) use ($priority): int {
                $distanceOrder = $first->getAttribute('_distance_raw') <=> $second->getAttribute('_distance_raw');
                if ($distanceOrder !== 0) {
                    return $distanceOrder;
                }

                $firstHasPriority = $first->owner_id !== null && $first->owner?->deactivated_at === null
                    && $first->owner?->email_verified_at !== null && $first->is_open
                    && (bool) ($priority->get((int) $first->id)['features'][SubscriptionFeatureCode::SEARCH_PRIORITY->value] ?? false);
                $secondHasPriority = $second->owner_id !== null && $second->owner?->deactivated_at === null
                    && $second->owner?->email_verified_at !== null && $second->is_open
                    && (bool) ($priority->get((int) $second->id)['features'][SubscriptionFeatureCode::SEARCH_PRIORITY->value] ?? false);

                return ($secondHasPriority <=> $firstHasPriority) ?: ($first->id <=> $second->id);
            })->values();
        } elseif ($sort === 'relevance' || ($sort === null && $search !== null)) {
            $priority = $entitlements->forCafes($cafes->pluck('id')->map(fn ($id): int => (int) $id)->all());
            $normalizedSearch = mb_strtolower((string) $search);
            $hasLocation = isset($validated['from_lat'], $validated['from_lng']);
            $cafes = $cafes->sort(function (Cafe $first, Cafe $second) use ($normalizedSearch, $priority, $hasLocation): int {
                $relevance = fn (Cafe $cafe): int => match (true) {
                    mb_strtolower((string) $cafe->name) === $normalizedSearch => 0,
                    str_starts_with(mb_strtolower((string) $cafe->name), $normalizedSearch) => 1,
                    str_contains(mb_strtolower((string) $cafe->name), $normalizedSearch) => 2,
                    default => 3,
                };
                $relevanceOrder = $relevance($first) <=> $relevance($second);
                if ($relevanceOrder !== 0) {
                    return $relevanceOrder;
                }

                $firstHasPriority = $first->owner_id !== null && $first->owner?->deactivated_at === null
                    && $first->owner?->email_verified_at !== null && $first->is_open
                    && (bool) ($priority->get((int) $first->id)['features'][SubscriptionFeatureCode::SEARCH_PRIORITY->value] ?? false);
                $secondHasPriority = $second->owner_id !== null && $second->owner?->deactivated_at === null
                    && $second->owner?->email_verified_at !== null && $second->is_open
                    && (bool) ($priority->get((int) $second->id)['features'][SubscriptionFeatureCode::SEARCH_PRIORITY->value] ?? false);

                $priorityOrder = $secondHasPriority <=> $firstHasPriority;
                if ($priorityOrder !== 0) {
                    return $priorityOrder;
                }

                $distanceOrder = $hasLocation
                    ? ($first->getAttribute('_distance_raw') <=> $second->getAttribute('_distance_raw'))
                    : 0;

                return $distanceOrder ?: ($first->id <=> $second->id);
            })->values();
        } elseif ($sort === 'rating') {
            $cafes = $cafes->sort(fn (Cafe $first, Cafe $second): int => (($second->rating ?? 0) <=> ($first->rating ?? 0)) ?: ($first->id <=> $second->id)
            )->values();
        } elseif ($sort === 'name') {
            $cafes = $cafes->sort(fn (Cafe $first, Cafe $second): int => strcasecmp((string) $first->name, (string) $second->name) ?: ($first->id <=> $second->id)
            )->values();
        }

        $cafes->each(fn (Cafe $cafe) => $cafe->offsetUnset('_distance_raw'));

        return response()->json([
            'status' => 'success',
            'count' => $cafes->count(),
            'data' => PublicCafeResource::collection($cafes)->resolve($request),
        ]);
    }

    /**
     * Return a bounded, server-filtered page of public cafes.
     */
    public function indexV2(Request $request, PublicCafeSearchService $search): JsonResponse
    {
        $boolean = static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_scalar($value) || filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null) {
                $fail('validation.boolean')->translate();
            }
        };

        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:10001'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'q' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:80'],
            'sort' => ['nullable', 'string', 'in:relevance,distance,rating,name'],
            'search_context' => ['sometimes', 'string', 'in:api,hero,map'],
            'intent' => ['sometimes', 'string', 'in:wfh,meeting,hangout,takeaway'],
            'area_group' => ['sometimes', 'string', 'in:batam,batam-center,nagoya-penuin,tiban-sekupang,bengkong-pasir-putih,batu-aji-tembesi,sungai-panas,lainnya'],
            'wifi' => ['sometimes', 'required', $boolean],
            'coworking' => ['sometimes', 'required', $boolean],
            'long_table' => ['sometimes', 'required', $boolean],
            'smoking' => ['sometimes', 'required', $boolean],
            'mushola' => ['sometimes', 'required', $boolean],
            'open_now' => ['sometimes', 'required', $boolean],
            'available_table' => ['sometimes', 'required', $boolean],
            'from_lat' => ['bail', 'required_with:from_lng,radius', 'numeric', 'between:-90,90'],
            'from_lng' => ['bail', 'required_with:from_lat,radius', 'numeric', 'between:-180,180'],
            'radius' => ['bail', 'sometimes', 'required', 'numeric', 'between:0,20100000'],
        ]);
        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? 20);
        if (($page - 1) * $perPage > 10_000) {
            throw ValidationException::withMessages([
                'page' => ['Parameter halaman berada di luar batas operasional.'],
            ]);
        }

        if (($validated['sort'] ?? null) === 'distance'
            && (! isset($validated['from_lat']) || ! isset($validated['from_lng']))) {
            throw ValidationException::withMessages([
                'sort' => ['Koordinat diperlukan untuk mengurutkan berdasarkan jarak.'],
            ]);
        }

        if (($validated['sort'] ?? null) === 'relevance'
            && (! array_key_exists('q', $validated) || $validated['q'] === null || $validated['q'] === '')) {
            throw ValidationException::withMessages([
                'sort' => ['Kata pencarian diperlukan untuk mengurutkan berdasarkan relevansi.'],
            ]);
        }

        $result = $search->search($validated);

        $data = PublicCafeResource::collection($result['cafes'])->resolve($request);

        foreach ($result['cafes']->values() as $index => $cafe) {
            $ownerIsEligible = $cafe->owner_id !== null
                && $cafe->getAttribute('_public_owner_deactivated_at') === null;
            $data[$index]['canOrderNow'] = $ownerIsEligible && (bool) $cafe->is_open;
            $data[$index]['canReserve'] = $ownerIsEligible;
        }

        $response = response()->json([
            'status' => 'success',
            'count' => $result['cafes']->count(),
            'data' => $data,
            'pagination' => [
                'current_page' => $result['current_page'],
                'per_page' => $result['per_page'],
                'has_more' => $result['has_more'],
            ],
        ]);

        return $response;
    }

    /**
     * Return at most 200 eligible cafe markers inside a validated map viewport.
     */
    public function viewportV2(Request $request, PublicCafeSearchService $search): JsonResponse
    {
        $boolean = static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_scalar($value) || filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null) {
                $fail('validation.boolean')->translate();
            }
        };

        $validated = $request->validate([
            'north' => ['required', 'numeric', 'between:-90,90'],
            'south' => ['required', 'numeric', 'between:-90,90'],
            'east' => ['required', 'numeric', 'between:-180,180'],
            'west' => ['required', 'numeric', 'between:-180,180'],
            'zoom' => ['sometimes', 'integer', 'between:0,22'],
            'selected_id' => ['sometimes', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:80'],
            'wifi' => ['sometimes', 'required', $boolean],
            'coworking' => ['sometimes', 'required', $boolean],
            'long_table' => ['sometimes', 'required', $boolean],
            'smoking' => ['sometimes', 'required', $boolean],
            'mushola' => ['sometimes', 'required', $boolean],
            'open_now' => ['sometimes', 'required', $boolean],
            'available_table' => ['sometimes', 'required', $boolean],
        ]);

        if ((float) $validated['south'] >= (float) $validated['north']) {
            throw ValidationException::withMessages([
                'south' => ['Batas latitude viewport tidak valid.'],
            ]);
        }

        $result = $search->viewport(
            [
                'north' => $validated['north'],
                'south' => $validated['south'],
                'east' => $validated['east'],
                'west' => $validated['west'],
            ],
            $validated,
        );

        return response()->json([
            'status' => 'success',
            'count' => $result['cafes']->count(),
            'data' => $result['cafes'],
            'limited' => $result['limited'],
            'limit' => $result['limit'],
        ]);
    }

    /**
     * Display a specific cafe.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $cafe = Cafe::query()->whereNull('archived_at')->whereNull('suspended_at')
            ->where('verification_status', 'approved')->findOrFail($id);

        return response()->json([
            'status' => 'success',
            'data' => PublicCafeResource::make($cafe)->resolve($request),
        ]);
    }
}
