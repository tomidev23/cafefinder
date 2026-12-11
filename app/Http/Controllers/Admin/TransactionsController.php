<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\MonitoringPeriod;
use App\Services\Pos\PosMoney;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class TransactionsController extends Controller
{
    public function index(Request $request, MonitoringPeriod $period): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'cafe_id' => ['nullable', 'integer', 'min:1'],
            'type' => ['nullable', 'in:pos,visitor'],
            'order_status' => ['nullable', 'in:held,pending,completed,served,cancelled,canceled'],
            'payment_status' => ['nullable', 'in:unpaid,pending,paid,failed,refunded,cancelled'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'period' => ['sometimes', 'in:today,7d,30d,month,custom'],
            'from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'sort' => ['sometimes', 'in:date,amount,status,cafe'],
            'direction' => ['sometimes', 'in:asc,desc'],
            'page' => ['sometimes', 'integer', 'between:1,100000'],
        ]);

        $range = $period->resolve($filters);
        $search = trim($filters['search'] ?? '');
        $cafeId = isset($filters['cafe_id']) ? (int) $filters['cafe_id'] : null;
        $type = $filters['type'] ?? null;
        $paymentTotals = $this->paymentTotals($range, $cafeId, $type);
        $query = DB::table('orders')
            ->join('cafes', 'cafes.id', '=', 'orders.cafe_id')
            ->leftJoin('users as cashiers', 'cashiers.id', '=', 'orders.cashier_id')
            ->whereBetween('orders.ordered_at', [$range['startUtc'], $range['endUtc']])
            ->when($cafeId, fn (Builder $query, int $id) => $query->where('orders.cafe_id', $id))
            ->when($search !== '', fn (Builder $query) => $query->where('orders.order_code', 'like', '%'.$search.'%'))
            ->when($filters['order_status'] ?? null, fn (Builder $query, string $status) => $query->where('orders.status', $status))
            ->when($type !== null, fn (Builder $query) => $this->whereType($query, $type))
            ->when($filters['payment_status'] ?? null, function (Builder $query, string $status): void {
                if ($status === 'unpaid') {
                    $query->whereNotExists(fn (Builder $payments) => $payments->selectRaw('1')->from('payments')->whereColumn('payments.order_id', 'orders.id'));

                    return;
                }

                $query->whereExists(fn (Builder $payments) => $payments->selectRaw('1')->from('payments')
                    ->whereColumn('payments.order_id', 'orders.id')->where('payments.status', $status));
            })
            ->when($filters['payment_method'] ?? null, fn (Builder $query, string $method) => $query->whereExists(
                fn (Builder $payments) => $payments->selectRaw('1')->from('payments')
                    ->whereColumn('payments.order_id', 'orders.id')->where('payments.method', $method),
            ))
            ->select([
                'orders.id', 'orders.cafe_id', 'cafes.name as cafe_name', 'orders.order_code', 'orders.order_type',
                'orders.status as order_status', 'orders.subtotal', 'orders.discount_amount', 'orders.tax_amount',
                'orders.total_amount', 'orders.ordered_at', 'orders.cashier_id', 'orders.pos_session_id', 'cashiers.name as cashier_name',
            ]);

        $sortColumns = [
            'date' => 'orders.ordered_at',
            'amount' => 'orders.total_amount',
            'status' => 'orders.status',
            'cafe' => 'cafes.name',
        ];
        $query->orderBy($sortColumns[$filters['sort'] ?? 'date'], $filters['direction'] ?? 'desc')
            ->orderByDesc('orders.id');

        $orders = $query->paginate(20, ['*'], 'page', (int) ($filters['page'] ?? 1))->withQueryString();
        $paymentData = $this->paymentsForOrders(collect($orders->items())->pluck('id')->map(fn (int|string $id): int => (int) $id)->all());
        $orders->through(fn (object $order): array => [
            'id' => (int) $order->id,
            'orderCode' => $order->order_code,
            'type' => $this->typeOf($order),
            'cafe' => $order->cafe_name,
            'cashier' => $order->cashier_name,
            'orderStatus' => $order->order_status,
            'paymentStatus' => ($paymentData[(int) $order->id]['paidCount'] ?? 0) > 0
                ? 'paid' : ($paymentData[(int) $order->id]['latestStatus'] ?? 'unpaid'),
            'paymentMethod' => $paymentData[(int) $order->id]['latestMethod'] ?? null,
            'paymentCount' => $paymentData[(int) $order->id]['count'] ?? 0,
            'paidAmount' => PosMoney::decimal($paymentData[(int) $order->id]['paidMinor'] ?? 0),
            'totalAmount' => PosMoney::decimal(PosMoney::minorUnits((string) $order->total_amount)),
            'orderedAt' => $order->ordered_at,
        ]);

        return Inertia::render('Admin/Transactions/Index', [
            'orders' => $orders,
            'cafes' => DB::table('cafes')->orderBy('name')->get(['id', 'name']),
            'paymentMethods' => DB::table('payments')->whereNotNull('method')->distinct()->orderBy('method')->pluck('method'),
            'filters' => [
                ...$filters,
                'search' => $search,
                'cafe_id' => $filters['cafe_id'] ?? '',
                'type' => $type ?? '',
                'period' => $filters['period'] ?? '30d',
                'from' => $range['from'],
                'to' => $range['to'],
                'sort' => $filters['sort'] ?? 'date',
                'direction' => $filters['direction'] ?? 'desc',
            ],
            'paymentSummary' => $paymentTotals,
        ]);
    }

    public function show(int $order): Response
    {
        $record = DB::table('orders')->join('cafes', 'cafes.id', '=', 'orders.cafe_id')
            ->leftJoin('users as cashiers', 'cashiers.id', '=', 'orders.cashier_id')
            ->where('orders.id', $order)
            ->select([
                'orders.id', 'orders.cafe_id', 'cafes.name as cafe_name', 'orders.order_code', 'orders.order_type',
                'orders.status as order_status', 'orders.subtotal', 'orders.discount_amount', 'orders.tax_amount',
                'orders.total_amount', 'orders.ordered_at', 'orders.cashier_id', 'cashiers.name as cashier_name',
                'orders.pos_session_id',
            ])->first();
        abort_unless($record, 404);

        $items = DB::table('order_items')->join('menu_items', 'menu_items.id', '=', 'order_items.menu_item_id')
            ->where('order_items.order_id', $order)
            ->orderBy('order_items.id')
            ->get([
                'menu_items.name as menu_name', 'order_items.quantity', 'order_items.unit_price', 'order_items.total_price',
            ])->map(fn (object $item): array => [
                'name' => $item->menu_name,
                'quantity' => (int) $item->quantity,
                'unitPrice' => PosMoney::decimal(PosMoney::minorUnits((string) $item->unit_price)),
                'totalPrice' => PosMoney::decimal(PosMoney::minorUnits((string) $item->total_price)),
            ])->all();

        $payments = DB::table('payments')->where('order_id', $order)->orderBy('id')
            ->get(['id', 'method', 'status', 'amount', 'paid_at', 'created_at'])
            ->map(fn (object $payment): array => [
                'id' => (int) $payment->id,
                'method' => $payment->method,
                'status' => $payment->status,
                'amount' => PosMoney::decimal(PosMoney::minorUnits((string) $payment->amount)),
                'paidAt' => $payment->paid_at,
                'createdAt' => $payment->created_at,
            ])->all();

        return Inertia::render('Admin/Transactions/Show', [
            'order' => [
                'id' => (int) $record->id,
                'orderCode' => $record->order_code,
                'type' => $this->typeOf($record),
                'status' => $record->order_status,
                'cafe' => ['id' => (int) $record->cafe_id, 'name' => $record->cafe_name],
                'cashier' => $record->cashier_name,
                'shiftId' => $record->pos_session_id === null ? null : (int) $record->pos_session_id,
                'orderedAt' => $record->ordered_at,
                'subtotal' => PosMoney::decimal(PosMoney::minorUnits((string) $record->subtotal)),
                'discount' => PosMoney::decimal(PosMoney::minorUnits((string) $record->discount_amount)),
                'tax' => PosMoney::decimal(PosMoney::minorUnits((string) $record->tax_amount)),
                'total' => PosMoney::decimal(PosMoney::minorUnits((string) $record->total_amount)),
                'items' => $items,
                'payments' => $payments,
            ],
        ]);
    }

    /** @param array{startUtc: CarbonImmutable, endUtc: CarbonImmutable} $range
     * @return array{count: int, amount: string}
     */
    private function paymentTotals(array $range, ?int $cafeId, ?string $type): array
    {
        $query = DB::table('payments')->join('orders', 'orders.id', '=', 'payments.order_id')
            ->where('payments.status', 'paid')->whereBetween('payments.paid_at', [$range['startUtc'], $range['endUtc']])
            ->when($cafeId, fn (Builder $query, int $id) => $query->where('orders.cafe_id', $id))
            ->when($type !== null, fn (Builder $query) => $this->whereType($query, $type));
        $count = (clone $query)->count('payments.id');
        $minor = 0;
        foreach ($query->select('payments.amount')->cursor() as $payment) {
            $minor += PosMoney::minorUnits((string) $payment->amount);
        }

        return ['count' => $count, 'amount' => PosMoney::decimal($minor)];
    }

    /** @param list<int> $orderIds
     * @return array<int, array{count: int, paidCount: int, paidMinor: int, latestStatus: string, latestMethod: string}>
     */
    private function paymentsForOrders(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $paymentData = [];
        foreach (DB::table('payments')->whereIn('order_id', $orderIds)->orderBy('order_id')->orderBy('id')
            ->get(['order_id', 'method', 'status', 'amount']) as $payment) {
            $orderId = (int) $payment->order_id;
            $paymentData[$orderId] ??= ['count' => 0, 'paidCount' => 0, 'paidMinor' => 0, 'latestStatus' => '', 'latestMethod' => ''];
            $paymentData[$orderId]['count']++;
            $paymentData[$orderId]['latestStatus'] = $payment->status;
            $paymentData[$orderId]['latestMethod'] = $payment->method;

            if ($payment->status === 'paid') {
                $paymentData[$orderId]['paidCount']++;
                $paymentData[$orderId]['paidMinor'] += PosMoney::minorUnits((string) $payment->amount);
            }
        }

        return $paymentData;
    }

    private function whereType(Builder $query, string $type): Builder
    {
        if ($type === 'pos') {
            return $query->where(fn (Builder $nested) => $nested->whereNotNull('orders.cashier_id')->orWhereNotNull('orders.pos_session_id'));
        }

        return $query->whereNull('orders.cashier_id')->whereNull('orders.pos_session_id')
            ->where(fn (Builder $nested) => $nested->whereNotNull('orders.user_id')->orWhere('orders.order_code', 'like', 'VIS-%'));
    }

    private function typeOf(object $order): string
    {
        return $order->cashier_id !== null || $order->pos_session_id !== null ? 'pos' : 'visitor';
    }
}
