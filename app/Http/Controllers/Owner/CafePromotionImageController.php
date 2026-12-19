<?php

namespace App\Http\Controllers\Owner;

use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Owner\UploadCafePromotionMediaRequest;
use App\Models\CafePromotion;
use App\Models\MediaAsset;
use App\Models\MediaAssetVariant;
use App\Models\User;
use App\Services\CafePromotionMediaService;
use App\Services\CafePromotionService;
use App\Services\Media\MediaImageDelivery;
use App\Services\Media\MediaUploadFailed;
use App\Services\Media\MediaVariantProjection;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CafePromotionImageController extends Controller
{
    public function show(
        Request $request,
        CafePromotion $promotion,
        MediaImageDelivery $delivery,
        ?string $variant = null,
    ): StreamedResponse|Response {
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

        $object = [
            'disk' => $asset->disk,
            'object_key' => $asset->object_key,
            'size_bytes' => $asset->size_bytes,
            'identity' => 'media:'.$asset->getKey(),
            'last_modified' => CarbonImmutable::parse($asset->created_at),
        ];

        if ($variant !== null) {
            $variantRecord = MediaAssetVariant::query()
                ->where('media_asset_id', $asset->getKey())
                ->where('cafe_id', $promotion->cafe_id)
                ->where('variant_type', $variant)
                ->where('status', MediaStatus::READY->value)
                ->where('disk', config('media.disk'))
                ->first();
            abort_unless($variantRecord instanceof MediaAssetVariant, 404);
            $object = [
                'disk' => $variantRecord->disk,
                'object_key' => $variantRecord->object_key,
                'size_bytes' => $variantRecord->size_bytes,
                'identity' => 'variant:'.$variantRecord->getKey(),
                'last_modified' => CarbonImmutable::parse($variantRecord->created_at),
            ];
        }

        return $delivery->response(
            $request,
            $object['disk'],
            $object['object_key'],
            $object['size_bytes'],
            $object['identity'],
            $object['last_modified'],
            false,
            'promotion-'.$asset->getKey().'.webp',
        );
    }

    public function publicShow(
        Request $request,
        int $promotion,
        string $mediaAsset,
        CafePromotionService $promotions,
        MediaImageDelivery $delivery,
        ?string $variant = null,
    ): StreamedResponse|Response {
        $placement = collect($promotions->publicPlacements(12))->firstWhere('id', $promotion);
        abort_unless(is_array($placement) && is_array($placement['media'] ?? null), 404);

        $record = DB::table('cafe_promotions as promotions')
            ->join('media_assets as media', function (JoinClause $join): void {
                $join->on('media.id', '=', 'promotions.media_asset_id')
                    ->on('media.cafe_id', '=', 'promotions.cafe_id')
                    ->where('media.purpose', MediaPurpose::PROMOTION->value)
                    ->where('media.status', MediaStatus::READY->value);
            })
            ->where('promotions.id', $promotion)
            ->where('promotions.media_asset_id', $mediaAsset)
            ->select([
                'promotions.cafe_id',
                'media.id as media_id',
                'media.disk',
                'media.object_key',
                'media.size_bytes',
                'media.created_at',
            ])->first();
        abort_unless($record !== null && $record->disk === config('media.disk'), 404);

        $object = [
            'disk' => $record->disk,
            'object_key' => $record->object_key,
            'size_bytes' => (int) $record->size_bytes,
            'identity' => 'media:'.$record->media_id,
            'last_modified' => CarbonImmutable::parse($record->created_at),
        ];

        if ($variant !== null) {
            $variantRecord = MediaAssetVariant::query()
                ->where('media_asset_id', $record->media_id)
                ->where('cafe_id', $record->cafe_id)
                ->where('variant_type', $variant)
                ->where('status', MediaStatus::READY->value)
                ->where('disk', config('media.disk'))
                ->first();
            abort_unless($variantRecord instanceof MediaAssetVariant, 404);
            $object = [
                'disk' => $variantRecord->disk,
                'object_key' => $variantRecord->object_key,
                'size_bytes' => $variantRecord->size_bytes,
                'identity' => 'variant:'.$variantRecord->getKey(),
                'last_modified' => CarbonImmutable::parse($variantRecord->created_at),
            ];
        }

        return $delivery->response(
            $request,
            $object['disk'],
            $object['object_key'],
            $object['size_bytes'],
            $object['identity'],
            $object['last_modified'],
            $request->user() === null,
            'promotion-'.$record->media_id.'.webp',
        );
    }

    public function store(
        UploadCafePromotionMediaRequest $request,
        CafePromotion $promotion,
        CafePromotionMediaService $media,
        MediaVariantProjection $variants,
    ): JsonResponse {
        $owner = $this->owner($request);

        try {
            $asset = $media->replace($promotion, $owner, $request->file('image'));
        } catch (MediaUploadFailed $exception) {
            throw ValidationException::withMessages(['image' => $exception->getMessage()]);
        }

        return response()->json([
            'data' => [
                'imageUrl' => route('owner.promotions.media.show', ['promotion' => $promotion->getKey()], absolute: false),
                'imageSrcSet' => $variants->srcSet(
                    'owner.promotions.media.show',
                    ['promotion' => $promotion->getKey()],
                    MediaPurpose::PROMOTION,
                    $asset->width,
                    $variants->variantsFor([$asset->getKey()])[$asset->getKey()] ?? [],
                ),
                'imageWidth' => $asset->width,
                'imageHeight' => $asset->height,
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
