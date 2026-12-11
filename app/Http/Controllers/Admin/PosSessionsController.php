<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\MonitoringPeriod;
use App\Services\Pos\PosMoney;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class PosSessionsController extends Controller
{
    public function index(Request $request, MonitoringPeriod $period): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'cafe_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'in:open,closed'],
            'period' => ['sometimes', 'in:today,7d,30d,month,custom'],
            'from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['sometimes', 'integer', 'between:1,100000'],
        ]);

        $range = $period->resolve($filters);
        $cafeId = isset($filters['cafe_id']) ? (int) $filters['cafe_id'] : null;
        $salesByShift = $this->salesByShift($range, $cafeId);
        $search = trim($filters['search'] ?? '');
        $sessionsForSummary = DB::table('pos_sessions')
            ->whereBetween('opened_at', [$range['startUtc'], $range['endUtc']])
            ->when($cafeId, fn (Builder $query, int $id) => $query->where('cafe_id', $id))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($search !== '', fn (Builder $query) => $query->whereExists(function (Builder $related) use ($search): void {
                $related->selectRaw('1')->from('cafes')->join('users as cashiers', 'cashiers.id', '=', 'pos_sessions.cashier_id')
                    ->whereColumn('cafes.id', 'pos_sessions.cafe_id')
                    ->where(fn (Builder $match) => $match->where('cafes.name', 'like', '%'.$search.'%')->orWhere('cashiers.name', 'like', '%'.$search.'%'));
            }));
        $summary = [
            'shifts' => 0, 'open' => 0, 'closed' => 0, 'transactions' => 0,
            'salesMinor' => 0, 'cashMinor' => 0, 'expectedOpenCashMinor' => 0,
        ];
        foreach ((clone $sessionsForSummary)->select(['id', 'status', 'opening_float', 'closing_amount'])->cursor() as $session) {
            $sessionSales = $salesByShift[(int) $session->id] ?? ['transactionCount' => 0, 'salesMinor' => 0, 'cashMinor' => 0];
            $summary['shifts']++;
            $summary[$session->status] = ($summary[$session->status] ?? 0) + 1;
            $summary['transactions'] += $sessionSales['transactionCount'];
            $summary['salesMinor'] += $sessionSales['salesMinor'];
            $summary['cashMinor'] += $sessionSales['cashMinor'];
            if ($session->status === 'open') {
                $summary['expectedOpenCashMinor'] += PosMoney::minorUnits((string) $session->opening_float) + $sessionSales['cashMinor'];
            }
        }

        $query = DB::table('pos_sessions')
            ->join('cafes', 'cafes.id', '=', 'pos_sessions.cafe_id')
            ->join('users as cashiers', 'cashiers.id', '=', 'pos_sessions.cashier_id')
            ->whereBetween('pos_sessions.opened_at', [$range['startUtc'], $range['endUtc']])
            ->when($cafeId, fn (Builder $query) => $query->where('pos_sessions.cafe_id', $cafeId))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('pos_sessions.status', $status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = '%'.$search.'%';
                $query->where(fn (Builder $search) => $search->where('cafes.name', 'like', $term)->orWhere('cashiers.name', 'like', $term));
            })
            ->select([
                'pos_sessions.id', 'pos_sessions.cafe_id', 'cafes.name as cafe_name',
                'pos_sessions.cashier_id', 'cashiers.name as cashier_name', 'pos_sessions.terminal',
                'pos_sessions.status', 'pos_sessions.opening_float', 'pos_sessions.closing_amount',
                'pos_sessions.opened_at', 'pos_sessions.closed_at',
            ])->orderByDesc('pos_sessions.opened_at')->orderByDesc('pos_sessions.id');

        $sessions = $query->paginate(20, ['*'], 'page', (int) ($filters['page'] ?? 1))->withQueryString();
        $sessions->through(fn (object $session): array => $this->presentSession($session, $salesByShift[(int) $session->id] ?? []));

        return Inertia::render('Admin/PosSessions/Index', [
            'sessions' => $sessions,
            'cafes' => DB::table('cafes')->orderBy('name')->get(['id', 'name']),
            'filters' => [
                ...$filters,
                'search' => trim($filters['search'] ?? ''),
                'cafe_id' => $filters['cafe_id'] ?? '',
                'status' => $filters['status'] ?? '',
                'period' => $filters['period'] ?? '30d',
                'from' => $range['from'],
                'to' => $range['to'],
            ],
            'summary' => [
                'shifts' => $summary['shifts'],
                'open' => $summary['open'],
                'closed' => $summary['closed'],
                'transactions' => $summary['transactions'],
                'salesAmount' => PosMoney::decimal($summary['salesMinor']),
                'cashAmount' => PosMoney::decimal($summary['cashMinor']),
                'expectedOpenCash' => PosMoney::decimal($summary['expectedOpenCashMinor']),
            ],
        ]);
    }

    public function show(int $session): Response
    {
        $record = DB::table('pos_sessions')->join('cafes', 'cafes.id', '=', 'pos_sessions.cafe_id')
            ->join('users as cashiers', 'cashiers.id', '=', 'pos_sessions.cashier_id')
            ->where('pos_sessions.id', $session)
            ->select([
                'pos_sessions.id', 'pos_sessions.cafe_id', 'cafes.name as cafe_name',
                'pos_sessions.cashier_id', 'cashiers.name as cashier_name', 'pos_sessions.terminal',
                'pos_sessions.status', 'pos_sessions.opening_float', 'pos_sessions.closing_amount',
                'pos_sessions.opened_at', 'pos_sessions.closed_at',
            ])->first();
        abort_unless($record, 404);

        $sales = $this->salesByShift(null, (int) $record->cafe_id, $session)[$session] ?? null;
        $sessionData = (object) [
            ...((array) $record),
            'transaction_count' => $sales['transactionCount'] ?? 0,
            'sales_amount' => $sales['salesMinor'] ?? 0,
            'cash_amount' => $sales['cashMinor'] ?? 0,
        ];

        $payments = DB::table('orders')->join('payments', 'payments.order_id', '=', 'orders.id')
            ->where('orders.pos_session_id', $session)->where('orders.cafe_id', $record->cafe_id)
            ->where('orders.cashier_id', $record->cashier_id)->where('orders.status', 'completed')->where('payments.status', 'paid')
            ->orderBy('payments.paid_at')->orderBy('payments.id')
            ->get(['orders.order_code', 'payments.method', 'payments.amount', 'payments.paid_at'])
            ->map(fn (object $payment): array => [
                'orderCode' => $payment->order_code,
                'method' => $payment->method,
                'amount' => PosMoney::decimal(PosMoney::minorUnits((string) $payment->amount)),
                'paidAt' => $payment->paid_at,
            ])->all();

        return Inertia::render('Admin/PosSessions/Show', [
            'session' => [...$this->presentSession($sessionData), 'terminal' => $record->terminal],
            'payments' => $payments,
        ]);
    }

    /** @param array{startUtc: CarbonImmutable, endUtc: CarbonImmutable}|null $range
     * @return array<int, array{transactionCount: int, salesMinor: int, cashMinor: int}>
     */
    private function salesByShift(?array $range, ?int $cafeId, ?int $sessionId = null): array
    {
        $sales = [];
        $lastOrderByShift = [];
        DB::table('pos_sessions')->join('orders', function (JoinClause $join): void {
            $join->on('orders.pos_session_id', '=', 'pos_sessions.id')
                ->on('orders.cafe_id', '=', 'pos_sessions.cafe_id')
                ->on('orders.cashier_id', '=', 'pos_sessions.cashier_id');
        })->join('payments', 'payments.order_id', '=', 'orders.id')
            ->when($range !== null, fn (Builder $query) => $query->whereBetween('pos_sessions.opened_at', [$range['startUtc'], $range['endUtc']]))
            ->when($cafeId, fn (Builder $query, int $id) => $query->where('pos_sessions.cafe_id', $id))
            ->when($sessionId, fn (Builder $query, int $id) => $query->where('pos_sessions.id', $id))
            ->where('orders.status', 'completed')->where('payments.status', 'paid')
            ->orderBy('pos_sessions.id')->orderBy('orders.id')->orderBy('payments.id')
            ->select(['pos_sessions.id as shift_id', 'orders.id as order_id', 'payments.method', 'payments.amount'])
            ->cursor()->each(function (object $payment) use (&$sales, &$lastOrderByShift): void {
                $shiftId = (int) $payment->shift_id;
                $sales[$shiftId] ??= ['transactionCount' => 0, 'salesMinor' => 0, 'cashMinor' => 0];
                if (($lastOrderByShift[$shiftId] ?? null) !== (int) $payment->order_id) {
                    $sales[$shiftId]['transactionCount']++;
                    $lastOrderByShift[$shiftId] = (int) $payment->order_id;
                }
                $amount = PosMoney::minorUnits((string) $payment->amount);
                $sales[$shiftId]['salesMinor'] += $amount;
                $sales[$shiftId]['cashMinor'] += $payment->method === 'cash' ? $amount : 0;
            });

        return $sales;
    }

    /** @return array<string, mixed> */
    private function presentSession(object $session, array $shiftSales = []): array
    {
        $opening = PosMoney::minorUnits((string) $session->opening_float);
        $sales = (int) ($shiftSales['salesMinor'] ?? $session->sales_amount ?? 0);
        $cash = (int) ($shiftSales['cashMinor'] ?? $session->cash_amount ?? 0);
        $expected = $opening + $cash;
        $actual = $session->closing_amount === null ? null : PosMoney::minorUnits((string) $session->closing_amount);

        return [
            'id' => (int) $session->id,
            'cafe' => $session->cafe_name,
            'cashier' => $session->cashier_name,
            'status' => $session->status,
            'openedAt' => $session->opened_at,
            'closedAt' => $session->closed_at,
            'transactionCount' => (int) ($shiftSales['transactionCount'] ?? $session->transaction_count ?? 0),
            'openingFloat' => PosMoney::decimal($opening),
            'salesAmount' => PosMoney::decimal($sales),
            'cashAmount' => PosMoney::decimal($cash),
            'expectedCash' => PosMoney::decimal($expected),
            'actualCash' => $actual === null ? null : PosMoney::decimal($actual),
            'variance' => $actual === null ? null : PosMoney::decimal($actual - $expected),
        ];
    }
}
