<?php

namespace App\Services\Cafe;

use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Models\Cafe;
use App\Models\MediaAsset;
use App\Services\Media\MediaVariantProjection;

class CafeCardPresenter
{
    public function __construct(private readonly MediaVariantProjection $mediaVariants) {}

    /** @return array<string, mixed> */
    public function present(Cafe $cafe): array
    {
        $profileMedia = $cafe->relationLoaded('profileMedia') ? $cafe->profileMedia : null;
        $isManagedProfile = $profileMedia instanceof MediaAsset
            && (int) $profileMedia->cafe_id === (int) $cafe->getKey()
            && $profileMedia->purpose === MediaPurpose::CAFE_PROFILE
            && $profileMedia->status === MediaStatus::READY;
        $variantRows = $isManagedProfile && $profileMedia->relationLoaded('variants')
            ? $profileMedia->variants->map(fn ($variant): array => [
                'type' => $variant->variant_type,
                'width' => (int) $variant->width,
                'height' => (int) $variant->height,
            ])->all()
            : [];
        $imageSrcSet = $isManagedProfile
            ? $this->mediaVariants->srcSet(
                'media.cafe-profile.show',
                ['cafe' => $cafe->getKey(), 'mediaAsset' => $profileMedia->getKey()],
                MediaPurpose::CAFE_PROFILE,
                (int) $profileMedia->width,
                $variantRows,
            )
            : null;
        $priceRange = null;

        if ($cafe->price_min !== null && $cafe->price_max !== null && $cafe->price_max > 0) {
            $minK = (int) round($cafe->price_min / 1000);
            $maxK = (int) round($cafe->price_max / 1000);
            $priceRange = $minK === $maxK ? "Rp {$minK}k" : "Rp {$minK}k–{$maxK}k";
        } elseif ($cafe->price_min !== null && $cafe->price_min > 0) {
            $priceRange = 'Rp '.(int) round($cafe->price_min / 1000).'k+';
        }

        $tags = array_values(array_filter([
            $cafe->coworking ? 'WFH Friendly' : null,
            ($cafe->wifi_speed >= 100 || $cafe->wifi >= 4) ? 'WiFi Cepat' : null,
            $cafe->long_table ? 'Long Table' : null,
            $cafe->mushola ? 'Ada Mushola' : null,
            $cafe->smoking ? 'Smoking Area' : null,
        ]));

        return [
            'id' => $cafe->id,
            'hasActiveOwner' => $cafe->owner_id !== null && $cafe->owner?->deactivated_at === null,
            'slug' => $cafe->slug,
            'name' => $cafe->name,
            'area' => $cafe->area,
            'address' => $cafe->address,
            'rating' => $cafe->reviews_count > 0 ? $cafe->rating : null,
            'reviewsCount' => $cafe->reviews_count,
            'wifi' => $cafe->wifi,
            'wifi_speed' => $cafe->wifi_speed,
            'price_min' => $cafe->price_min,
            'price_max' => $cafe->price_max,
            'price' => $priceRange,
            'price_range' => $priceRange,
            'image' => $cafe->image,
            'image_url' => $cafe->image,
            'image_srcset' => $imageSrcSet,
            'image_width' => $isManagedProfile ? (int) $profileMedia->width : null,
            'image_height' => $isManagedProfile ? (int) $profileMedia->height : null,
            'lat' => $cafe->lat,
            'lng' => $cafe->lng,
            'maps_url' => $cafe->maps_url,
            'is_open' => $cafe->is_open,
            'supports_online_order' => (bool) ($cafe->is_open ?? true),
            'note' => $cafe->note,
            'desc' => $cafe->note,
            'tags' => $tags,
            'coworking' => $cafe->coworking,
            'long_table' => $cafe->long_table,
            'smoking' => $cafe->smoking,
            'mushola' => $cafe->mushola,
        ];
    }
}
