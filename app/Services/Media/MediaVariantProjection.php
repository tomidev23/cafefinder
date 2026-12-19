<?php

namespace App\Services\Media;

use App\Enums\MediaPurpose;
use Illuminate\Support\Facades\DB;

class MediaVariantProjection
{
    /** @param iterable<int, string|null> $mediaAssetIds
     * @return array<string, list<array{type: string, width: int, height: int}>>
     */
    public function variantsFor(iterable $mediaAssetIds): array
    {
        $ids = collect($mediaAssetIds)->filter(fn ($id): bool => is_string($id) && $id !== '')->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $allowedByPurpose = [];
        foreach (MediaPurpose::cases() as $purpose) {
            $allowedByPurpose[$purpose->value] = array_keys((array) config('media.'.$purpose->configurationKey().'.variants', []));
        }

        return DB::table('media_asset_variants as variants')
            ->join('media_assets', function ($join): void {
                $join->on('media_assets.id', '=', 'variants.media_asset_id')
                    ->on('media_assets.cafe_id', '=', 'variants.cafe_id')
                    ->where('media_assets.status', 'ready');
            })
            ->whereIn('variants.media_asset_id', $ids)
            ->where('variants.status', 'ready')
            ->orderBy('variants.variant_type')
            ->get([
                'variants.media_asset_id',
                'media_assets.purpose',
                'variants.variant_type',
                'variants.width',
                'variants.height',
            ])
            ->filter(fn (object $variant): bool => in_array(
                $variant->variant_type,
                $allowedByPurpose[$variant->purpose] ?? [],
                true,
            ))
            ->groupBy('media_asset_id')
            ->map(fn ($variants): array => $variants->map(fn (object $variant): array => [
                'type' => $variant->variant_type,
                'width' => (int) $variant->width,
                'height' => (int) $variant->height,
            ])->values()->all())
            ->all();
    }

    /** @param list<array{type: string, width: int, height: int}> $variants */
    public function srcSet(
        string $routeName,
        array $routeParameters,
        MediaPurpose $purpose,
        int $primaryWidth,
        array $variants,
    ): ?string {
        if ($primaryWidth < 1) {
            return null;
        }

        $allowedTypes = array_keys((array) config('media.'.$purpose->configurationKey().'.variants', []));
        $sources = [];
        $widths = [];

        foreach ($variants as $variant) {
            if (! in_array($variant['type'], $allowedTypes, true)
                || $variant['width'] < 1
                || $variant['width'] >= $primaryWidth
                || isset($widths[$variant['width']])) {
                continue;
            }

            $sources[] = route($routeName, [...$routeParameters, 'variant' => $variant['type']], absolute: false)
                .' '.$variant['width'].'w';
            $widths[$variant['width']] = true;
        }

        $primaryUrl = route($routeName, [...$routeParameters, 'variant' => null], absolute: false);
        $sources[] = $primaryUrl.' '.$primaryWidth.'w';

        return implode(', ', $sources);
    }
}
