<?php

namespace App\Models;

use App\Enums\MediaStatus;
use Database\Factories\MediaAssetVariantFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MediaAssetVariant extends Model
{
    /** @use HasFactory<MediaAssetVariantFactory> */
    use HasFactory;

    use HasUlids;

    protected $fillable = [
        'id',
        'cafe_id',
        'media_asset_id',
        'variant_type',
        'disk',
        'object_key',
        'mime_type',
        'size_bytes',
        'width',
        'height',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'status' => MediaStatus::class,
        ];
    }

    /** @return BelongsTo<MediaAsset, $this> */
    public function mediaAsset(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class);
    }
}
