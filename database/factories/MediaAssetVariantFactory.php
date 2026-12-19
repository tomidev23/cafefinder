<?php

namespace Database\Factories;

use App\Enums\MediaStatus;
use App\Models\MediaAsset;
use App\Models\MediaAssetVariant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<MediaAssetVariant>
 */
class MediaAssetVariantFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'id' => (string) Str::ulid(),
            'cafe_id' => 1,
            'media_asset_id' => (string) Str::ulid(),
            'variant_type' => 'thumbnail',
            'disk' => 'media',
            'object_key' => 'cafes/1/menus/'.(string) Str::ulid().'/thumbnail.webp',
            'mime_type' => 'image/webp',
            'size_bytes' => 1024,
            'width' => 320,
            'height' => 240,
            'status' => MediaStatus::READY,
        ];
    }

    public function forAsset(MediaAsset $asset): static
    {
        return $this->state(fn (): array => [
            'cafe_id' => $asset->cafe_id,
            'media_asset_id' => $asset->getKey(),
        ]);
    }
}
