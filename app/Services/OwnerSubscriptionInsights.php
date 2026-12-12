<?php

namespace App\Services;

use App\Models\Cafe;
use App\Services\Pos\PosMoney;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class OwnerSubscriptionInsights
{
    /** @return array<string, mixed> */
    public function report(Cafe $cafe, string $period): array
    {
        $timezone = (string) config('subscriptions.display_timezone', 'Asia/Jakarta');
        $businessNow = CarbonImmutable::instance(now())->setTimezone($timezone);
        $start = $period === 'weekly'
            ? $businessNow->startOfWeek(CarbonImmutable::MONDAY)
            : $businessNow->startOfMonth();
        $end = $businessNow;
        $utcStart = $start->utc();
        $utcEnd = $end->utc();
        $days = $start->diffInDays($end) + 1;
        $bindings = [];
        $selects = [];

        for ($day = 0; $day < $days; $day++) {
            $dayStart = $start->startOfDay()->addDays($day);
            $dayEnd = $dayStart->addDay();
            $selects[] = "COALESCE(SUM(CASE WHEN payments.paid_at >= ? AND payments.paid_at < ? THEN payments.amount ELSE 0 END), 0) AS paid_{$day}";
            $bindings[] = $dayStart->utc()->format('Y-m-d H:i:s');
            $bindings[] = $dayEnd->utc()->format('Y-m-d H:i:s');
        }

        $payments = DB::table('payments')
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->where('orders.cafe_id', $cafe->id)
            ->where('orders.status', 'completed')
            ->where('payments.status', 'paid')
            ->whereNotNull('payments.paid_at')
            ->where('payments.paid_at', '>=', $utcStart)
            ->where('payments.paid_at', '<=', $utcEnd)
            ->selectRaw(implode(', ', $selects), $bindings)
            ->first();

        $dailyPayments = [];
        $totalMinor = 0;
        foreach (range(0, max(0, $days - 1)) as $day) {
            $minor = PosMoney::minorUnits((string) ($payments->{'paid_'.$day} ?? '0'));
            $totalMinor += $minor;
            $dailyPayments[] = [
                'date' => $start->startOfDay()->addDays($day)->toDateString(),
                'amount' => PosMoney::decimal($minor),
            ];
        }

        $paidOrderCount = (int) DB::table('orders')
            ->where('cafe_id', $cafe->id)
            ->where('status', 'completed')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('payments')
                ->whereColumn('payments.order_id', 'orders.id')
                ->where('payments.status', 'paid')
                ->whereNotNull('payments.paid_at')
                ->where('payments.paid_at', '>=', $utcStart)
                ->where('payments.paid_at', '<=', $utcEnd))
            ->count();

        $topItems = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('menu_items', function ($join): void {
                $join->on('menu_items.id', '=', 'order_items.menu_item_id')
                    ->on('menu_items.cafe_id', '=', 'orders.cafe_id');
            })
            ->where('orders.cafe_id', $cafe->id)
            ->where('orders.status', 'completed')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('payments')
                ->whereColumn('payments.order_id', 'orders.id')
                ->where('payments.status', 'paid')
                ->whereNotNull('payments.paid_at')
                ->where('payments.paid_at', '>=', $utcStart)
                ->where('payments.paid_at', '<=', $utcEnd))
            ->select('menu_items.id', 'menu_items.name')
            ->selectRaw('SUM(order_items.quantity) AS units')
            ->groupBy('menu_items.id', 'menu_items.name')
            ->orderByDesc('units')
            ->orderBy('menu_items.id')
            ->limit(5)
            ->get()
            ->map(fn (object $item): array => [
                'id' => (int) $item->id,
                'name' => (string) $item->name,
                'units' => (int) $item->units,
            ])
            ->all();

        $reservationCount = (int) DB::table('reservations')
            ->where('cafe_id', $cafe->id)
            ->whereBetween('reservation_date', [$start->toDateString(), $end->toDateString()])
            ->whereNotIn('status', ['cancelled', 'rejected'])
            ->count();

        $reviews = app(ReviewVisibility::class)->publicReviews((int) $cafe->id)
            ->whereBetween('reviews.published_at', [$utcStart, $utcEnd])
            ->selectRaw('COUNT(*) AS total, AVG(reviews.rating) AS average_rating')
            ->first();

        $averageOrderMinor = $paidOrderCount > 0 ? intdiv($totalMinor, $paidOrderCount) : 0;

        return [
            'period' => [
                'type' => $period,
                'timezone' => $timezone,
                'startsAt' => $start->toIso8601String(),
                'endsAt' => $end->toIso8601String(),
                'weekStartsOn' => $period === 'weekly' ? 'Monday' : null,
            ],
            'summary' => [
                'paidOrders' => $paidOrderCount,
                'verifiedMerchantPayments' => PosMoney::decimal($totalMinor),
                'averageOrderValue' => PosMoney::decimal($averageOrderMinor),
                'reservations' => $reservationCount,
                'publicReviews' => (int) ($reviews->total ?? 0),
                'averageRating' => $reviews->average_rating === null
                    ? null
                    : number_format((float) $reviews->average_rating, 1, '.', ''),
            ],
            'dailyPayments' => $dailyPayments,
            'topItems' => $topItems,
        ];
    }
}
