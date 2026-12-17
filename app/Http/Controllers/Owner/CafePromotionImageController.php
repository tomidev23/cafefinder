<?php

namespace App\Http\Controllers\Owner;

use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Owner\UploadCafePromotionMediaRequest;
use App\Models\CafePromotion;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\CafePromotionMediaService;
use App\Services\Media\MediaUploadFailed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class CafePromotionImageController extends Controller
{
    public function show(Request $request, CafePromotion $promotion): StreamedResponse|Response
    {
        $owner = $this->owner($request);
        Gate::forUser($owner)->authorize('view', $promotion);

        $asset = $promotion->media_asset_id === null
            ? null
            : MediaAsset::query()
                ->whereKey($promotion->media_asset_id)
                ->where('cafe_id', $promotion->cafe_id)
                ->where('purpose', MediaPurpose::PROMOTION->value)
                ->where('status', MediaStatus::READY->value)
                ->first();

        abort_unless($asset instanceof MediaAsset && $asset->disk === config('media.disk'), 404);

        try {
            $disk = Storage::disk($asset->disk);
            $exists = $disk->exists($asset->object_key);
            $stream = $exists ? $disk->readStream($asset->object_key) : false;
        } catch (Throwable $exception) {
            Log::warning('Current promotion media could not be delivered to its owner.', [
                'promotion_id' => $promotion->getKey(),
                'media_id' => $asset->getKey(),
                'exception' => $exception::class,
            ]);

            abort(503);
        }

        abort_unless($exists && is_resource($stream), 404);

        return response()->stream(function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, Response::HTTP_OK, [
            'Content-Type' => 'image/webp',
            'Content-Length' => (string) $asset->size_bytes,
            'Content-Disposition' => 'inline; filename="promotion-'.$asset->getKey().'.webp"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function store(
        UploadCafePromotionMediaRequest $request,
        CafePromotion $promotion,
        CafePromotionMediaService $media,
    ): JsonResponse {
        $owner = $this->owner($request);

        try {
            $media->replace($promotion, $owner, $request->file('image'));
        } catch (MediaUploadFailed $exception) {
            throw ValidationException::withMessages(['image' => $exception->getMessage()]);
        }

        return response()->json([
            'data' => [
                'imageUrl' => route('owner.promotions.media.show', ['promotion' => $promotion->getKey()], absolute: false),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function destroy(Request $request, CafePromotion $promotion, CafePromotionMediaService $media): JsonResponse
    {
        $media->remove($promotion, $this->owner($request));

        return response()->json(['data' => ['imageUrl' => null]])
            ->header('Cache-Control', 'private, no-store');
    }

    private function owner(Request $request): User
    {
        $owner = $request->user();
        abort_unless($owner instanceof User
            && $owner->role === UserRole::OWNER_CAFFE->value
            && $owner->deactivated_at === null
            && $owner->hasVerifiedEmail(), 403);

        return $owner;
    }
}
