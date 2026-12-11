<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\MonitoringPeriod;
use App\Services\Pos\PosMoney;
use App\Services\ReviewVisibility;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportsController extends Controller
{
    public function index(Request $request, MonitoringPeriod $period, ReviewVisibility $reviewVisibility): Response
    {
        $filters = $request->validate([
            'period' => ['sometimes', 'in:today,7d,30d,month,custom'],
            'from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'cafe_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $range = $period->resolve($filters);
        $cafeId = isset($filters['cafe_id']) ? (int) $filters['cafe_id'] : null;
        $usersByRole = DB::table('users')->select('role')->selectRaw('COUNT(*) as total')->groupBy('role')->pluck('total', 'role');
        $cafeCounts = DB::table('cafes')->selectRaw("COUNT(*) as total,
            SUM(CASE WHEN archived_at IS NOT NULL THEN 1 ELSE 0 END) as archived,
            SUM(CASE WHEN archived_at IS NULL AND suspended_at IS NOT NULL THEN 1 ELSE 0 END) as suspended,
            SUM(CASE WHEN archived_at IS NULL AND suspended_at IS NULL AND verification_status = 'pending' THEN 1 ELSE 0 END) as pending,
            SUM(CASE WHEN archived_at IS NULL AND suspended_at IS NULL AND verification_status = 'approved' THEN 1 ELSE 0 END) as approved,
            SUM(CASE WHEN archived_at IS NULL AND suspended_at IS NULL AND verification_status = 'approved' AND is_open = 1 THEN 1 ELSE 0 END) as open,
            SUM(CASE WHEN archived_at IS NULL AND suspended_at IS NULL AND verification_status = 'approved' AND is_open = 0 THEN 1 ELSE 0 END) as closed")->first();

        $orders = DB::table('orders')->whereBetween('ordered_at', [$range['startUtc'], $range['endUtc']])
            ->when($cafeId, fn (Builder $builder, int $id) => $builder->where('cafe_id', $id));
        $visitorOrders = (clone $orders)->whereNull('cashier_id')->whereNull('pos_session_id')
            ->where(fn (Builder $builder) => $builder->whereNotNull('user_id')->orWhere('order_code', 'like', 'VIS-%'));
        $posOrders = (clone $orders)->where(fn (Builder $builder) => $builder->whereNotNull('cashier_id')->orWhereNotNull('pos_session_id'));
        $paymentBase = DB::table('payments')->join('orders', 'orders.id', '=', 'payments.order_id')
            ->whereBetween('payments.paid_at', [$range['startUtc'], $range['endUtc']])
            ->when($cafeId, fn (Builder $builder, int $id) => $builder->where('orders.cafe_id', $id));
        $paidQuery = (clone $paymentBase)->where('payments.status', 'paid');
        $reservationBase = DB::table('reservations')->whereBetween('created_at', [$range['startUtc'], $range['endUtc']])
            ->when($cafeId, fn (Builder $builder, int $id) => $builder->where('cafe_id', $id));
        $reviewBase = $reviewVisibility->publicReviews()
            ->whereBetween('published_at', [$range['startUtc'], $range['endUtc']])
            ->when($cafeId, fn (Builder $builder, int $id) => $builder->where('cafe_id', $id));

        $stats = [
            'users' => ['registered' => DB::table('users')->whereBetween('created_at', [$range['startUtc'], $range['endUtc']])->count(),
                'roles' => collect(['admin', 'owner', 'cashier', 'visitor'])->mapWithKeys(fn (string $role): array => [$role => (int) ($usersByRole[$role] ?? 0)])->all()],
            'cafes' => ['total' => (int) $cafeCounts->total, 'approved' => (int) $cafeCounts->approved, 'pending' => (int) $cafeCounts->pending,
                'suspended' => (int) $cafeCounts->suspended, 'archived' => (int) $cafeCounts->archived, 'open' => (int) $cafeCounts->open,
                'closed' => (int) $cafeCounts->closed, 'registered' => DB::table('cafes')->whereBetween('created_at', [$range['startUtc'], $range['endUtc']])->count()],
            'orders' => ['visitor' => (clone $visitorOrders)->count(), 'pos' => (clone $posOrders)->count(),
                'visitorValue' => PosMoney::decimal($this->sumMinor(clone $visitorOrders, 'total_amount')),
                'posValue' => PosMoney::decimal($this->sumMinor(clone $posOrders, 'total_amount')),
                'pending' => (clone $orders)->where('status', 'pending')->count()],
            'payments' => ['successfulCount' => (clone $paidQuery)->count('payments.id'),
                'successfulValue' => PosMoney::decimal($this->sumMinor(clone $paidQuery, 'payments.amount')),
                'methods' => (clone $paidQuery)->select('payments.method')->selectRaw('COUNT(*) as count')->groupBy('payments.method')->orderBy('payments.method')->get()
                    ->map(fn (object $row): array => ['method' => (string) $row->method, 'count' => (int) $row->count])->all()],
            'reservations' => (clone $reservationBase)->select('status')->selectRaw('COUNT(*) as count')->groupBy('status')->pluck('count', 'status')
                ->map(fn (mixed $count): int => (int) $count)->all(),
            'posSessions' => ['opened' => DB::table('pos_sessions')->whereBetween('opened_at', [$range['startUtc'], $range['endUtc']])
                ->when($cafeId, fn (Builder $builder, int $id) => $builder->where('cafe_id', $id))->count(),
                'closed' => DB::table('pos_sessions')->whereNotNull('closed_at')->whereBetween('closed_at', [$range['startUtc'], $range['endUtc']])
                    ->when($cafeId, fn (Builder $builder, int $id) => $builder->where('cafe_id', $id))->count()],
            'reviews' => ['total' => (clone $reviewBase)->count(), 'averageRating' => (clone $reviewBase)->avg('rating'),
                'distribution' => (clone $reviewBase)->select('rating')->selectRaw('COUNT(*) as count')->groupBy('rating')->orderBy('rating')->get()
                    ->map(fn (object $row): array => ['rating' => (int) $row->rating, 'count' => (int) $row->count])->all()],
        ];

        return Inertia::render('Admin/Reports/Index', [
            'filters' => ['period' => $filters['period'] ?? '30d', 'from' => $range['from'], 'to' => $range['to'], 'cafe_id' => $filters['cafe_id'] ?? ''],
            'timezone' => 'Asia/Jakarta', 'stats' => $stats,
            'trends' => $this->trends($range, $cafeId),
            'cafes' => DB::table('cafes')->orderBy('name')->get(['id', 'name']),
            'exports' => [
                ['type' => 'payments', 'label' => 'Pembayaran'], ['type' => 'orders', 'label' => 'Order'],
                ['type' => 'reservations', 'label' => 'Reservasi'], ['type' => 'pos-sessions', 'label' => 'Shift POS'],
            ],
        ]);
    }

    public function export(Request $request, MonitoringPeriod $period): StreamedResponse
    {
        $filters = $request->validate([
            'type' => ['required', 'in:payments,orders,reservations,pos-sessions'],
            'period' => ['sometimes', 'in:today,7d,30d,month,custom'],
            'from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'cafe_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $range = $period->resolve($filters);
        $cafeId = isset($filters['cafe_id']) ? (int) $filters['cafe_id'] : null;
        $type = $filters['type'];
        $rows = match ($type) {
            'payments' => DB::table('payments')->join('orders', 'orders.id', '=', 'payments.order_id')->join('cafes', 'cafes.id', '=', 'orders.cafe_id')
                ->where(function (Builder $builder) use ($range): void {
                    $builder->where(function (Builder $paid) use ($range): void {
                        $paid->where('payments.status', 'paid')
                            ->whereBetween('payments.paid_at', [$range['startUtc'], $range['endUtc']]);
                    })->orWhere(function (Builder $unpaid) use ($range): void {
                        $unpaid->where('payments.status', '!=', 'paid')
                            ->whereBetween('payments.created_at', [$range['startUtc'], $range['endUtc']]);
                    });
                })->when($cafeId, fn (Builder $builder, int $id) => $builder->where('orders.cafe_id', $id))
                ->orderBy('payments.id')->limit(10001)->get(['orders.order_code', 'cafes.name as cafe', 'payments.method', 'payments.status', 'payments.amount', 'payments.paid_at']),
            'orders' => DB::table('orders')->join('cafes', 'cafes.id', '=', 'orders.cafe_id')->whereBetween('orders.ordered_at', [$range['startUtc'], $range['endUtc']])
                ->when($cafeId, fn (Builder $builder, int $id) => $builder->where('orders.cafe_id', $id))->orderBy('orders.id')->limit(10001)
                ->get(['orders.order_code', 'cafes.name as cafe', 'orders.order_type', 'orders.status', 'orders.total_amount', 'orders.ordered_at']),
            'reservations' => DB::table('reservations')->join('cafes', 'cafes.id', '=', 'reservations.cafe_id')->whereBetween('reservations.created_at', [$range['startUtc'], $range['endUtc']])
                ->when($cafeId, fn (Builder $builder, int $id) => $builder->where('reservations.cafe_id', $id))->orderBy('reservations.id')->limit(10001)
                ->get(['reservations.booking_code', 'cafes.name as cafe', 'reservations.reservation_date', 'reservations.time_slot', 'reservations.guests', 'reservations.status']),
            default => DB::table('pos_sessions')->join('cafes', 'cafes.id', '=', 'pos_sessions.cafe_id')->whereBetween('pos_sessions.opened_at', [$range['startUtc'], $range['endUtc']])
                ->when($cafeId, fn (Builder $builder, int $id) => $builder->where('pos_sessions.cafe_id', $id))->orderBy('pos_sessions.id')->limit(10001)
                ->get(['cafes.name as cafe', 'pos_sessions.terminal', 'pos_sessions.status', 'pos_sessions.opening_float', 'pos_sessions.closing_amount', 'pos_sessions.opened_at', 'pos_sessions.closed_at']),
        };
        abort_if($rows->count() > 10000, 422, 'Ekspor dibatasi maksimal 10.000 baris. Persempit periode atau pilih gerai.');

        $headers = match ($type) {
            'payments' => ['Kode order', 'Gerai', 'Metode', 'Status', 'Nominal', 'Dibayar pada'],
            'orders' => ['Kode order', 'Gerai', 'Jenis', 'Status', 'Nilai order', 'Waktu order'],
            'reservations' => ['Kode reservasi', 'Gerai', 'Tanggal', 'Slot', 'Jumlah tamu', 'Status'],
            default => ['Gerai', 'Terminal', 'Status', 'Saldo awal', 'Saldo akhir', 'Dibuka', 'Ditutup'],
        };

        return response()->streamDownload(function () use ($rows, $headers, $type): void {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, $headers, ',', '"', '\\');
            foreach ($rows as $row) {
                $values = array_values((array) $row);
                if ($type === 'payments') {
                    $values[4] = PosMoney::decimal(PosMoney::minorUnits((string) $row->amount));
                } elseif ($type === 'orders') {
                    $values[4] = PosMoney::decimal(PosMoney::minorUnits((string) $row->total_amount));
                }
                foreach ($values as $index => $value) {
                    if (is_string($value)) {
                        $value = preg_replace('/\A\xEF\xBB\xBF/u', '', $value) ?? $value;

                        if (preg_match('/^[\s\x00-\x1F]*[=+@\-]/u', $value) === 1) {
                            $values[$index] = "'".$value;
                        }
                    }
                }
                fputcsv($stream, $values, ',', '"', '\\');
            }
            fclose($stream);
        }, "cafefinder-{$type}-{$range['from']}-{$range['to']}.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** @param array{startUtc: CarbonImmutable, endUtc: CarbonImmutable, from: string, to: string} $range
     * @return array<string, list<array{date: string, value: int|string}>>
     */
    private function trends(array $range, ?int $cafeId): array
    {
        $countTrend = function (string $table, string $dateColumn, ?string $type = null) use ($range, $cafeId): array {
            $query = DB::table($table)->whereBetween($dateColumn, [$range['startUtc'], $range['endUtc']])
                ->when($cafeId && in_array($table, ['orders', 'reservations'], true), fn (Builder $builder) => $builder->where('cafe_id', $cafeId))
                ->when($cafeId && $table === 'cafes', fn (Builder $builder) => $builder->where('id', $cafeId));
            if ($type === 'visitor') {
                $query->whereNull('cashier_id')->whereNull('pos_session_id')->where(fn (Builder $builder) => $builder->whereNotNull('user_id')->orWhere('order_code', 'like', 'VIS-%'));
            } elseif ($type === 'pos') {
                $query->where(fn (Builder $builder) => $builder->whereNotNull('cashier_id')->orWhereNotNull('pos_session_id'));
            }
            $dateExpression = DB::getDriverName() === 'sqlite'
                ? "DATE($dateColumn, '+7 hours')"
                : "DATE(DATE_ADD($dateColumn, INTERVAL 7 HOUR))";

            return $query->selectRaw("$dateExpression as day, COUNT(*) as value")->groupBy('day')->orderBy('day')->get()
                ->map(fn (object $row): array => ['date' => (string) $row->day, 'value' => (int) $row->value])->all();
        };

        $payments = DB::table('payments')->join('orders', 'orders.id', '=', 'payments.order_id')
            ->where('payments.status', 'paid')->whereBetween('payments.paid_at', [$range['startUtc'], $range['endUtc']])
            ->when($cafeId, fn (Builder $builder, int $id) => $builder->where('orders.cafe_id', $id));
        $dayExpression = DB::getDriverName() === 'sqlite'
            ? "DATE(payments.paid_at, '+7 hours')"
            : 'DATE(DATE_ADD(payments.paid_at, INTERVAL 7 HOUR))';
        $dailyMinor = [];
        foreach ((clone $payments)->selectRaw("$dayExpression as day, payments.amount")->orderBy('day')->cursor() as $payment) {
            $dailyMinor[$payment->day] = ($dailyMinor[$payment->day] ?? 0) + PosMoney::minorUnits((string) $payment->amount);
        }

        return [
            'users' => $countTrend('users', 'created_at'), 'cafes' => $countTrend('cafes', 'created_at'),
            'visitorOrders' => $countTrend('orders', 'ordered_at', 'visitor'), 'posOrders' => $countTrend('orders', 'ordered_at', 'pos'),
            'reservations' => $countTrend('reservations', 'created_at'),
            'payments' => collect($dailyMinor)->map(fn (int $minor, string $date): array => ['date' => $date, 'value' => PosMoney::decimal($minor)])->values()->all(),
        ];
    }

    private function sumMinor(Builder $query, string $column): int
    {
        $total = 0;
        foreach ($query->selectRaw("$column as aggregate_value")->cursor() as $row) {
            $total += PosMoney::minorUnits((string) $row->aggregate_value);
        }

        return $total;
    }
}
