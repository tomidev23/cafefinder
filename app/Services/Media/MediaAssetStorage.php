<?php

namespace App\Services\Media;

use App\Enums\MediaPurpose;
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
        $processed = $this->processor->process($upload, $inspection, $purpose);
        $processedMimeType = $processed->mimeType;
        $processedWidth = $processed->width;
        $processedHeight = $processed->height;
        $mediaId = (string) Str::ulid();
        $objectKey = "cafes/{$cafeId}/{$purpose->objectDirectory()}/{$mediaId}.webp";
        $stagingKey = "processed/{$mediaId}.webp";
        $stagingDisk = null;
        $mediaDisk = null;
        $objectMayExist = false;

        try {
            $stagingDisk = Storage::disk($stagingDiskName);
            $mediaDisk = Storage::disk($mediaDiskName);
            $staged = $stagingDisk->put($stagingKey, $processed->bytes);
            unset($processed);

            if (! $staged) {
                throw new MediaUploadFailed('Temporary media staging write failed.');
            }

            $stream = $stagingDisk->readStream($stagingKey);
            if (! is_resource($stream)) {
                throw new MediaUploadFailed('Temporary media staging could not be read.');
            }

            try {
                $objectMayExist = true;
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

            return new PendingMediaObject(
                id: $mediaId,
                cafeId: $cafeId,
                disk: $mediaDiskName,
                objectKey: $objectKey,
                mimeType: $processedMimeType,
                sizeBytes: $storedBytes,
                width: $processedWidth,
                height: $processedHeight,
            );
        } catch (Throwable $exception) {
            if (is_object($mediaDisk) && $objectMayExist) {
                $this->discardStoredObjectIfUnreferenced($mediaId, $cafeId, $mediaDiskName, $objectKey, $mediaDisk);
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
            if (is_object($stagingDisk)) {
                $this->deleteStagingFile($stagingDisk, $stagingKey);
            }
        }
    }

    public function discardIfUnreferenced(PendingMediaObject $pending): void
    {
        try {
            $disk = Storage::disk($pending->disk);
            $this->discardStoredObjectIfUnreferenced(
                $pending->id,
                $pending->cafeId,
                $pending->disk,
                $pending->objectKey,
                $disk,
            );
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
                ->where('disk', $diskName)
                ->where('object_key', $objectKey)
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
