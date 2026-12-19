<?php

namespace App\Models;

use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use LogicException;

class MediaAsset extends Model
{
    use HasUlids;

    protected $fillable = [
        'id',
        'cafe_id',
        'uploaded_by',
        'purpose',
        'disk',
        'object_key',
        'mime_type',
        'size_bytes',
        'width',
        'height',
        'status',
        'retired_at',
        'replaced_by_id',
    ];

    protected function casts(): array
    {
        return [
            'purpose' => MediaPurpose::class,
            'status' => MediaStatus::class,
            'size_bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'retired_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (MediaAsset $asset): void {
            if ($asset->isDirty([
                'id', 'cafe_id', 'uploaded_by', 'purpose', 'disk', 'object_key',
                'mime_type', 'size_bytes', 'width', 'height',
            ])) {
                throw new LogicException('Media asset identity, ownership, object key, and processed metadata are immutable.');
            }

            if ($asset->isDirty('status')
                && ($asset->getRawOriginal('status') !== MediaStatus::READY->value
                    || $asset->status !== MediaStatus::RETIRED
                    || $asset->retired_at === null)) {
                throw new LogicException('Media assets may transition only from ready to retired.');
            }

            if ($asset->isDirty('status')) {
                $isCurrentCafeProfile = DB::table('cafes')->where('profile_media_id', $asset->getKey())->exists();
                $isCurrentPromotionMedia = DB::table('cafe_promotions')
                    ->where('media_asset_id', $asset->getKey())
                    ->exists();
                $isCurrentMenuImage = DB::table('menu_items')
                    ->where('image_media_id', $asset->getKey())
                    ->exists();

                if ($isCurrentCafeProfile || $isCurrentPromotionMedia || $isCurrentMenuImage) {
                    throw new LogicException('Current media cannot be retired before its reference is replaced.');
                }

                DB::table('media_asset_variants')
                    ->where('media_asset_id', $asset->getKey())
                    ->where('status', MediaStatus::READY->value)
                    ->update(['status' => MediaStatus::RETIRED->value, 'updated_at' => now()]);
            }

            if ($asset->isDirty('replaced_by_id') && $asset->status !== MediaStatus::RETIRED) {
                throw new LogicException('Replacement metadata can only be recorded for retired media.');
            }
        });
    }

    /** @return BelongsTo<Cafe, $this> */
    public function cafe(): BelongsTo
    {
        return $this->belongsTo(Cafe::class);
    }

    /** @return BelongsTo<User, $this> */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** @return BelongsTo<MediaAsset, $this> */
    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by_id');
    }

    /** @return HasMany<MediaAssetVariant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(MediaAssetVariant::class);
    }
}
