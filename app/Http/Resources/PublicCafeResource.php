<?php

namespace App\Http\Resources;

use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Models\Cafe;
use App\Models\MediaAsset;
use App\Services\Media\MediaVariantProjection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PublicCafeResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Cafe $cafe */
        $cafe = $this->resource;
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

        return [
            ...$cafe->only([
                'id', 'name', 'slug', 'area', 'address', 'latitude', 'longitude',
                'lat', 'lng', 'maps_url', 'rating', 'reviews_count', 'wifi_speed',
                'wifi_rating', 'wifi', 'price_min', 'price_max', 'coworking',
                'long_table', 'smoking', 'mushola', 'is_open', 'note', 'image',
            ]),
            'image_srcset' => $isManagedProfile
                ? app(MediaVariantProjection::class)->srcSet(
                    'media.cafe-profile.show',
                    ['cafe' => $cafe->getKey(), 'mediaAsset' => $profileMedia->getKey()],
                    MediaPurpose::CAFE_PROFILE,
                    (int) $profileMedia->width,
                    $variantRows,
                )
                : null,
            'image_width' => $isManagedProfile ? (int) $profileMedia->width : null,
            'image_height' => $isManagedProfile ? (int) $profileMedia->height : null,
            'rating' => $cafe->reviews_count > 0 ? $cafe->rating : null,
            'distance' => $this->whenHas('distance'),
            'distance_formatted' => $this->whenHas('distance_formatted'),
        ];
    }
}
