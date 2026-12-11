<?php

namespace App\Http\Controllers\Pos;

use App\Enums\PosPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\PosHoldRequest;
use App\Models\Cafe;
use App\Models\User;
use App\Services\Pos\PosCheckout;
use App\Services\Pos\PosMoney;
use App\Services\Pos\PosShifts;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class OperationsController extends Controller
{
    public function __construct(private PosCheckout $checkout, private PosShifts $shifts) {}

    public function heldOrders(Request $request): JsonResponse
    {
        [, $cafe] = $this->context($request);
        $request->validate(['page' => ['sometimes', 'integer', 'between:1,100000']]);
        $orders = DB::table('orders')->useWritePdo()->where('cafe_id', $cafe->id)->where('status', 'held')
            ->orderByDesc('id')->paginate(15, ['id', 'order_code', 'order_type', 'ordered_at', 'total_amount'])
            ->through(fn (object $order): array => [
                'id' => (int) $order->id,
                'orderCode' => $order->order_code,
                'orderType' => $order->order_type,
                'orderedAt' => $order->ordered_at,
                'totalMinor' => PosMoney::minorUnits((string) $order->total_amount),
            ]);

        return response()->json($orders);
    }

    public function hold(PosHoldRequest $request): JsonResponse
    {
        [$cashier, $cafe] = $this->context($request);

        return response()->json($this->checkout->hold($cashier, $cafe, $request->validated()), 201);
    }

    public function restore(Request $request, string $order): JsonResponse
    {
        [, $cafe] = $this->context($request);

        return response()->json($this->checkout->held($cafe, $this->identifier($order)));
    }

    public function recover(Request $request, string $reference): JsonResponse
    {
        [$cashier, $cafe] = $this->context($request);
        abort_if(Validator::make(['reference' => $reference], ['reference' => 'required|uuid:4'])->fails(), 404);

        $data = $request->validate(['held_order_id' => ['nullable', 'integer', 'min:1']]);
        $heldUnavailable = isset($data['held_order_id']) && ! DB::table('orders')->useWritePdo()
            ->where('id', $data['held_order_id'])->where('cafe_id', $cafe->id)->where('status', 'held')->exists();

        return response()->json([
            'heldUnavailable' => $heldUnavailable,
            'receipt' => $this->checkout->recover($cashier, $cafe, $reference),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function receipt(Request $request, string $order): JsonResponse
    {
        [, $cafe] = $this->context($request, PosPermission::RECEIPT);

        return response()->json(['receipt' => $this->checkout->reprint($cafe, $this->identifier($order))])
            ->header('Cache-Control', 'no-store, private');
    }

    public function history(Request $request): JsonResponse
    {
        [, $cafe] = $this->context($request);
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'between:1,100000'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'method' => ['nullable', 'in:cash,qris,card'],
            'status' => ['nullable', 'in:pending,paid,failed,refunded,cancelled'],
        ]);
        $latestPayment = DB::table('payments as latest')
            ->selectRaw('MAX(latest.id)')->whereColumn('latest.order_id', 'orders.id');

        $history = DB::table('orders')->useWritePdo()
            ->leftJoin('payments', fn ($join) => $join->where('payments.id', '=', $latestPayment))
            ->leftJoin('users as cashier', 'cashier.id', '=', 'orders.cashier_id')
            ->where('orders.cafe_id', $cafe->id)
            ->where('orders.status', '<>', 'held')
            ->where(function (Builder $query): void {
                $query->whereNotNull('orders.pos_session_id')
                    ->orWhereNotNull('orders.cashier_id')
                    ->orWhere('orders.order_code', 'like', 'POS-%');
            })
            ->when($filters['date'] ?? null, fn (Builder $query, string $date) => $query->whereDate('orders.ordered_at', $date))
            ->when($filters['method'] ?? null, fn (Builder $query, string $method) => $query->where('payments.method', $method))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('payments.status', $status))
            ->orderByDesc('orders.ordered_at')->orderByDesc('orders.id')
            ->paginate(15, [
                'orders.id', 'orders.order_code', 'orders.ordered_at', 'orders.status as order_status',
                'orders.total_amount', 'cashier.name as cashier_name', 'payments.method', 'payments.status as payment_status',
            ])
            ->through(fn (object $order): array => [
                'id' => (int) $order->id,
                'orderCode' => $order->order_code,
                'orderedAt' => $order->ordered_at,
                'cashier' => $order->cashier_name,
                'paymentMethod' => $order->method,
                'orderStatus' => $order->order_status,
                'paymentStatus' => $order->payment_status,
                'totalMinor' => PosMoney::minorUnits((string) $order->total_amount),
            ]);

        return response()->json($history);
    }

    public function shift(Request $request): JsonResponse
    {
        [$cashier, $cafe] = $this->context($request);
        $session = $this->shifts->active($cashier, $cafe);

        $lastClosed = $session === null ? $this->shifts->latestClosed($cashier, $cafe) : null;

        return response()->json([
            'shift' => $session === null ? null : $this->shifts->summary($session),
            'lastClosed' => $lastClosed === null ? null : $this->shifts->summary($lastClosed),
        ]);
    }

    public function openShift(Request $request): JsonResponse
    {
        [$cashier, $cafe] = $this->context($request);
        $data = $request->validate(['opening_float' => ['required', 'string', PosMoney::INPUT_RULE]]);

        return response()->json(['shift' => $this->shifts->open($cashier, $cafe, $data['opening_float'])]);
    }

    public function closeShift(Request $request, string $shift): JsonResponse
    {
        [$cashier, $cafe] = $this->context($request);
        $data = $request->validate(['counted_cash' => ['required', 'string', PosMoney::INPUT_RULE]]);

        return response()->json(['shift' => $this->shifts->close($cashier, $cafe, $this->identifier($shift), $data['counted_cash'])]);
    }

    private function identifier(string $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);

        return $id;
    }

    /** @return array{User, Cafe} */
    private function context(Request $request, PosPermission $permission = PosPermission::TRANSACTIONS): array
    {
        $cashier = $request->user();
        abort_unless($cashier instanceof User && $cashier->cafe !== null, 403);
        Gate::authorize('usePosPermission', [$cashier->cafe, $permission->value]);

        return [$cashier, $cashier->cafe];
    }
}
