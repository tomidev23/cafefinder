<?php

namespace App\Services\Cafe;

use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Enums\PosPermission;
use App\Models\User;
use App\Services\Media\MediaVariantProjection;
use App\Services\Pos\PosMoney;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PosTerminalPageData
{
    public function __construct(
        private readonly CafeOwnerResolver $cafeContext,
        private readonly MediaVariantProjection $mediaVariants,
    ) {}

    /** @return array<string, mixed> */
    public function pos(?User $user): array
    {
        $cafe = $this->cafeContext->forUser($user);
        $items = $cafe
            ? DB::table('menu_items')
                ->leftJoin('media_assets as menu_media', function (JoinClause $join): void {
                    $join->on('menu_media.id', '=', 'menu_items.image_media_id')
                        ->on('menu_media.cafe_id', '=', 'menu_items.cafe_id')
                        ->where('menu_media.purpose', MediaPurpose::MENU_ITEM->value)
                        ->where('menu_media.status', MediaStatus::READY->value);
                })
                ->where('menu_items.cafe_id', $cafe->id)
                ->where('menu_items.in_stock', true)
                ->whereNull('menu_items.archived_at')
                ->orderBy('menu_items.name')
                ->get([
                    'menu_items.id',
                    'menu_items.name',
                    'menu_items.price',
                    'menu_items.category_id',
                    'menu_items.image',
                    'menu_items.barista_recommendation',
                    'menu_media.id as managed_image_media_id',
                    'menu_media.width as managed_image_width',
                    'menu_media.height as managed_image_height',
                ])
            : collect();
        $menuVariantMap = $this->mediaVariants->variantsFor($items->pluck('managed_image_media_id'));
        $categories = $cafe
            ? DB::table('menu_categories')->where('cafe_id', $cafe->id)->orderBy('name')->get(['id', 'name'])
            : collect();
        $tables = $cafe
            ? DB::table('cafe_tables')
                ->join('table_zones', 'table_zones.id', '=', 'cafe_tables.zone_id')
                ->where('table_zones.cafe_id', $cafe->id)
                ->get(['cafe_tables.id', 'cafe_tables.table_number', 'table_zones.name as zone_name'])
            : collect();

        return [
            'canCheckout' => $cafe && Gate::forUser($user)->allows('usePosPermission', [$cafe, PosPermission::TRANSACTIONS->value]),
            'canPrintReceipt' => $cafe && Gate::forUser($user)->allows('usePosPermission', [$cafe, PosPermission::RECEIPT->value]),
            'checkoutTaxBasisPoints' => PosMoney::taxBasisPoints(),
            'posProducts' => $items->map(fn (object $item): array => [
                'id' => $item->id,
                'name' => $item->name,
                'priceMinor' => PosMoney::minorUnits((string) $item->price),
                'category' => $item->category_id,
                'image' => $item->managed_image_media_id !== null
                    ? route('media.menu-item.show', [
                        'menuItem' => $item->id,
                        'mediaAsset' => $item->managed_image_media_id,
                    ], absolute: false)
                    : $item->image,
                'imageSrcSet' => $item->managed_image_media_id !== null
                    ? $this->mediaVariants->srcSet(
                        'media.menu-item.show',
                        ['menuItem' => $item->id, 'mediaAsset' => $item->managed_image_media_id],
                        MediaPurpose::MENU_ITEM,
                        (int) ($item->managed_image_width ?? 0),
                        $menuVariantMap[$item->managed_image_media_id] ?? [],
                    )
                    : null,
                'imageWidth' => $item->managed_image_width ?? null,
                'imageHeight' => $item->managed_image_height ?? null,
                'badge' => $item->barista_recommendation ? 'Best Seller' : null,
            ])->values()->all(),
            'posCategories' => [
                ['id' => 'all', 'label' => 'Semua Menu'],
                ...$categories
                    ->map(fn (object $category): array => [
                        'id' => $category->id,
                        'label' => $category->name,
                    ])
                    ->values()
                    ->all(),
            ],
            'posTables' => $tables->map(fn (object $table): array => (array) $table)->values()->all(),
            'initialPosCart' => [],
            'paymentMethods' => [
                ['id' => 'qris', 'label' => 'QRIS', 'icon' => 'qris'],
                ['id' => 'cash', 'label' => 'Tunai', 'icon' => 'cash'],
                ['id' => 'card', 'label' => 'Kartu', 'icon' => 'card'],
            ],
        ];
    }
}
