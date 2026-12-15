<?php

namespace App\Services\Cafe;

use App\Enums\PosPermission;
use App\Models\User;
use App\Services\Pos\PosMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PosTerminalPageData
{
    public function __construct(private readonly CafeOwnerResolver $cafeContext) {}

    /** @return array<string, mixed> */
    public function pos(?User $user): array
    {
        $cafe = $this->cafeContext->forUser($user);
        $items = $cafe
            ? DB::table('menu_items')->where('cafe_id', $cafe->id)->where('in_stock', true)->whereNull('archived_at')->orderBy('name')->get()
            : collect();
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
                'image' => $item->image,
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
