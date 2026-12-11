<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Pos\PosMoney;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class OverviewController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $filters = $request->validate([
            'period' => ['sometimes', 'in:today,7d,30d,month,custom'],
            'from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        [$start, $end] = $this->period($filters);
        $startUtc = $start->setTimezone('UTC');
        $endUtc = $end->setTimezone('UTC');

        $usersByRole = DB::table('users')->select('role', DB::raw('COUNT(*) as total'))->groupBy('role')
            ->pluck('total', 'role')->map(fn ($total): int => (int) $total);
        $userCounts = DB::table('users')->selectRaw('COUNT(*) as total, SUM(CASE WHEN deactivated_at IS NULL THEN 1 ELSE 0 END) as active, SUM(CASE WHEN deactivated_at IS NOT NULL THEN 1 ELSE 0 END) as inactive')->first();
        $cafeCounts = DB::table('cafes')->selectRaw("COUNT(*) as total,
            SUM(CASE WHEN archived_at IS NULL AND suspended_at IS NULL AND verification_status = 'approved' THEN 1 ELSE 0 END) as active,
            SUM(CASE WHEN archived_at IS NOT NULL THEN 1 ELSE 0 END) as archived,
            SUM(CASE WHEN suspended_at IS NOT NULL AND archived_at IS NULL THEN 1 ELSE 0 END) as suspended,
            SUM(CASE WHEN verification_status = 'pending' AND archived_at IS NULL THEN 1 ELSE 0 END) as pending,
            SUM(CASE WHEN is_open = 1 AND archived_at IS NULL AND suspended_at IS NULL AND verification_status = 'approved' THEN 1 ELSE 0 END) as open,
            SUM(CASE WHEN (is_open = 0 OR archived_at IS NOT NULL OR suspended_at IS NOT NULL OR verification_status <> 'approved') THEN 1 ELSE 0 END) as closed")->first();

        $orders = DB::table('orders');
        $visitorOrders = (clone $orders)->whereNull('cashier_id')->whereNull('pos_session_id')
            ->where(fn (Builder $query) => $query->whereNotNull('user_id')->orWhere('order_code', 'like', 'VIS-%'));
        $posOrders = (clone $orders)->where(fn (Builder $query) => $query->whereNotNull('cashier_id')->orWhereNotNull('pos_session_id'));
        $visitorOrderStatus = (clone $visitorOrders)->whereBetween('ordered_at', [$startUtc, $endUtc])
            ->selectRaw("COUNT(*) as total, SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending, SUM(CASE WHEN status IN ('completed', 'served') THEN 1 ELSE 0 END) as completed, SUM(CASE WHEN status IN ('cancelled', 'canceled') THEN 1 ELSE 0 END) as cancelled")->first();
        $unpaidAmount = $this->sumMinorUnits((clone $visitorOrders)->whereBetween('ordered_at', [$startUtc, $endUtc])
            ->where('status', 'pending')->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('payments')->whereColumn('payments.order_id', 'orders.id')->where('payments.status', 'paid');
            }), 'total_amount');
        $paidPayments = DB::table('payments')->where('status', 'paid')->whereBetween('paid_at', [$startUtc, $endUtc]);
        $paidCount = (clone $paidPayments)->count();
        $paidAmount = $this->sumMinorUnits($paidPayments, 'amount');

        $reservations = DB::table('reservations')->whereBetween('created_at', [$startUtc, $endUtc])
            ->selectRaw("COUNT(*) as total, SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending, SUM(CASE WHEN status = 'confirmed' THEN 1 ELSE 0 END) as confirmed, SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected, SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled, SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed")->first();

        $growth = [
            'users' => $this->dailyCounts('users', 'created_at', $startUtc, $endUtc),
            'cafes' => $this->dailyCounts('cafes', 'created_at', $startUtc, $endUtc),
            'orders' => $this->dailyCounts('orders', 'ordered_at', $startUtc, $endUtc),
            'payments' => $this->dailySums('payments', 'paid_at', $startUtc, $endUtc),
            'reservations' => $this->dailyCounts('reservations', 'created_at', $startUtc, $endUtc),
        ];

        return Inertia::render('Admin/Overview', [
            'period' => ['key' => $filters['period'] ?? '7d', 'from' => $start->toDateString(), 'to' => $end->toDateString(), 'timezone' => 'Asia/Jakarta'],
            'stats' => [
                'users' => ['total' => (int) $userCounts->total, 'active' => (int) $userCounts->active, 'inactive' => (int) $userCounts->inactive,
                    'roles' => ['owner' => (int) ($usersByRole['owner'] ?? 0), 'cashier' => (int) ($usersByRole['cashier'] ?? 0), 'visitor' => (int) ($usersByRole['visitor'] ?? 0), 'admin' => (int) ($usersByRole['admin'] ?? 0)],
                    'registered' => DB::table('users')->whereBetween('created_at', [$startUtc, $endUtc])->count()],
                'cafes' => ['total' => (int) $cafeCounts->total, 'active' => (int) $cafeCounts->active, 'archived' => (int) $cafeCounts->archived, 'suspended' => (int) $cafeCounts->suspended, 'pending' => (int) $cafeCounts->pending, 'open' => (int) $cafeCounts->open, 'closed' => (int) $cafeCounts->closed,
                    'registered' => DB::table('cafes')->whereBetween('created_at', [$startUtc, $endUtc])->count()],
                'orders' => ['total' => (clone $visitorOrders)->whereBetween('ordered_at', [$startUtc, $endUtc])->count(), 'pending' => (int) $visitorOrderStatus->pending,
                    'completed' => (int) $visitorOrderStatus->completed, 'cancelled' => (int) $visitorOrderStatus->cancelled,
                    'pendingAmount' => PosMoney::decimal($unpaidAmount),
                    'orderValue' => PosMoney::decimal($this->sumMinorUnits((clone $orders)->whereBetween('ordered_at', [$startUtc, $endUtc]), 'total_amount'))],
                'pos' => ['transactions' => (clone $posOrders)->whereBetween('ordered_at', [$startUtc, $endUtc])->count(),
                    'transactionValue' => PosMoney::decimal($this->sumMinorUnits((clone $posOrders)->whereBetween('ordered_at', [$startUtc, $endUtc]), 'total_amount'))],
                'payments' => ['successful' => $paidCount, 'amount' => PosMoney::decimal($paidAmount)],
                'reservations' => ['total' => (int) $reservations->total, 'pending' => (int) $reservations->pending, 'confirmed' => (int) $reservations->confirmed,
                    'rejected' => (int) $reservations->rejected, 'cancelled' => (int) $reservations->cancelled, 'completed' => (int) $reservations->completed],
            ],
            'growth' => $growth,
            'recentActivity' => $this->recentActivity(),
        ]);
    }

    /** @param array<string, mixed> $filters @return array{CarbonImmutable, CarbonImmutable} */
    private function period(array $filters): array
    {
        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
        $key = $filters['period'] ?? '7d';
        [$start, $end] = match ($key) {
            'today' => [$today, $today->endOfDay()],
            '30d' => [$today->subDays(29), $today->endOfDay()],
            'month' => [$today->startOfMonth(), $today->endOfDay()],
            'custom' => [CarbonImmutable::parse($filters['from'], 'Asia/Jakarta')->startOfDay(), CarbonImmutable::parse($filters['to'], 'Asia/Jakarta')->endOfDay()],
            default => [$today->subDays(6), $today->endOfDay()],
        };

        abort_if($start->diffInDays($end) > 366, 422, 'Rentang laporan maksimal 366 hari.');

        return [$start, $end];
    }

    /** @return list<array{date: string, value: int}> */
    private function dailyCounts(string $table, string $column, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $dateExpression = DB::getDriverName() === 'sqlite'
            ? "DATE($column, '+7 hours')"
            : "DATE(CONVERT_TZ($column, '+00:00', '+07:00'))";

        return DB::table($table)->whereBetween($column, [$start, $end])->selectRaw("$dateExpression as day, COUNT(*) as value")
            ->groupBy('day')->orderBy('day')->get()->map(fn (object $row): array => ['date' => (string) $row->day, 'value' => (int) $row->value])->all();
    }

    /** @return list<array{date: string, value: string}> */
    private function dailySums(string $table, string $column, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $dateExpression = DB::getDriverName() === 'sqlite'
            ? "DATE($column, '+7 hours')"
            : "DATE(CONVERT_TZ($column, '+00:00', '+07:00'))";

        $dailyMinor = [];
        DB::table($table)->where('status', 'paid')->whereBetween($column, [$start, $end])
            ->selectRaw("$dateExpression as day, amount")->orderBy('day')->cursor()
            ->each(function (object $row) use (&$dailyMinor): void {
                $dailyMinor[$row->day] = ($dailyMinor[$row->day] ?? 0) + PosMoney::minorUnits((string) $row->amount);
            });

        return collect($dailyMinor)->map(fn (int $minor, string $date): array => ['date' => $date, 'value' => PosMoney::decimal($minor)])->values()->all();
    }

    private function sumMinorUnits(Builder $query, string $column): int
    {
        $total = 0;
        foreach ($query->select($column)->cursor() as $row) {
            $total += PosMoney::minorUnits((string) $row->{$column});
        }

        return $total;
    }

    /** @return list<array{type: string, label: string, at: string}> */
    private function recentActivity(): array
    {
        return DB::table('orders')->join('cafes', 'cafes.id', '=', 'orders.cafe_id')->latest('orders.created_at')
            ->limit(8)->get(['orders.status', 'orders.created_at', 'cafes.name as cafe_name'])
            ->map(fn (object $row): array => ['type' => 'order', 'label' => 'Order '.$row->status.' · '.$row->cafe_name, 'at' => (string) $row->created_at])
            ->all();
    }
}
