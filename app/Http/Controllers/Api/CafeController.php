<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PublicCafeResource;
use App\Models\Cafe;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CafeController extends Controller
{
    /**
     * Display a listing of cafes with coordinates and filters.
     */
    public function index(Request $request): JsonResponse
    {
        $boolean = static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_scalar($value) || filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null) {
                $fail('validation.boolean')->translate();
            }
        };
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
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
            ->where('verification_status', 'approved')->whereNotNull('latitude')->whereNotNull('longitude');

        // Text search
        $search = $validated['q'] ?? null;
        if ($search !== null) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('area', 'like', "%{$search}%")
                    ->orWhere('address', 'like', "%{$search}%");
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

        if (isset($validated['from_lat'], $validated['from_lng'])) {
            $fromLat = (float) $validated['from_lat'];
            $fromLng = (float) $validated['from_lng'];
            $cafes = $cafes->map(function (Cafe $cafe) use ($fromLat, $fromLng) {
                $distance = $cafe->distanceTo($fromLat, $fromLng);
                $cafe->distance = round($distance);
                $cafe->distance_formatted = $distance < 1000
                    ? round($distance).' m'
                    : number_format($distance / 1000, 1).' km';

                return $cafe;
            })->sortBy('distance')->values();

            // Optional radius filter in meters
            if (isset($validated['radius'])) {
                $radiusMeters = (float) $validated['radius'];
                $cafes = $cafes->filter(fn (Cafe $c) => ($c->distance ?? 0) <= $radiusMeters)->values();
            }
        }

        return response()->json([
            'status' => 'success',
            'count' => $cafes->count(),
            'data' => PublicCafeResource::collection($cafes)->resolve($request),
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
