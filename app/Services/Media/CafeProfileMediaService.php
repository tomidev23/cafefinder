<?php

namespace App\Services\Media;

use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Models\Cafe;
use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CafeProfileMediaService
{
    public function __construct(private readonly MediaAssetStorage $mediaStorage) {}

    public function replace(Cafe $cafe, User $owner, UploadedFile $upload): MediaAsset
    {
        $pending = $this->mediaStorage->store($upload, MediaPurpose::CAFE_PROFILE, $cafe->getKey());

        try {
            return DB::transaction(function () use ($cafe, $owner, $pending): MediaAsset {
                $lockedOwner = User::query()
                    ->whereKey($owner->getKey())
                    ->where('role', 'owner')
                    ->whereNull('deactivated_at')
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedCafe = Cafe::query()
                    ->whereKey($cafe->getKey())
                    ->where('owner_id', $lockedOwner->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $oldMedia = $lockedCafe->profile_media_id === null
                    ? null
                    : MediaAsset::query()
                        ->whereKey($lockedCafe->profile_media_id)
                        ->where('cafe_id', $lockedCafe->getKey())
                        ->where('purpose', MediaPurpose::CAFE_PROFILE->value)
                        ->where('status', MediaStatus::READY->value)
                        ->lockForUpdate()
                        ->first();

                $asset = MediaAsset::query()->create([
                    'id' => $pending->id,
                    'cafe_id' => $lockedCafe->getKey(),
                    'uploaded_by' => $lockedOwner->getKey(),
                    'purpose' => MediaPurpose::CAFE_PROFILE,
                    'disk' => $pending->disk,
                    'object_key' => $pending->objectKey,
                    'mime_type' => $pending->mimeType,
                    'size_bytes' => $pending->sizeBytes,
                    'width' => $pending->width,
                    'height' => $pending->height,
                    'status' => MediaStatus::READY,
                ]);
                $this->mediaStorage->registerVariants($asset, $pending);

                $lockedCafe->forceFill([
                    'profile_media_id' => $asset->getKey(),
                    'image' => route('media.cafe-profile.show', [
                        'cafe' => $lockedCafe->getKey(),
                        'mediaAsset' => $asset->getKey(),
                    ], absolute: false),
                ])->save();

                if ($oldMedia instanceof MediaAsset) {
                    $oldMedia->forceFill([
                        'status' => MediaStatus::RETIRED,
                        'retired_at' => now(),
                        'replaced_by_id' => $asset->getKey(),
                    ])->save();
                }

                return $asset;
            }, attempts: 3);
        } catch (Throwable $exception) {
            $this->mediaStorage->discardIfUnreferenced($pending);

            Log::warning('Cafe profile media database replacement failed.', [
                'cafe_id' => $cafe->getKey(),
                'media_id' => $pending->id,
                'exception' => $exception::class,
            ]);

            throw new MediaUploadFailed('Foto kafe belum dapat disimpan. Foto sebelumnya tetap digunakan.', previous: $exception);
        }
    }
}
