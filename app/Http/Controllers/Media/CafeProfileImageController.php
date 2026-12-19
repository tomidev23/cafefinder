<?php

namespace App\Http\Controllers\Media;

use App\Enums\CafeVerificationStatus;
use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Cafe;
use App\Models\MediaAsset;
use App\Models\MediaAssetVariant;
use App\Services\Media\MediaImageDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CafeProfileImageController extends Controller
{
    public function show(
        Request $request,
        int $cafe,
        string $mediaAsset,
        MediaImageDelivery $delivery,
        ?string $variant = null,
    ): StreamedResponse|Response {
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
                ->where('cafe_id', $cafeRecord->getKey())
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
            $viewer === null && $isPubliclyEligible,
            'cafe-profile-'.$asset->getKey().'.webp',
        );
    }
}
