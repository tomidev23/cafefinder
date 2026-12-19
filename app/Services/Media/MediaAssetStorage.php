<?php

namespace App\Services\Media;

use App\Enums\MediaPurpose;
use App\Models\MediaAsset;
use App\Models\MediaAssetVariant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class MediaAssetStorage
{
    public function __construct(
        private readonly ImageInspector $inspector,
        private readonly NativeGdImageProcessor $processor,
    ) {}

    public function store(UploadedFile $upload, MediaPurpose $purpose, int|string $cafeId): PendingMediaObject
    {
        $mediaDiskName = (string) config('media.disk');
        $stagingDiskName = (string) config('media.staging_disk');
        $this->assertPrivateDiskConfiguration($mediaDiskName, $stagingDiskName);

        $inspection = $this->inspector->inspect($upload, $purpose);
        $limits = (array) config('media.'.$purpose->configurationKey());
        $processed = $this->processor->processWithVariants(
            $upload,
            $inspection,
            $purpose,
            (array) ($limits['variants'] ?? []),
        );
        $primary = $processed->primary;
        $mediaId = (string) Str::ulid();
        $stagingOperationId = (string) Str::ulid();
        foreach ($processed->failedVariants as $variantType => $exceptionClass) {
            Log::warning('Responsive media variant was omitted after an image processing failure.', [
                'cafe_id' => $cafeId,
                'media_id' => $mediaId,
                'purpose' => $purpose->value,
                'variant_type' => $variantType,
                'exception' => $exceptionClass,
            ]);
        }
        $objectKey = "cafes/{$cafeId}/{$purpose->objectDirectory()}/{$mediaId}.webp";
        $stagingDisk = null;
        $mediaDisk = null;
        $stagingLease = null;
        $storedObjectKeys = [];

        try {
            $stagingDisk = Storage::disk($stagingDiskName);
            $mediaDisk = Storage::disk($mediaDiskName);
            $stagingLease = MediaStagingLease::acquire($stagingOperationId);
            $storedBytes = $this->storeProcessedObject($primary, $stagingOperationId, $mediaId, $cafeId, 'primary', $objectKey, $stagingDisk, $mediaDisk);
            $storedObjectKeys[] = $objectKey;
            $pendingVariants = [];
            unset($primary);

            foreach ($processed->variants as $variantType => $variantImage) {
                $variantId = (string) Str::ulid();
                $variantObjectKey = "cafes/{$cafeId}/{$purpose->objectDirectory()}/{$mediaId}/{$variantType}.webp";

                try {
                    $variantSize = $this->storeProcessedObject(
                        $variantImage,
                        $stagingOperationId,
                        $mediaId,
                        $cafeId,
                        $variantType,
                        $variantObjectKey,
                        $stagingDisk,
                        $mediaDisk,
                    );
                    $storedObjectKeys[] = $variantObjectKey;
                    $pendingVariants[] = new PendingMediaVariant(
                        id: $variantId,
                        variantType: $variantType,
                        objectKey: $variantObjectKey,
                        mimeType: $variantImage->mimeType,
                        sizeBytes: $variantSize,
                        width: $variantImage->width,
                        height: $variantImage->height,
                    );
                } catch (Throwable $exception) {
                    Log::warning('Responsive media variant was omitted after a storage failure.', [
                        'cafe_id' => $cafeId,
                        'media_id' => $mediaId,
                        'variant_type' => $variantType,
                        'exception' => $exception::class,
                    ]);
                    $this->deleteUnregisteredObject($mediaDisk, $variantObjectKey, $cafeId, $mediaId);
                }
            }

            return new PendingMediaObject(
                id: $mediaId,
                cafeId: $cafeId,
                disk: $mediaDiskName,
                objectKey: $objectKey,
                mimeType: $processed->primary->mimeType,
                sizeBytes: $storedBytes,
                width: $processed->primary->width,
                height: $processed->primary->height,
                variants: $pendingVariants,
            );
        } catch (Throwable $exception) {
            if (is_object($mediaDisk)) {
                foreach ($storedObjectKeys as $storedObjectKey) {
                    $this->discardStoredObjectIfUnreferenced($mediaId, $cafeId, $mediaDiskName, $storedObjectKey, $mediaDisk);
                }
            }

            if ($exception instanceof MediaUploadFailed) {
                throw $exception;
            }

            Log::warning('Processed media storage operation failed.', [
                'cafe_id' => $cafeId,
                'media_id' => $mediaId,
                'purpose' => $purpose->value,
                'exception' => $exception::class,
            ]);

            throw new MediaUploadFailed('Gambar belum dapat disimpan. Silakan coba lagi.', previous: $exception);
        } finally {
            $stagingLease?->release(removeLockFile: true);
            unset($stagingDisk, $mediaDisk);
        }
    }

    public function registerVariants(MediaAsset $asset, PendingMediaObject $pending): void
    {
        foreach ($pending->variants as $variant) {
            MediaAssetVariant::query()->create([
                'id' => $variant->id,
                'cafe_id' => $asset->cafe_id,
                'media_asset_id' => $asset->getKey(),
                'variant_type' => $variant->variantType,
                'disk' => $pending->disk,
                'object_key' => $variant->objectKey,
                'mime_type' => $variant->mimeType,
                'size_bytes' => $variant->sizeBytes,
                'width' => $variant->width,
                'height' => $variant->height,
                'status' => 'ready',
            ]);
        }
    }

    private function storeProcessedObject(
        ProcessedImage $processed,
        string $stagingId,
        string $mediaId,
        int|string $cafeId,
        string $variantType,
        string $objectKey,
        object $stagingDisk,
        object $mediaDisk,
    ): int {
        $stagingKey = "processed/{$stagingId}-{$variantType}.webp";

        try {
            if (! $stagingDisk->put($stagingKey, $processed->bytes)) {
                throw new MediaUploadFailed('Temporary media staging write failed.');
            }

            $stream = $stagingDisk->readStream($stagingKey);
            if (! is_resource($stream)) {
                throw new MediaUploadFailed('Temporary media staging could not be read.');
            }

            try {
                $written = $mediaDisk->writeStream($objectKey, $stream, ['visibility' => 'private']);
            } finally {
                fclose($stream);
            }

            if (! $written || ! $mediaDisk->exists($objectKey)) {
                throw new MediaUploadFailed('Processed media storage write could not be verified.');
            }

            $storedBytes = $mediaDisk->size($objectKey);
            if (! is_int($storedBytes) || $storedBytes < 1) {
                throw new MediaUploadFailed('Processed media storage size could not be verified.');
            }

            return $storedBytes;
        } catch (Throwable $exception) {
            $this->deleteUnregisteredObject($mediaDisk, $objectKey, $cafeId, $mediaId);

            throw $exception;
        } finally {
            $this->deleteStagingFile($stagingDisk, $stagingKey);
        }
    }

    private function deleteUnregisteredObject(object $mediaDisk, string $objectKey, int|string $cafeId, string $mediaId): void
    {
        try {
            $hasRegisteredAsset = DB::table('media_assets')
                ->where('id', $mediaId)
                ->where('cafe_id', $cafeId)
                ->exists();
            if (! $hasRegisteredAsset && $mediaDisk->exists($objectKey) && ! $mediaDisk->delete($objectKey)) {
                throw new MediaUploadFailed('Unregistered variant compensation failed.');
            }
        } catch (Throwable $exception) {
            Log::warning('An unregistered responsive media object could not be compensated.', [
                'cafe_id' => $cafeId,
                'media_id' => $mediaId,
                'object_key_hash' => hash('sha256', $objectKey),
                'exception' => $exception::class,
            ]);
        }
    }

    public function discardIfUnreferenced(PendingMediaObject $pending): void
    {
        try {
            $disk = Storage::disk($pending->disk);
            foreach ([$pending->objectKey, ...array_map(fn (PendingMediaVariant $variant): string => $variant->objectKey, $pending->variants)] as $objectKey) {
                $this->discardStoredObjectIfUnreferenced($pending->id, $pending->cafeId, $pending->disk, $objectKey, $disk);
            }
        } catch (Throwable $exception) {
            Log::warning('Unreferenced media compensation was deferred because storage was unavailable.', [
                'cafe_id' => $pending->cafeId,
                'media_id' => $pending->id,
                'exception' => $exception::class,
            ]);
        }
    }

    private function discardStoredObjectIfUnreferenced(
        string $mediaId,
        int|string $cafeId,
        string $diskName,
        string $objectKey,
        object $mediaDisk,
    ): void {
        try {
            $isReferenced = DB::table('media_assets')
                ->where('id', $mediaId)
                ->where('cafe_id', $cafeId)
                ->exists();
        } catch (Throwable $exception) {
            Log::warning('Media compensation deferred because registry state is unavailable.', [
                'cafe_id' => $cafeId,
                'media_id' => $mediaId,
                'exception' => $exception::class,
            ]);

            return;
        }

        if ($isReferenced) {
            return;
        }

        try {
            if ($mediaDisk->exists($objectKey) && ! $mediaDisk->delete($objectKey)) {
                throw new MediaUploadFailed('Unreferenced object compensation failed.');
            }
        } catch (Throwable $exception) {
            Log::warning('An unreferenced media object could not be compensated.', [
                'cafe_id' => $cafeId,
                'media_id' => $mediaId,
                'exception' => $exception::class,
            ]);
        }
    }

    private function deleteStagingFile(object $stagingDisk, string $stagingKey): void
    {
        try {
            if ($stagingDisk->exists($stagingKey)) {
                $stagingDisk->delete($stagingKey);
            }
        } catch (Throwable $exception) {
            Log::warning('Private media staging file cleanup failed.', [
                'staging_key_hash' => hash('sha256', $stagingKey),
                'exception' => $exception::class,
            ]);
        }
    }

    private function assertPrivateDiskConfiguration(string $mediaDiskName, string $stagingDiskName): void
    {
        $mediaDiskConfiguration = config('filesystems.disks.'.$mediaDiskName);
        $stagingDiskConfiguration = config('filesystems.disks.'.$stagingDiskName);

        if ($mediaDiskName === $stagingDiskName
            || ! is_array($mediaDiskConfiguration)
            || ! is_array($stagingDiskConfiguration)
            || ($mediaDiskConfiguration['visibility'] ?? null) !== 'private'
            || ($stagingDiskConfiguration['visibility'] ?? null) !== 'private') {
            throw new MediaUploadFailed('Konfigurasi penyimpanan media harus menggunakan disk yang terpisah dan privat.');
        }
    }
}
