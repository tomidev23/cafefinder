<?php

namespace App\Http\Controllers\Media;

use App\Enums\CafeVerificationStatus;
use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Cafe;
use App\Models\MediaAsset;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class CafeProfileImageController extends Controller
{
    public function show(Request $request, int $cafe, string $mediaAsset): StreamedResponse|Response
    {
        $cafeRecord = Cafe::query()
            ->whereKey($cafe)
            ->where('profile_media_id', $mediaAsset)
            ->first();

        abort_unless($cafeRecord, 404);

        $isPubliclyEligible = $cafeRecord->verification_status === CafeVerificationStatus::APPROVED->value
            && $cafeRecord->archived_at === null
            && $cafeRecord->suspended_at === null;
        $viewer = $request->user();
        $isAuthorizedOwner = $viewer !== null
            && $viewer->role === UserRole::OWNER_CAFFE->value
            && $viewer->deactivated_at === null
            && $viewer->hasVerifiedEmail()
            && (int) $cafeRecord->owner_id === (int) $viewer->getKey();

        abort_unless($isPubliclyEligible || $isAuthorizedOwner, 404);

        $asset = MediaAsset::query()
            ->whereKey($mediaAsset)
            ->where('cafe_id', $cafeRecord->getKey())
            ->where('purpose', MediaPurpose::CAFE_PROFILE->value)
            ->where('status', MediaStatus::READY->value)
            ->first();

        abort_unless($asset && $asset->disk === config('media.disk'), 404);

        try {
            $disk = Storage::disk($asset->disk);
            $exists = $disk->exists($asset->object_key);
        } catch (Throwable $exception) {
            Log::warning('Current cafe profile media could not be delivered.', [
                'cafe_id' => $cafeRecord->getKey(),
                'media_id' => $asset->getKey(),
                'exception' => $exception::class,
            ]);

            abort(503);
        }

        abort_unless($exists, 404);

        try {
            $stream = $disk->readStream($asset->object_key);
        } catch (Throwable $exception) {
            Log::warning('Current cafe profile media stream could not be opened.', [
                'cafe_id' => $cafeRecord->getKey(),
                'media_id' => $asset->getKey(),
                'exception' => $exception::class,
            ]);

            abort(503);
        }

        abort_unless(is_resource($stream), 404);

        return response()->stream(function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => 'image/webp',
            'Content-Length' => (string) $asset->size_bytes,
            'Content-Disposition' => 'inline; filename="cafe-profile-'.$asset->getKey().'.webp"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
