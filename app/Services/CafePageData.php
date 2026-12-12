<?php

namespace App\Services;

use App\Enums\PosPermission;
use App\Enums\SubscriptionFeatureCode;
use App\Enums\UserRole;
use App\Models\Cafe;
use App\Models\User;
use App\Services\Pos\PosMoney;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CafePageData
{
    /**
     * @return array<string, mixed>
     */
    public function home(): array
    {
        $reviewVisibility = app(ReviewVisibility::class);
        $cafeRecords = Cafe::query()
            ->with('owner:id,deactivated_at,email_verified_at')
            ->whereNull('archived_at')
            ->whereNull('suspended_at')
            ->where('verification_status', 'approved')
            ->orderByDesc('rating')
            ->get();
        $entitlementMap = app(SubscriptionEntitlementService::class)->forCafes(
            $cafeRecords->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        );
        $cafes = $cafeRecords->map(function (Cafe $cafe) use ($entitlementMap): array {
            $hasSearchPriority = $cafe->is_open
                && $cafe->owner_id !== null
                && $cafe->owner?->deactivated_at === null
                && $cafe->owner?->email_verified_at !== null
                && ($entitlementMap->get((int) $cafe->id)['features'][SubscriptionFeatureCode::SEARCH_PRIORITY->value] ?? false);

            return [
                ...$this->cafeCard($cafe),
                'searchPriorityEligible' => (bool) $hasSearchPriority,
            ];
        })->values()->all();
        $spotlightEligible = $cafeRecords->filter(fn (Cafe $cafe): bool => $cafe->is_open
            && $cafe->owner_id !== null
            && $cafe->owner?->deactivated_at === null
            && $cafe->owner?->email_verified_at !== null
            && ($entitlementMap->get((int) $cafe->id)['features'][SubscriptionFeatureCode::HOMEPAGE_SPOTLIGHT->value] ?? false)
        )->sortBy('id')->values();

        if ($spotlightEligible->isNotEmpty()) {
            $rotation = (int) now()->timezone((string) config('subscriptions.display_timezone', 'Asia/Jakarta'))->format('Ymd')
                % $spotlightEligible->count();
            $spotlightEligible = $spotlightEligible->slice($rotation)
                ->concat($spotlightEligible->take($rotation))->take(3);
            $featured = $spotlightEligible->map(function (Cafe $cafe) use ($entitlementMap): array {
                $isTrial = ($entitlementMap->get((int) $cafe->id)['status'] ?? null) === 'trialing';

                return [
                    ...$this->cafeCard($cafe),
                    'placement' => $isTrial ? 'trial' : 'sponsored',
                    'isSponsored' => ! $isTrial,
                ];
            })->values()->all();
        } else {
            $featured = array_map(fn (array $cafe): array => [
                ...$cafe,
                'placement' => 'organic',
                'isSponsored' => false,
            ], array_slice($cafes, 0, 3));
        }

        $userId = Auth::id();
        $favoriteCafeIds = $userId
            ? DB::table('favorites')
                ->where('user_id', $userId)
                ->pluck('cafe_id')
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all()
            : [];

        return [
            'cafes' => $cafes,
            'ranking' => $cafes,
            'featured' => $featured,
            'promotionalPlacements' => app(CafePromotionService::class)->publicPlacements(),
            'favoriteCafeIds' => $favoriteCafeIds,
            'stats' => [
                'cafeCount' => count($cafes),
                'reviewCount' => (int) $reviewVisibility->publicReviews()->count(),
                'orderCount' => (int) DB::table('orders')->count(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function visitor(?User $user): array
    {
        $reviewVisibility = app(ReviewVisibility::class);
        $menuByCafe = DB::table('menu_items')
            ->leftJoin('menu_categories', $this->joinMenuCategory(...))
            ->where('menu_items.in_stock', true)
            ->whereNull('menu_items.archived_at')
            ->orderByDesc('menu_items.barista_recommendation')
            ->orderBy('menu_items.name')
            ->select(
                'menu_items.id',
                'menu_items.cafe_id',
                'menu_items.name',
                'menu_items.description',
                'menu_items.price',
                'menu_items.serving_temperature',
                'menu_items.barista_recommendation',
                'menu_categories.name as category_name',
            )
            ->get()
            ->groupBy('cafe_id');

        $tablesByCafe = DB::table('cafe_tables')
            ->join('table_zones', 'table_zones.id', '=', 'cafe_tables.zone_id')
            ->orderBy('cafe_tables.id')
            ->select(
                'cafe_tables.id',
                'cafe_tables.table_number',
                'cafe_tables.capacity',
                'cafe_tables.status',
                'table_zones.cafe_id',
                'table_zones.name as zone_name',
            )
            ->get()
            ->groupBy('cafe_id');

        $cafes = Cafe::query()
            ->with('owner:id,deactivated_at')
            ->whereNull('archived_at')
            ->whereNull('suspended_at')
            ->where('verification_status', 'approved')
            ->orderByDesc('rating')
            ->get()
            ->map(function (Cafe $cafe) use ($menuByCafe, $tablesByCafe): array {
                $card = $this->cafeCard($cafe);
                $menuItems = ($menuByCafe->get($cafe->id) ?? collect())
                    ->values()
                    ->map(fn (object $item, int $index): array => [
                        'id' => (string) $item->id,
                        'name' => $item->name,
                        'category' => $item->category_name ?? 'Signature',
                        'price' => (float) $item->price,
                        'description' => $item->description ?: 'Racikan spesial dari barista '.$cafe->name.'.',
                        'tags' => array_values(array_filter([
                            $item->barista_recommendation ? 'Best Seller' : null,
                            $item->category_name,
                        ])),
                        'temp' => ucfirst((string) ($item->serving_temperature ?? 'Hot')),
                        'qty' => $index === 0 ? 1 : 0,
                    ])
                    ->all();

                $tables = ($tablesByCafe->get($cafe->id) ?? collect())
                    ->values()
                    ->map(fn (object $table): array => [
                        'id' => (string) $table->table_number,
                        'tableId' => (int) $table->id,
                        'name' => 'Meja #'.$table->table_number,
                        'seats' => $table->capacity.' Kursi',
                        'tag' => $table->zone_name ?? 'Indoor',
                        'isAvailable' => $table->status !== 'occupied',
                    ])
                    ->all();

                return [
                    ...$card,
                    'canOrderNow' => $cafe->verification_status === 'approved'
                        && $cafe->archived_at === null && $cafe->suspended_at === null
                        && (bool) ($cafe->is_open ?? true)
                        && $cafe->owner_id !== null && $cafe->owner?->deactivated_at === null,
                    'canReserve' => $cafe->verification_status === 'approved'
                        && $cafe->archived_at === null && $cafe->suspended_at === null
                        && $cafe->owner_id !== null && $cafe->owner?->deactivated_at === null,
                    'menuItems' => $menuItems,
                    'tables' => $tables,
                ];
            })
            ->values()
            ->all();

        $orders = $user
            ? DB::table('orders')->join('cafes', 'cafes.id', '=', 'orders.cafe_id')
                ->where('orders.user_id', $user->id)->latest('orders.ordered_at')
                ->select([
                    'orders.id', 'orders.cafe_id', 'cafes.name as cafe_name', 'cafes.area as cafe_area',
                    'orders.table_id', 'orders.order_code', 'orders.order_type', 'orders.status', 'orders.subtotal',
                    'orders.discount_amount', 'orders.tax_amount', 'orders.total_amount', 'orders.ordered_at',
                ])->addSelect(['payment_status' => DB::table('payments')->select('status')
                ->whereColumn('payments.order_id', 'orders.id')->orderByDesc('payments.id')->limit(1)])->get()
            : collect();
        $favoriteCafeIds = $user
            ? DB::table('favorites')->where('user_id', $user->id)->pluck('cafe_id')->map(fn ($id): int => (int) $id)->all()
            : [];
        $reservations = $user
            ? DB::table('reservations')->join('cafes', 'cafes.id', '=', 'reservations.cafe_id')
                ->where('reservations.user_id', $user->id)->latest('reservations.reservation_date')
                ->get(['reservations.id', 'reservations.cafe_id', 'cafes.name as cafe_name',
                    'reservations.booking_code', 'reservations.table_id', 'reservations.reservation_date',
                    'reservations.time_slot', 'reservations.guests', 'reservations.status'])
            : collect();

        $stamps = $user
            ? DB::table('loyalty_stamps')
                ->where('user_id', $user->id)
                ->get()
                ->map(fn (object $stamp): array => [
                    ...((array) $stamp),
                    'stamped' => true,
                ])
                ->values()
                ->all()
            : [];

        $latestReview = $user
            ? $reviewVisibility->publicReviews()
                ->join('cafes', 'cafes.id', '=', 'reviews.cafe_id')
                ->where('reviews.user_id', $user->id)
                ->latest('reviews.published_at')
                ->select(
                    'reviews.id',
                    'reviews.cafe_id',
                    'reviews.rating',
                    'reviews.category',
                    'reviews.content',
                    'reviews.verified',
                    'reviews.helpful_count',
                    'reviews.published_at',
                    'cafes.name as cafe_name',
                    'cafes.area as cafe_area',
                    'cafes.image as cafe_image',
                )
                ->first()
            : null;
        $reviewComments = $latestReview
            ? $reviewVisibility->publicReplies((int) $latestReview->id)
                ->leftJoin('users', 'users.id', '=', 'review_replies.user_id')
                ->orderBy('review_replies.replied_at')
                ->select(
                    'review_replies.id',
                    'review_replies.content',
                    'review_replies.replied_at',
                    'users.name as author_name',
                )
                ->get()
                ->map(fn (object $comment): array => [
                    'id' => $comment->id,
                    'authorName' => $comment->author_name ?? 'Pengunjung',
                    'content' => $comment->content,
                    'createdAt' => $comment->replied_at,
                ])
                ->values()
                ->all()
            : [];
        $hasVotedHelpful = $latestReview && $user
            ? DB::table('review_votes')
                ->where('review_id', $latestReview->id)
                ->where('user_id', $user->id)
                ->where('helpful', true)
                ->exists()
            : false;

        $promotions = DB::table('promotions')
            ->join('cafes', 'cafes.id', '=', 'promotions.cafe_id')
            ->where('promotions.is_active', true)
            ->select('promotions.*', 'cafes.name as cafe_name', 'cafes.slug as cafe_slug', 'cafes.area as cafe_area')
            ->latest('promotions.starts_at')
            ->get()
            ->map(fn (object $promo): array => (array) $promo)
            ->values()
            ->all();

        return [
            'cafes' => $cafes,
            'visitorCafes' => $cafes,
            'visitorStamps' => $stamps,
            'visitorStats' => [
                'stampsCount' => count($stamps),
                'pointsBalance' => 0,
                'visitedCafesCount' => $orders->pluck('cafe_id')->unique()->count(),
                'ordersCount' => $orders->count(),
            ],
            'orders' => $orders->map(fn (object $order): array => (array) $order)->values()->all(),
            'visitorReservations' => $reservations->map(fn (object $reservation): array => (array) $reservation)->values()->all(),
            'visitorFavoriteCafeIds' => $favoriteCafeIds,
            'defaultLiveOrder' => $orders->first()
                ? (array) $orders->first()
                : null,
            'latestVerifiedReview' => $latestReview ? [
                'id' => $latestReview->id,
                'cafeId' => $latestReview->cafe_id,
                'cafeName' => $latestReview->cafe_name,
                'cafeArea' => $latestReview->cafe_area,
                'cafeImage' => $latestReview->cafe_image,
                'rating' => (int) $latestReview->rating,
                'category' => $latestReview->category,
                'content' => $latestReview->content,
                'verified' => (bool) $latestReview->verified,
                'helpfulCount' => (int) $latestReview->helpful_count,
                'hasVotedHelpful' => $hasVotedHelpful,
                'publishedAt' => $latestReview->published_at,
                'commentsCount' => count($reviewComments),
                'comments' => $reviewComments,
            ] : null,
            'promotedDeals' => $promotions,
            'ranking' => $cafes,
            'podium' => array_slice($cafes, 0, 3),
            'areas' => collect($cafes)->pluck('area')->filter()->unique()->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function owner(?User $user): array
    {
        $reviewVisibility = app(ReviewVisibility::class);
        $cafe = $user?->role === UserRole::OWNER_CAFFE->value ? $this->cafeForUser($user) : null;
        $cafeId = $cafe?->id;
        $menuItems = $cafeId
            ? DB::table('menu_items')
                ->leftJoin('menu_categories', $this->joinMenuCategory(...))
                ->where('menu_items.cafe_id', $cafeId)
                ->orderBy('menu_items.name')
                ->select('menu_items.*', 'menu_categories.name as category_name')
                ->get()
            : collect();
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
            ? DB::table('orders')->where('cafe_id', $cafeId)->latest('ordered_at')->get()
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
                ->leftJoin('menu_categories', $this->joinMenuCategory(...))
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
                ->get()
            : collect();
        $openSessions = $cafeId
            ? DB::table('pos_sessions')
                ->where('cafe_id', $cafeId)
                ->where('status', 'open')
                ->get()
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
            'cafeProfile' => $cafe ? [...$this->cafeCard($cafe), 'store_code' => $cafe->store_code] : null,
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
            'menuItems' => $menuItems->values()->map(function (object $item): array {
                return [
                    ...((array) $item),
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

    /**
     * @return array<string, mixed>
     */
    public function pos(?User $user): array
    {
        $cafe = $this->cafeForUser($user);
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

    /**
     * @return array<string, mixed>
     */
    private function cafeCard(Cafe $cafe): array
    {
        $priceRange = null;

        if ($cafe->price_min !== null && $cafe->price_max !== null && $cafe->price_max > 0) {
            $minK = (int) round($cafe->price_min / 1000);
            $maxK = (int) round($cafe->price_max / 1000);
            $priceRange = $minK === $maxK ? "Rp {$minK}k" : "Rp {$minK}k–{$maxK}k";
        } elseif ($cafe->price_min !== null && $cafe->price_min > 0) {
            $priceRange = 'Rp '.(int) round($cafe->price_min / 1000).'k+';
        }

        $tags = array_values(array_filter([
            $cafe->coworking ? 'WFH Friendly' : null,
            ($cafe->wifi_speed >= 100 || $cafe->wifi >= 4) ? 'WiFi Cepat' : null,
            $cafe->long_table ? 'Long Table' : null,
            $cafe->mushola ? 'Ada Mushola' : null,
            $cafe->smoking ? 'Smoking Area' : null,
        ]));

        return [
            'id' => $cafe->id,
            'hasActiveOwner' => $cafe->owner_id !== null && $cafe->owner?->deactivated_at === null,
            'slug' => $cafe->slug,
            'name' => $cafe->name,
            'area' => $cafe->area,
            'address' => $cafe->address,
            'rating' => $cafe->reviews_count > 0 ? $cafe->rating : null,
            'reviewsCount' => $cafe->reviews_count,
            'wifi' => $cafe->wifi,
            'wifi_speed' => $cafe->wifi_speed,
            'price_min' => $cafe->price_min,
            'price_max' => $cafe->price_max,
            'price' => $priceRange,
            'price_range' => $priceRange,
            'image' => $cafe->image,
            'image_url' => $cafe->image,
            'lat' => $cafe->lat,
            'lng' => $cafe->lng,
            'maps_url' => $cafe->maps_url,
            'is_open' => $cafe->is_open,
            'supports_online_order' => (bool) ($cafe->is_open ?? true),
            'note' => $cafe->note,
            'desc' => $cafe->note,
            'tags' => $tags,
            'coworking' => $cafe->coworking,
            'long_table' => $cafe->long_table,
            'smoking' => $cafe->smoking,
            'mushola' => $cafe->mushola,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function records(?int $cafeId, string $table): array
    {
        if (! $cafeId) {
            return [];
        }

        return DB::table($table)->where('cafe_id', $cafeId)->get()->map(fn (object $record): array => (array) $record)->values()->all();
    }

    private function joinMenuCategory(JoinClause $join): void
    {
        $join->on('menu_categories.id', '=', 'menu_items.category_id')
            ->on('menu_categories.cafe_id', '=', 'menu_items.cafe_id');
    }

    public function cafeForUser(?User $user): ?Cafe
    {
        if (! $user) {
            return null;
        }

        return match ($user->role) {
            'owner' => $user->ownedCafe()->first(),
            'cashier' => $user->cafe()->first(),
            default => null,
        };
    }
}
