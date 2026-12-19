<?php

namespace App\Services;

use App\Enums\CafePromotionStatus;
use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Models\Cafe;
use App\Models\CafePromotion;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Media\MediaAssetStorage;
use App\Services\Media\MediaUploadFailed;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class CafePromotionMediaService
{
    public function __construct(private readonly MediaAssetStorage $mediaStorage) {}

    public function replace(CafePromotion $promotion, User $owner, UploadedFile $upload): MediaAsset
    {
        Gate::forUser($owner)->authorize('update', $promotion);
        $this->assertDraft($promotion);

        $pending = $this->mediaStorage->store($upload, MediaPurpose::PROMOTION, $promotion->cafe_id);

        try {
            return DB::transaction(function () use ($promotion, $owner, $pending): MediaAsset {
                $lockedOwner = User::query()
                    ->whereKey($owner->getKey())
                    ->where('role', 'owner')
                    ->whereNull('deactivated_at')
                    ->whereNotNull('email_verified_at')
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedCafe = Cafe::query()
                    ->whereKey($promotion->cafe_id)
                    ->where('owner_id', $lockedOwner->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedPromotion = CafePromotion::query()
                    ->where('cafe_id', $lockedCafe->getKey())
                    ->lockForUpdate()
                    ->findOrFail($promotion->getKey());
                Gate::forUser($lockedOwner)->authorize('update', $lockedPromotion);
                $this->assertDraft($lockedPromotion);

                $oldMedia = $this->currentMedia($lockedPromotion, lock: true);
                $asset = MediaAsset::query()->create([
                    'id' => $pending->id,
                    'cafe_id' => $lockedCafe->getKey(),
                    'uploaded_by' => $lockedOwner->getKey(),
                    'purpose' => MediaPurpose::PROMOTION,
                    'disk' => $pending->disk,
                    'object_key' => $pending->objectKey,
                    'mime_type' => $pending->mimeType,
                    'size_bytes' => $pending->sizeBytes,
                    'width' => $pending->width,
                    'height' => $pending->height,
                    'status' => MediaStatus::READY,
                ]);
                $this->mediaStorage->registerVariants($asset, $pending);

                $lockedPromotion->forceFill(['media_asset_id' => $asset->getKey()])->save();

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

            if ($exception instanceof AuthorizationException
                || $exception instanceof ModelNotFoundException
                || $exception instanceof ValidationException) {
                throw $exception;
            }

            Log::warning('Promotion media database replacement failed.', [
                'promotion_id' => $promotion->getKey(),
                'cafe_id' => $promotion->cafe_id,
                'media_id' => $pending->id,
                'exception' => $exception::class,
            ]);

            throw new MediaUploadFailed('Gambar promosi belum dapat disimpan. Gambar sebelumnya tetap digunakan.', previous: $exception);
        }
    }

    public function remove(CafePromotion $promotion, User $owner): void
    {
        Gate::forUser($owner)->authorize('update', $promotion);

        DB::transaction(function () use ($promotion, $owner): void {
            $lockedOwner = User::query()
                ->whereKey($owner->getKey())
                ->where('role', 'owner')
                ->whereNull('deactivated_at')
                ->whereNotNull('email_verified_at')
                ->lockForUpdate()
                ->firstOrFail();

            $lockedCafe = Cafe::query()
                ->whereKey($promotion->cafe_id)
                ->where('owner_id', $lockedOwner->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $lockedPromotion = CafePromotion::query()
                ->where('cafe_id', $lockedCafe->getKey())
                ->lockForUpdate()
                ->findOrFail($promotion->getKey());
            Gate::forUser($lockedOwner)->authorize('update', $lockedPromotion);
            $this->assertDraft($lockedPromotion);

            if ($lockedPromotion->media_asset_id === null) {
                return;
            }

            $oldMedia = $this->currentMedia($lockedPromotion, lock: true);
            $lockedPromotion->forceFill(['media_asset_id' => null])->save();
            $oldMedia->forceFill([
                'status' => MediaStatus::RETIRED,
                'retired_at' => now(),
            ])->save();
        }, attempts: 3);
    }

    private function currentMedia(CafePromotion $promotion, bool $lock): ?MediaAsset
    {
        if ($promotion->media_asset_id === null) {
            return null;
        }

        $query = MediaAsset::query()
            ->whereKey($promotion->media_asset_id)
            ->where('cafe_id', $promotion->cafe_id)
            ->where('purpose', MediaPurpose::PROMOTION->value)
            ->where('status', MediaStatus::READY->value);

        $asset = $lock ? $query->lockForUpdate()->first() : $query->first();
        if (! $asset instanceof MediaAsset) {
            throw ValidationException::withMessages([
                'image' => 'Gambar promosi tersimpan tidak dapat diverifikasi. Hubungi dukungan sebelum mengubahnya.',
            ]);
        }

        return $asset;
    }

    private function assertDraft(CafePromotion $promotion): void
    {
        if ($promotion->status !== CafePromotionStatus::DRAFT) {
            throw ValidationException::withMessages([
                'image' => 'Gambar hanya dapat dikelola selama promosi masih berupa draft.',
            ]);
        }
    }
}
