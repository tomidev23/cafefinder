<?php

namespace App\Http\Controllers\Media;

use App\Enums\CafeVerificationStatus;
use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Cafe;
use App\Models\MediaAssetVariant;
use App\Models\User;
use App\Services\Media\MediaImageDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MenuItemImageController extends Controller
{
    public function show(
        Request $request,
        int $menuItem,
        string $mediaAsset,
        MediaImageDelivery $delivery,
        ?string $variant = null,
    ): StreamedResponse|Response {
        $record = DB::table('menu_items')
            ->join('cafes', 'cafes.id', '=', 'menu_items.cafe_id')
            ->join('users as cafe_owner', 'cafe_owner.id', '=', 'cafes.owner_id')
            ->join('media_assets', function ($join): void {
                $join->on('media_assets.id', '=', 'menu_items.image_media_id')
                    ->on('media_assets.cafe_id', '=', 'menu_items.cafe_id')
                    ->where('media_assets.purpose', MediaPurpose::MENU_ITEM->value)
                    ->where('media_assets.status', MediaStatus::READY->value);
            })
            ->where('menu_items.id', $menuItem)
            ->where('menu_items.image_media_id', $mediaAsset)
            ->select([
                'menu_items.id as menu_item_id',
                'menu_items.cafe_id',
                'menu_items.in_stock',
                'menu_items.archived_at as menu_archived_at',
                'cafes.verification_status',
                'cafes.archived_at as cafe_archived_at',
                'cafes.suspended_at',
                'cafes.is_open',
                'cafes.owner_id',
                'cafe_owner.deactivated_at as owner_deactivated_at',
                'media_assets.id as media_id',
                'media_assets.disk',
                'media_assets.object_key',
                'media_assets.size_bytes',
                'media_assets.width',
                'media_assets.height',
                'media_assets.created_at',
            ])
            ->first();

        abort_unless($record !== null && $record->disk === config('media.disk'), 404);

        $viewer = $request->user();
        $isOwner = $viewer instanceof User
            && $viewer->role === UserRole::OWNER_CAFFE->value
            && $viewer->deactivated_at === null
            && $viewer->hasVerifiedEmail()
            && (int) $viewer->getKey() === (int) $record->owner_id;

        $isEligibleCatalogItem = $record->menu_archived_at === null
            && (bool) $record->in_stock
            && (bool) $record->is_open
            && $record->cafe_archived_at === null
            && $record->suspended_at === null
            && $record->verification_status === CafeVerificationStatus::APPROVED->value
            && $record->owner_deactivated_at === null;

        $isAuthorizedCashier = false;
        if (! $isOwner && $viewer instanceof User
            && $viewer->role === UserRole::CASHIER->value
            && $viewer->deactivated_at === null) {
            $cafe = Cafe::query()->find($record->cafe_id);
            $isAuthorizedCashier = $cafe instanceof Cafe && Gate::forUser($viewer)->allows('viewPos', $cafe);
        }

        abort_unless($isOwner || $isAuthorizedCashier || $isEligibleCatalogItem, 404);

        $object = [
            'disk' => $record->disk,
            'object_key' => $record->object_key,
            'size_bytes' => (int) $record->size_bytes,
            'width' => (int) $record->width,
            'height' => (int) $record->height,
            'identity' => 'media:'.$record->media_id,
            'last_modified' => CarbonImmutable::parse($record->created_at),
            'media_id' => $record->media_id,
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
                'width' => $variantRecord->width,
                'height' => $variantRecord->height,
                'identity' => 'variant:'.$variantRecord->getKey(),
                'last_modified' => CarbonImmutable::parse($variantRecord->created_at),
                'media_id' => $record->media_id,
            ];
        }

        return $delivery->response(
            $request,
            $object['disk'],
            $object['object_key'],
            $object['size_bytes'],
            $object['identity'],
            $object['last_modified'],
            $viewer === null && $isEligibleCatalogItem,
            'menu-item-'.$object['media_id'].'.webp',
        );
    }
}
