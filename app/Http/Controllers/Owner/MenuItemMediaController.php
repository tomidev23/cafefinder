<?php

namespace App\Http\Controllers\Owner;

use App\Enums\MediaPurpose;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Owner\UploadMenuItemMediaRequest;
use App\Models\User;
use App\Services\Media\MediaUploadFailed;
use App\Services\Media\MediaVariantProjection;
use App\Services\MenuItemMediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class MenuItemMediaController extends Controller
{
    public function store(
        UploadMenuItemMediaRequest $request,
        int $id,
        MenuItemMediaService $media,
        MediaVariantProjection $variants,
    ): JsonResponse {
        try {
            $asset = $media->replace($this->owner($request), $id, $request->file('image'));
        } catch (MediaUploadFailed $exception) {
            throw ValidationException::withMessages(['image' => $exception->getMessage()]);
        }

        return response()->json([
            'data' => [
                'imageUrl' => route('media.menu-item.show', [
                    'menuItem' => $id,
                    'mediaAsset' => $asset->getKey(),
                ], absolute: false),
                'imageWidth' => $asset->width,
                'imageHeight' => $asset->height,
                'imageSrcSet' => $variants->srcSet(
                    'media.menu-item.show',
                    ['menuItem' => $id, 'mediaAsset' => $asset->getKey()],
                    MediaPurpose::MENU_ITEM,
                    $asset->width,
                    $variants->variantsFor([$asset->getKey()])[$asset->getKey()] ?? [],
                ),
            ],
        ])->header('Cache-Control', 'no-store, private');
    }

    public function destroy(Request $request, int $id, MenuItemMediaService $media): JsonResponse
    {
        $media->remove($this->owner($request), $id);

        return response()->json(['data' => ['imageUrl' => null]])
            ->header('Cache-Control', 'no-store, private');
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
