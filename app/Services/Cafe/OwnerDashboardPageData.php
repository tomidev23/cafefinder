<?php

namespace App\Services\Cafe;

use App\Enums\MediaPurpose;
use App\Enums\PosPermission;
use App\Enums\UserRole;
use App\Models\User;
use App\Services\Media\MediaVariantProjection;
use App\Services\MerchantQrisSettingsPresenter;
use App\Services\ReviewVisibility;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OwnerDashboardPageData
{
    public function __construct(
        private readonly CafeOwnerResolver $cafeContext,
        private readonly CafeCardPresenter $cards,
        private readonly CafeMenuCategoryJoin $categoryJoin,
        private readonly ReviewVisibility $reviews,
        private readonly MediaVariantProjection $mediaVariants,
        private readonly MerchantQrisSettingsPresenter $merchantQrisSettings,
    ) {}

    /** @return array<string, mixed> */
    public function owner(?User $user): array
    {
        $reviewVisibility = $this->reviews;
        $cafe = $user?->role === UserRole::OWNER_CAFFE->value ? $this->cafeContext->forUser($user) : null;
        if ($cafe !== null) {
            $cafe->load([
                'profileMedia' => fn ($query) => $query
                    ->where('purpose', MediaPurpose::CAFE_PROFILE->value)
                    ->where('status', 'ready'),
                'profileMedia.variants' => fn ($query) => $query
                    ->where('status', 'ready')
                    ->select(['id', 'media_asset_id', 'variant_type', 'width', 'height', 'status']),
            ]);
        }
        $cafeId = $cafe?->id;
        $menuItems = $cafeId
            ? DB::table('menu_items')
                ->leftJoin('menu_categories', $this->categoryJoin->apply(...))
                ->leftJoin('media_assets as menu_media', function (JoinClause $join): void {
                    $join->on('menu_media.id', '=', 'menu_items.image_media_id')
                        ->on('menu_media.cafe_id', '=', 'menu_items.cafe_id')
                        ->where('menu_media.purpose', 'menu_item')
                        ->where('menu_media.status', 'ready');
                })
                ->where('menu_items.cafe_id', $cafeId)
                ->orderBy('menu_items.name')
                ->select(
                    'menu_items.*',
                    'menu_categories.name as category_name',
                    'menu_media.id as managed_image_media_id',
                    'menu_media.width as managed_image_width',
                    'menu_media.height as managed_image_height',
                )
                ->get()
            : collect();
        $menuVariantMap = $this->mediaVariants->variantsFor($menuItems->pluck('managed_image_media_id'));
        $categories = $cafeId
            ? DB::table('menu_categories')->where('cafe_id', $cafeId)->orderBy('name')->get()
            : collect();
        $tables = $cafeId
            ? DB::table('cafe_tables')
                ->join('table_zones', 'table_zones.id', '=', 'cafe_tables.zone_id')
                ->where('table_zones.cafe_id', $cafeId)
                ->select('cafe_tables.*', 'table_zones.name as zone_name')
                ->get()
            : collect();
        $reviews = $cafeId
            ? $reviewVisibility->publicReviews($cafeId)
                ->leftJoin('users', 'users.id', '=', 'reviews.user_id')
                ->latest('reviews.created_at')
                ->select('reviews.*', 'users.name as reviewer_name')
                ->get()
            : collect();
        $ownerReplies = $cafeId && $cafe->owner_id
            ? $reviewVisibility->publicReplies()
                ->join('users', 'users.id', '=', 'review_replies.user_id')
                ->where('reviews.cafe_id', $cafeId)
                ->where('review_replies.user_id', $cafe->owner_id)
                ->orderBy('review_replies.replied_at')
                ->select(
                    'review_replies.id',
                    'review_replies.review_id',
                    'review_replies.content',
                    'review_replies.replied_at',
                    'users.name as author_name',
                )
                ->get()
                ->groupBy('review_id')
            : collect();
        $orders = $cafeId
            ? DB::table('orders')->where('cafe_id', $cafeId)->latest('ordered_at')->get([
                'id',
                'user_id',
                'order_code',
                'status',
                'total_amount',
                'ordered_at',
            ])
            : collect();
        $completedOrders = $orders->where('status', 'completed');
        $customerOrders = $completedOrders
            ->filter(fn (object $order): bool => $order->user_id !== null)
            ->groupBy('user_id');
        $repeatCustomers = $customerOrders->filter(
            fn (Collection $customerOrderGroup): bool => $customerOrderGroup->count() > 1,
        )->count();
        $repeatRate = $customerOrders->isEmpty()
            ? 0
            : (int) round(($repeatCustomers / $customerOrders->count()) * 100);
        $hourlyOrderCounts = array_fill(0, 12, 0);
        $hourlyRevenue = array_fill(0, 12, 0);

        foreach ($completedOrders as $order) {
            $hour = (int) date('G', strtotime($order->ordered_at));

            if ($hour >= 7 && $hour <= 18) {
                $hourlyIndex = $hour - 7;
                $hourlyOrderCounts[$hourlyIndex]++;
                $hourlyRevenue[$hourlyIndex] += (float) $order->total_amount;
            }
        }

        $topMenuItems = $cafeId
            ? DB::table('order_items')
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->join('menu_items', fn (JoinClause $join) => $join
                    ->on('menu_items.id', '=', 'order_items.menu_item_id')
                    ->on('menu_items.cafe_id', '=', 'orders.cafe_id'))
                ->leftJoin('menu_categories', $this->categoryJoin->apply(...))
                ->where('orders.cafe_id', $cafeId)
                ->where('orders.status', 'completed')
                ->select(
                    'menu_items.id',
                    'menu_items.name',
                    'menu_items.in_stock',
                    'menu_categories.name as category_name',
                    DB::raw('SUM(order_items.quantity) as units'),
                    DB::raw('SUM(order_items.total_price) as revenue'),
                )
                ->groupBy('menu_items.id', 'menu_items.name', 'menu_items.in_stock', 'menu_categories.name')
                ->orderByDesc('revenue')
                ->orderBy('menu_items.name')
                ->get()
                ->values()
                ->map(fn (object $item, int $index): array => [
                    'id' => $item->id,
                    'name' => $item->name,
                    'rank' => $index + 1,
                    'rankTone' => $index === 0 ? 'peach' : 'blue',
                    'category' => $item->category_name ?? 'Menu',
                    'revenue' => (float) $item->revenue,
                    'units' => (int) $item->units,
                    'stock' => [
                        'tone' => $item->in_stock ? 'healthy' : 'low',
                        'label' => $item->in_stock ? 'Tersedia' : 'Habis',
                        'detail' => null,
                    ],
                ])
            : collect();
        $settlements = $cafeId
            ? DB::table('payments')
                ->join('orders', 'orders.id', '=', 'payments.order_id')
                ->where('orders.cafe_id', $cafeId)
                ->where('orders.status', 'completed')
                ->where('payments.status', 'paid')
                ->select('payments.method', DB::raw('SUM(payments.amount) as amount'))
                ->groupBy('payments.method')
                ->orderByDesc('amount')
                ->get()
            : collect();
        $settlementTotal = (float) $settlements->sum('amount');
        $settlements = $settlements
            ->map(fn (object $payment): array => [
                'label' => str($payment->method)->replace('_', ' ')->title()->toString(),
                'amount' => (float) $payment->amount,
                'share' => $settlementTotal > 0
                    ? (int) round(((float) $payment->amount / $settlementTotal) * 100)
                    : 0,
            ])
            ->values()
            ->all();
        $cashierUsers = $cafeId
            ? User::query()
                ->where('role', 'cashier')
                ->where('cafe_id', $cafeId)
                ->orderBy('staff_code')
                ->get(['id', 'name', 'staff_code', 'shift', 'cashier_pin'])
            : collect();
        $openSessions = $cafeId
            ? DB::table('pos_sessions')
                ->where('cafe_id', $cafeId)
                ->where('status', 'open')
                ->get(['cashier_id', 'terminal'])
                ->keyBy('cashier_id')
            : collect();
        $workShifts = $cafeId
            ? DB::table('work_shifts')
                ->where('cafe_id', $cafeId)
                ->orderBy('starts_at')
                ->pluck('name')
                ->filter()
                ->values()
                ->all()
            : [];
        $scheduleShifts = $cafeId
            ? DB::table('work_shifts')
                ->leftJoin('shift_assignments', 'shift_assignments.shift_id', '=', 'work_shifts.id')
                ->leftJoin('users', fn (JoinClause $join) => $join
                    ->on('users.id', '=', 'shift_assignments.user_id')
                    ->on('users.cafe_id', '=', 'work_shifts.cafe_id')
                    ->where('users.role', 'cashier'))
                ->where('work_shifts.cafe_id', $cafeId)
                ->whereBetween('work_shifts.starts_at', [now()->startOfWeek(), now()->endOfWeek()])
                ->orderBy('work_shifts.starts_at')
                ->select(
                    'work_shifts.id',
                    'work_shifts.name',
                    'work_shifts.starts_at',
                    'work_shifts.ends_at',
                    'work_shifts.status as shift_status',
                    'shift_assignments.position',
                    'shift_assignments.attendance_status',
                    'shift_assignments.check_in',
                    'shift_assignments.check_out',
                    'users.id as staff_id',
                    'users.name as staff_name',
                    'users.staff_code',
                )
                ->get()
                ->groupBy('id')
                ->map(function (Collection $shiftAssignments): array {
                    $shift = $shiftAssignments->first();

                    return [
                        'id' => $shift->id,
                        'name' => $shift->name,
                        'startsAt' => $shift->starts_at,
                        'endsAt' => $shift->ends_at,
                        'status' => $shift->shift_status,
                        'staff' => $shiftAssignments
                            ->filter(fn (object $assignment): bool => $assignment->staff_id !== null)
                            ->map(fn (object $assignment): array => [
                                'id' => $assignment->staff_id,
                                'name' => $assignment->staff_name,
                                'staffCode' => $assignment->staff_code,
                                'position' => $assignment->position,
                                'attendanceStatus' => $assignment->attendance_status,
                                'checkIn' => $assignment->check_in,
                                'checkOut' => $assignment->check_out,
                            ])
                            ->values()
                            ->all(),
                    ];
                })
                ->values()
                ->all()
            : [];
        $cashierShiftOptions = collect($workShifts)
            ->merge($cashierUsers->pluck('shift'))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $cashierStatusMap = $cashierUsers
            ->mapWithKeys(function (User $cashier) use ($openSessions): array {
                $session = $openSessions->get($cashier->id);

                return [
                    $cashier->staff_code => [
                        'status' => $session ? 'Bertugas di POS' : 'Tidak ada sesi POS',
                        'detail' => $session
                            ? "Terminal {$session->terminal}"
                            : ($cashier->shift ?: 'Belum ada jadwal shift'),
                        'tone' => $session ? 'emerald' : 'stone',
                        'onDuty' => (bool) $session,
                        'terminal' => $session?->terminal,
                        'hasPin' => $cashier->cashier_pin !== null,
                    ],
                ];
            })
            ->all();
        $occupiedTables = $tables->where('status', 'occupied');
        $totalRevenue = (float) $completedOrders->sum('total_amount');
        $reviewCount = $reviews->count();
        $positiveReviews = $reviews->filter(
            fn (object $review): bool => (int) $review->rating >= 4,
        )->count();
        $averageRating = $reviewCount > 0
            ? round((float) $reviews->avg('rating'), 1)
            : null;
        $verifiedReviewCount = $reviews->where('verified', true)->count();
        $ownerResponseCount = $ownerReplies->count();
        $unansweredReviewCount = max(0, $reviewCount - $ownerResponseCount);
        $positiveReviewRate = $reviewCount > 0
            ? (int) round(($positiveReviews / $reviewCount) * 100)
            : null;
        $ownerResponseRate = $reviewCount > 0
            ? (int) round(($ownerResponseCount / $reviewCount) * 100)
            : null;
        $verifiedReviewRate = $reviewCount > 0
            ? (int) round(($verifiedReviewCount / $reviewCount) * 100)
            : null;
        $ratingDistribution = collect([5, 4, 3, 2, 1])
            ->map(function (int $rating) use ($reviews, $reviewCount): array {
                $count = $reviews->where('rating', $rating)->count();

                return [
                    'stars' => $rating,
                    'count' => $count,
                    'percent' => $reviewCount > 0
                        ? round(($count / $reviewCount) * 100, 1)
                        : 0,
                ];
            })
            ->all();
        $reviewCategories = $reviews->pluck('category')->filter()->unique()->values();
        $reviewCategoryStats = $reviews
            ->filter(fn (object $review): bool => (bool) $review->category)
            ->groupBy('category')
            ->map(fn (Collection $categoryReviews, string $category): array => [
                'id' => str($category)->slug()->toString(),
                'label' => $category,
                'count' => $categoryReviews->count(),
                'tone' => 'blue',
            ])
            ->values()
            ->all();
        $reviewReplyStatus = $unansweredReviewCount > 0
            ? "{$unansweredReviewCount} ulasan belum mendapat balasan pemilik."
            : ($reviewCount > 0 ? 'Semua ulasan telah mendapat balasan pemilik.' : null);

        $branch = $cafe ? [
            'id' => $cafe->slug,
            'name' => $cafe->name,
            'label' => $cafe->name,
            'storeName' => $cafe->name,
            'area' => $cafe->area,
            'seatsOccupied' => $occupiedTables->count(),
            'seatsTotal' => $tables->count(),
            'tablesOccupied' => $occupiedTables->count(),
            'tablesTotal' => $tables->count(),
            'revenue' => $totalRevenue,
            'orders' => $completedOrders->count(),
            'averageTicket' => $completedOrders->isEmpty()
                ? 0
                : $totalRevenue / $completedOrders->count(),
            'reviewCount' => $reviewCount,
            'averageRating' => $averageRating,
            'positiveReviews' => $positiveReviews,
            'repeatRate' => $repeatRate,
            'repeatCustomers' => $repeatCustomers,
            'customerCount' => $customerOrders->count(),
            'settlements' => $settlements,
            'heatmap' => [],
            'chart' => [
                'orders' => $hourlyOrderCounts,
                'revenue' => $hourlyRevenue,
            ],
        ] : null;

        return [
            'cafeProfile' => $cafe ? [...$this->cards->present($cafe), 'store_code' => $cafe->store_code] : null,
            'merchantPaymentSettings' => $cafe ? $this->merchantQrisSettings->forCafe($cafe) : null,
            'operatingHours' => $cafeId
                ? DB::table('cafe_operating_hours')->where('cafe_id', $cafeId)
                    ->orderBy('weekday')->get(['weekday', 'opens_at', 'closes_at'])->map(fn (object $hours): array => [
                        'weekday' => (int) $hours->weekday,
                        'opensAt' => substr($hours->opens_at, 0, 5),
                        'closesAt' => substr($hours->closes_at, 0, 5),
                    ])->all()
                : [],
            'tablesList' => $tables->map(fn (object $table): array => (array) $table)->values()->all(),
            'branches' => $branch ? [$branch['id'] => $branch] : [],
            'defaultCustomRange' => ['start' => now()->startOfMonth()->toDateString(), 'end' => now()->toDateString()],
            'hourLabels' => array_map(
                fn (int $hour): string => sprintf('%02d:00', $hour),
                range(7, 18),
            ),
            'liveOrderColumns' => [],
            'liveOrders' => $orders->map(fn (object $order): array => Arr::only(
                (array) $order,
                ['id', 'order_code', 'status', 'ordered_at', 'total_amount'],
            ))->values()->all(),
            'menuItems' => $menuItems->values()->map(function (object $item) use ($menuVariantMap): array {
                $menuItem = Arr::except((array) $item, [
                    'image_media_id',
                    'managed_image_media_id',
                    'managed_image_width',
                    'managed_image_height',
                ]);
                $menuItem['image'] = $item->managed_image_media_id !== null
                    ? route('media.menu-item.show', [
                        'menuItem' => $item->id,
                        'mediaAsset' => $item->managed_image_media_id,
                    ], absolute: false)
                    : $item->image;
                $menuItem['image_width'] = $item->managed_image_width;
                $menuItem['image_height'] = $item->managed_image_height;
                $menuItem['image_managed'] = $item->managed_image_media_id !== null;
                $menuItem['image_srcset'] = $item->managed_image_media_id !== null
                    ? $this->mediaVariants->srcSet(
                        'media.menu-item.show',
                        ['menuItem' => $item->id, 'mediaAsset' => $item->managed_image_media_id],
                        MediaPurpose::MENU_ITEM,
                        (int) $item->managed_image_width,
                        $menuVariantMap[$item->managed_image_media_id] ?? [],
                    )
                    : null;

                return [
                    ...$menuItem,
                    'category' => $item->category_name ?? 'Menu',
                ];
            })->all(),
            'topMenuItems' => $topMenuItems->all(),
            'rosterSuggestions' => [],
            'dashboardTargets' => [],
            'branchOptions' => $branch ? [$branch] : [],
            'rangeOptions' => [['id' => 'all', 'label' => 'Semua Data']],
            'sparklineBars' => [],
            'cashierKpis' => [
                'totalCashiers' => $cashierUsers->count(),
                'activeSessions' => $openSessions->count(),
                'orders' => $orders->count(),
                'cashiersWithPin' => $cashierUsers
                    ->filter(fn (User $cashier): bool => $cashier->cashier_pin !== null)
                    ->count(),
            ],
            'cashierLogEntries' => [],
            'cashierPrivileges' => [
                [
                    'id' => PosPermission::TRANSACTIONS->value,
                    'title' => 'Transaksi & Pembayaran POS',
                    'description' => 'Membuat pesanan baru dan memproses pembayaran QRIS, tunai, atau kartu.',
                    'supervisorOnly' => false,
                ],
                [
                    'id' => PosPermission::RECEIPT->value,
                    'title' => 'Cetak & Kirim Struk',
                    'description' => 'Mencetak ulang struk thermal atau mengirim bukti bayar digital.',
                    'supervisorOnly' => false,
                ],
                [
                    'id' => PosPermission::DISCOUNTS->value,
                    'title' => 'Terapkan Diskon & Promo',
                    'description' => 'Memberikan potongan harga atau menukarkan voucher promo pelanggan.',
                    'supervisorOnly' => false,
                ],
                [
                    'id' => PosPermission::CASH_DRAWER->value,
                    'title' => 'Buka Laci Kas',
                    'description' => 'Mengakses laci uang tunai saat tutup shift atau serah terima kas.',
                    'supervisorOnly' => false,
                ],
                [
                    'id' => PosPermission::REPORTS->value,
                    'title' => 'Lihat Ringkasan Shift',
                    'description' => 'Membaca laporan omzet harian dan ringkasan pembayaran shift.',
                    'supervisorOnly' => false,
                ],
                [
                    'id' => PosPermission::RESERVATIONS->value,
                    'title' => 'Kelola Reservasi',
                    'description' => 'Mengonfirmasi atau menolak reservasi di gerai ini.',
                    'supervisorOnly' => false,
                ],
                [
                    'id' => PosPermission::VOID->value,
                    'title' => 'Void & Pembatalan Order',
                    'description' => 'Membatalkan transaksi yang sudah masuk setelah konfirmasi pelanggan.',
                    'supervisorOnly' => true,
                ],
            ],
            'cashierShiftOptions' => $cashierShiftOptions,
            'cashierStatusMap' => $cashierStatusMap,
            'defaultCashierPrivileges' => [
                PosPermission::TRANSACTIONS->value,
                PosPermission::RECEIPT->value,
                PosPermission::DISCOUNTS->value,
            ],
            'baristaOfMonth' => null,
            'performanceStaff' => [],
            'rosterStaff' => $cashierUsers
                ->map(fn (User $cashier): array => [
                    'id' => $cashier->id,
                    'name' => $cashier->name,
                    'staffCode' => $cashier->staff_code,
                    'shift' => $cashier->shift,
                ])
                ->values()
                ->all(),
            'scheduleDays' => [],
            'scheduleShifts' => $scheduleShifts,
            'scheduleKpis' => [],
            'connectedDevices' => $this->records($cafeId, 'devices'),
            'hardwareDevices' => $this->records($cafeId, 'devices'),
            'defaultPrinterConfig' => [],
            'shiftSummary' => [
                'morning' => [
                    'label' => 'Shift Pagi',
                    'status' => 'Belum ada data',
                    'staff' => [],
                    'checkIn' => 'Belum ada catatan check-in.',
                ],
                'evening' => [
                    'label' => 'Shift Sore',
                    'status' => 'Belum ada data',
                    'staff' => [],
                    'checkIn' => 'Belum ada catatan check-in.',
                ],
                'performance' => [
                    'status' => 'Belum ada data',
                    'espresso' => '-',
                    'manual' => '-',
                    'totalOrders' => 0,
                ],
            ],
            'tableFilters' => [
                ['id' => 'all', 'label' => 'Semua Area', 'count' => $tables->count()],
                ...$tables->groupBy('zone_name')->map(
                    fn (Collection $zone, string $name): array => [
                        'id' => str($name)->slug()->toString(),
                        'label' => $name,
                        'count' => $zone->count(),
                    ],
                )->values()->all(),
            ],
            'tableOperationalSettings' => [
                'qrOrdering' => true,
                'qrisDeposit' => false,
                'maxParty' => 8,
            ],
            'tableZones' => $tables->groupBy('zone_name')->map(fn (Collection $zone, string $name): array => [
                'id' => str($name)->slug()->toString(),
                'name' => $name,
                'tables' => $zone->map(fn (object $table): array => (array) $table)->values()->all(),
            ])->values()->all(),
            'categoryOptions' => [
                'Semua Kategori Ulasan',
                ...$reviewCategories->all(),
            ],
            'ratingDistribution' => $ratingDistribution,
            'reviewReplyStatus' => $reviewReplyStatus,
            'reviewCategoryStats' => $reviewCategoryStats,
            'reviewMetrics' => [
                'totalReviews' => $reviewCount,
                'averageRating' => $averageRating ?? '—',
                'positiveRate' => $positiveReviewRate === null ? '—' : "{$positiveReviewRate}%",
                'positiveReviews' => $positiveReviews,
                'responseRate' => $ownerResponseRate === null ? '—' : "{$ownerResponseRate}%",
                'verifiedCount' => $verifiedReviewCount,
                'verifiedRate' => $verifiedReviewRate === null ? '—' : "{$verifiedReviewRate}%",
            ],
            'reviews' => $reviews->map(function (object $review) use ($ownerReplies): array {
                $reply = ($ownerReplies->get($review->id) ?? collect())->last();

                return [
                    ...((array) $review),
                    'name' => $review->reviewer_name ?? 'Pelanggan CafeFinder',
                    'text' => $review->content,
                    'helpful' => $review->helpful_count,
                    'daysAgo' => now()->diffInDays($review->created_at),
                    'date' => date('d M Y', strtotime($review->published_at)),
                    'category' => $review->category,
                    'rating' => (int) $review->rating,
                    'verified' => (bool) $review->verified,
                    'needsReply' => $reply === null,
                    'verifiedLabel' => $review->verified ? 'Terverifikasi pesanan' : null,
                    'ownerReply' => $reply ? [
                        'id' => $reply->id,
                        'author' => $reply->author_name,
                        'text' => $reply->content,
                        'time' => date('d M Y H:i', strtotime($reply->replied_at)),
                    ] : null,
                ];
            })->values()->all(),
            'sortOptions' => [
                ['id' => 'relevance', 'label' => 'Terbaru'],
                ['id' => 'highest', 'label' => 'Rating tertinggi'],
                ['id' => 'lowest', 'label' => 'Rating terendah'],
            ],
            'statusOptions' => ['Semua Status', 'Belum Dibalas', 'Sudah Dibalas'],
            'menuCategories' => $categories->map(fn (object $category): array => (array) $category)->values()->all(),
            'initialMenuDraft' => [
                'name' => '',
                'category' => '',
                'description' => '',
                'notes' => [],
                'baristaRecommendation' => false,
                'inStock' => true,
                'servingTemperature' => 'hot',
                'bean' => '',
                'sweetness' => '',
                'milk' => '',
                'customOptions' => [],
                'price' => '',
                'promoPrice' => '',
                'hpp' => '',
                'dose' => '',
                'ratio' => '',
                'waterTemp' => '',
                'targetTime' => '',
                'grindSize' => '',
                'brewer' => '',
            ],
            'beanOptions' => [],
            'menuDefaultImage' => '/images/cafe-placeholder.svg',
            'milkOptions' => [],
            'pourStages' => [],
            'sweetnessOptions' => [],
            'tastingNotePresets' => [],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function records(?int $cafeId, string $table): array
    {
        if (! $cafeId) {
            return [];
        }

        return DB::table($table)->where('cafe_id', $cafeId)->get()->map(fn (object $record): array => (array) $record)->values()->all();
    }
}
