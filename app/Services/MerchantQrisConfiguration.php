<?php

namespace App\Services;

use App\Models\Cafe;
use App\Models\CafeMerchantPaymentProfile;
use App\Models\MerchantPaymentConfigurationEvent;
use App\Models\MerchantQrisInstrument;
use App\Models\User;
use App\Services\Media\ImageInspector;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class MerchantQrisConfiguration
{
    private const DISK = 'merchant-qris';

    public function __construct(
        private readonly ImageInspector $inspector,
        private readonly MerchantQrisQrDecoder $qrDecoder,
    ) {}

    /** @param array{merchantProfileId: ?string, providerLabel: ?string, registeredMerchantName: ?string, outletLabel: ?string, merchantIdentifier: ?string} $identity */
    public function uploadCandidate(Cafe $cafe, User $owner, UploadedFile $upload, array $identity): MerchantQrisInstrument
    {
        $inspection = $this->inspector->inspect($upload);
        $bytes = file_get_contents((string) $upload->getRealPath());
        if (! is_string($bytes) || strlen($bytes) !== $inspection->sizeBytes) {
            throw ValidationException::withMessages(['image' => 'File gambar tidak dapat dibaca dengan aman.']);
        }

        $decodedImage = @imagecreatefromstring($bytes);
        if (! $decodedImage instanceof \GdImage) {
            throw ValidationException::withMessages(['image' => 'Gambar tidak dapat didekode secara utuh. Unggah file raster yang valid.']);
        }

        try {
            $qrDecoding = $this->qrDecoder->decode($bytes, $decodedImage, $inspection->width, $inspection->height);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['image' => $exception->getMessage()]);
        } finally {
            imagedestroy($decodedImage);
        }

        $instrumentId = (string) Str::ulid();
        $extension = match ($inspection->mimeType) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw ValidationException::withMessages(['image' => 'Format gambar tersebut tidak didukung.']),
        };
        $objectKey = "cafes/{$cafe->getKey()}/{$instrumentId}.{$extension}";
        $this->writePrivateImage($objectKey, $bytes);
        $imageHash = hash('sha256', $bytes);

        try {
            return DB::transaction(function () use ($cafe, $owner, $identity, $inspection, $instrumentId, $objectKey, $imageHash, $qrDecoding): MerchantQrisInstrument {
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

                $profileId = $identity['merchantProfileId'];
                if ($profileId !== null) {
                    $profile = CafeMerchantPaymentProfile::query()
                        ->whereKey($profileId)
                        ->where('cafe_id', $lockedCafe->getKey())
                        ->lockForUpdate()
                        ->firstOrFail();
                } else {
                    $identityFingerprint = $this->identityFingerprint($identity);
                    $profile = CafeMerchantPaymentProfile::query()
                        ->where('cafe_id', $lockedCafe->getKey())
                        ->where('identity_fingerprint', $identityFingerprint)
                        ->lockForUpdate()
                        ->first();
                    if (! $profile instanceof CafeMerchantPaymentProfile) {
                        $profile = CafeMerchantPaymentProfile::query()->forceCreate([
                            'id' => (string) Str::ulid(),
                            'cafe_id' => $lockedCafe->getKey(),
                            'declared_by' => $lockedOwner->getKey(),
                            'identity_fingerprint' => $identityFingerprint,
                            'provider_label' => $identity['providerLabel'],
                            'registered_merchant_name' => $identity['registeredMerchantName'],
                            'outlet_label' => $identity['outletLabel'],
                            'merchant_identifier' => $identity['merchantIdentifier'],
                            'ownership_status' => 'unverified',
                            'owner_declared_at' => now(),
                            'declaration_version' => 1,
                            'provider_authorization_status' => 'unproven',
                        ]);
                        $this->recordEvent($lockedCafe, $profile, null, $lockedOwner, 'merchant_identity_declared', [
                            'provider_label' => $profile->provider_label,
                            'identity_fingerprint' => $identityFingerprint,
                        ]);
                    }
                }

                $version = ((int) $profile->instruments()->lockForUpdate()->max('instrument_version')) + 1;
                $instrument = MerchantQrisInstrument::query()->forceCreate([
                    'id' => $instrumentId,
                    'cafe_id' => $lockedCafe->getKey(),
                    'merchant_profile_id' => $profile->getKey(),
                    'instrument_version' => $version,
                    'storage_disk' => self::DISK,
                    'object_key' => $objectKey,
                    'mime_type' => $inspection->mimeType,
                    'size_bytes' => $inspection->sizeBytes,
                    'width' => $inspection->width,
                    'height' => $inspection->height,
                    'image_sha256' => $imageHash,
                    'payload_sha256' => $qrDecoding['payloadSha256'],
                    'qr_decoding_status' => $qrDecoding['status'] === 'decoded' ? 'decoded' : 'pending',
                    'qr_decoded_at' => $qrDecoding['status'] === 'decoded' ? now() : null,
                    'qr_decoder_version' => $qrDecoding['decoderVersion'],
                    'structural_validation_status' => 'pending',
                    'configuration_status' => 'candidate',
                    'uploaded_by' => $lockedOwner->getKey(),
                    'owner_declared_at' => now(),
                ]);

                $this->recordEvent($lockedCafe, $profile, $instrument, $lockedOwner, 'qris_instrument_uploaded', [
                    'instrument_version' => $version,
                    'mime_type' => $inspection->mimeType,
                    'size_bytes' => $inspection->sizeBytes,
                    'image_sha256' => $imageHash,
                    'qr_decoding_status' => $qrDecoding['status'] === 'decoded' ? 'decoded' : 'pending',
                    'qr_decoder_version' => $qrDecoding['decoderVersion'],
                    'structural_validation_status' => 'pending',
                    'ownership_status' => 'unverified',
                    'provider_authorization_status' => 'unproven',
                ]);

                return $instrument;
            }, attempts: 3);
        } catch (Throwable $exception) {
            try {
                Storage::disk(self::DISK)->delete($objectKey);
            } catch (Throwable) {
                report($exception);
            }

            throw $exception;
        }
    }

    public function activate(Cafe $cafe, User $owner, MerchantQrisInstrument $instrument): MerchantQrisInstrument
    {
        return DB::transaction(function () use ($cafe, $owner, $instrument): MerchantQrisInstrument {
            $lockedOwner = User::query()->whereKey($owner->getKey())->whereNull('deactivated_at')->lockForUpdate()->firstOrFail();
            $lockedCafe = Cafe::query()->whereKey($cafe->getKey())->where('owner_id', $lockedOwner->getKey())->lockForUpdate()->firstOrFail();

            $candidate = MerchantQrisInstrument::query()
                ->whereKey($instrument->getKey())
                ->where('cafe_id', $lockedCafe->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            if ($candidate->configuration_status === 'current') {
                return $candidate;
            }
            abort_unless($candidate->configuration_status === 'candidate', 409);

            $profile = CafeMerchantPaymentProfile::query()
                ->whereKey($candidate->merchant_profile_id)
                ->where('cafe_id', $lockedCafe->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $current = MerchantQrisInstrument::query()
                ->where('current_cafe_id', $lockedCafe->getKey())
                ->lockForUpdate()
                ->first();

            if ($current instanceof MerchantQrisInstrument) {
                $current->forceFill([
                    'current_cafe_id' => null,
                    'configuration_status' => 'replaced',
                    'replaced_by_id' => $candidate->getKey(),
                ])->save();
                $this->recordEvent(
                    $lockedCafe,
                    CafeMerchantPaymentProfile::query()->findOrFail($current->merchant_profile_id),
                    $current,
                    $lockedOwner,
                    'qris_instrument_replaced',
                    ['replaced_by_instrument_id' => $candidate->getKey()],
                );
            }

            $candidate->forceFill([
                'current_cafe_id' => $lockedCafe->getKey(),
                'configuration_status' => 'current',
                'activated_by' => $lockedOwner->getKey(),
                'activated_at' => now(),
            ])->save();
            $this->recordEvent($lockedCafe, $profile, $candidate, $lockedOwner, 'qris_instrument_activated', [
                'ownership_status' => $profile->ownership_status,
                'structural_validation_status' => $candidate->structural_validation_status,
                'provider_authorization_status' => $profile->provider_authorization_status,
                'payment_ready' => false,
            ]);

            return $candidate;
        }, attempts: 3);
    }

    public function revoke(Cafe $cafe, User $owner, MerchantQrisInstrument $instrument): MerchantQrisInstrument
    {
        return DB::transaction(function () use ($cafe, $owner, $instrument): MerchantQrisInstrument {
            $lockedOwner = User::query()->whereKey($owner->getKey())->whereNull('deactivated_at')->lockForUpdate()->firstOrFail();
            $lockedCafe = Cafe::query()->whereKey($cafe->getKey())->where('owner_id', $lockedOwner->getKey())->lockForUpdate()->firstOrFail();
            $lockedInstrument = MerchantQrisInstrument::query()
                ->whereKey($instrument->getKey())
                ->where('cafe_id', $lockedCafe->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless($lockedInstrument->configuration_status === 'current', 409);

            $lockedInstrument->forceFill([
                'current_cafe_id' => null,
                'configuration_status' => 'revoked',
                'revoked_by' => $lockedOwner->getKey(),
                'revoked_at' => now(),
            ])->save();
            $profile = CafeMerchantPaymentProfile::query()
                ->whereKey($lockedInstrument->merchant_profile_id)
                ->where('cafe_id', $lockedCafe->getKey())
                ->firstOrFail();
            $this->recordEvent($lockedCafe, $profile, $lockedInstrument, $lockedOwner, 'qris_instrument_revoked', [
                'external_payment_cancellation' => 'not_confirmed',
            ]);

            return $lockedInstrument;
        }, attempts: 3);
    }

    private function writePrivateImage(string $objectKey, string $bytes): void
    {
        $disk = Storage::disk(self::DISK);
        $root = $disk->path('');
        $rootWithoutTrailingSlash = rtrim($root, DIRECTORY_SEPARATOR);
        if (! is_dir($root) && ! mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new RuntimeException('Private merchant QRIS storage root is unavailable.');
        }

        $realRoot = realpath($rootWithoutTrailingSlash);
        $realStorage = realpath(storage_path());
        if ($realRoot === false || $realStorage === false || is_link($rootWithoutTrailingSlash)
            || ! str_starts_with($realRoot, $realStorage.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Private merchant QRIS storage root is unsafe.');
        }

        $segments = explode('/', $objectKey);
        $filename = array_pop($segments);
        $directory = $realRoot;
        foreach ($segments as $segment) {
            $directory .= DIRECTORY_SEPARATOR.$segment;
            if (is_link($directory)) {
                throw new RuntimeException('Private merchant QRIS storage path contains a symlink.');
            }
            if (! is_dir($directory) && ! mkdir($directory, 0700) && ! is_dir($directory)) {
                throw new RuntimeException('Private merchant QRIS storage directory could not be created.');
            }
            if (is_link($directory)) {
                throw new RuntimeException('Private merchant QRIS storage path contains a symlink.');
            }
        }

        $target = $directory.DIRECTORY_SEPARATOR.$filename;
        if (is_link($target) || file_exists($target)) {
            throw new RuntimeException('Private merchant QRIS storage key already exists or is unsafe.');
        }

        if (! $disk->put($objectKey, $bytes, ['visibility' => 'private'])
            || ! $disk->exists($objectKey)
            || $disk->size($objectKey) !== strlen($bytes)) {
            throw new RuntimeException('Private merchant QRIS image storage could not be verified.');
        }

        if (is_link($target) || ! is_file($target)) {
            $disk->delete($objectKey);
            throw new RuntimeException('Private merchant QRIS object is not a regular file.');
        }

        $realTarget = realpath($target);
        if ($realTarget === false || ! str_starts_with($realTarget, $realRoot.DIRECTORY_SEPARATOR)) {
            $disk->delete($objectKey);
            throw new RuntimeException('Private merchant QRIS object resolved outside its storage root.');
        }

        $stored = $disk->get($objectKey);
        if (! is_string($stored) || ! hash_equals(hash('sha256', $bytes), hash('sha256', $stored))) {
            $disk->delete($objectKey);
            throw new RuntimeException('Private merchant QRIS image integrity verification failed.');
        }
    }

    /** @param array{merchantProfileId: ?string, providerLabel: ?string, registeredMerchantName: ?string, outletLabel: ?string, merchantIdentifier: ?string} $identity */
    private function identityFingerprint(array $identity): string
    {
        $provider = mb_strtolower(trim((string) $identity['providerLabel']));
        $merchantIdentifier = trim((string) $identity['merchantIdentifier']);
        $basis = $merchantIdentifier !== ''
            ? ['provider' => $provider, 'merchant_identifier' => mb_strtolower($merchantIdentifier)]
            : [
                'provider' => $provider,
                'merchant_name' => mb_strtolower(trim((string) $identity['registeredMerchantName'])),
                'outlet' => mb_strtolower(trim((string) $identity['outletLabel'])),
            ];

        return hash('sha256', json_encode($basis, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /** @param array<string, scalar|null> $metadata */
    private function recordEvent(
        Cafe $cafe,
        CafeMerchantPaymentProfile $profile,
        ?MerchantQrisInstrument $instrument,
        User $actor,
        string $eventCode,
        array $metadata,
    ): void {
        MerchantPaymentConfigurationEvent::query()->forceCreate([
            'id' => (string) Str::ulid(),
            'cafe_id' => $cafe->getKey(),
            'merchant_profile_id' => $profile->getKey(),
            'merchant_qris_instrument_id' => $instrument?->getKey(),
            'actor_id' => $actor->getKey(),
            'event_code' => $eventCode,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
