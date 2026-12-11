<?php

namespace App\Http\Resources;

use App\Models\Cafe;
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

        return [
            ...$cafe->only([
                'id', 'name', 'slug', 'area', 'address', 'latitude', 'longitude',
                'lat', 'lng', 'maps_url', 'rating', 'reviews_count', 'wifi_speed',
                'wifi_rating', 'wifi', 'price_min', 'price_max', 'coworking',
                'long_table', 'smoking', 'mushola', 'is_open', 'note', 'image',
            ]),
            'rating' => $cafe->reviews_count > 0 ? $cafe->rating : null,
            'distance' => $this->whenHas('distance'),
            'distance_formatted' => $this->whenHas('distance_formatted'),
        ];
    }
}
