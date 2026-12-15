<?php

namespace App\Http\Controllers\Visitor;

use App\Http\Controllers\Controller;
use App\Http\Requests\VisitorOrderRequest;
use App\Models\Cafe;
use App\Models\User;
use App\Services\Cafe\PublicCafePageData;
use App\Services\VisitorOrders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function store(VisitorOrderRequest $request, VisitorOrders $orders): JsonResponse
    {
        $visitor = $request->user();
        abort_unless($visitor instanceof User, 401);

        $result = $orders->place($visitor, $request->validated());

        return response()->json($result, $result['replayed'] ? 200 : 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function index(Request $request): JsonResponse
    {
        $visitor = $this->visitor($request);
        $request->validate(['page' => ['sometimes', 'integer', 'between:1,100000']]);

        $orders = DB::table('orders')->useWritePdo()->where('orders.user_id', $visitor->id)
            ->leftJoin('cafes', 'cafes.id', '=', 'orders.cafe_id')
            ->select([
                'orders.id', 'orders.cafe_id', 'orders.order_code', 'orders.order_type', 'orders.status',
                'orders.subtotal', 'orders.discount_amount', 'orders.tax_amount', 'orders.total_amount',
                'orders.ordered_at', 'cafes.name as cafe_name', 'cafes.area as cafe_area',
            ])
            ->addSelect(['payment_status' => DB::table('payments')->select('status')
                ->whereColumn('payments.order_id', 'orders.id')->orderByDesc('payments.id')->limit(1)])
            ->orderByDesc('orders.ordered_at')->orderByDesc('orders.id')
            ->paginate(15);

        return response()->json($orders)->header('Cache-Control', 'no-store, private');
    }

    public function catalog(Request $request, Cafe $cafe, PublicCafePageData $pageData): JsonResponse
    {
        $this->visitor($request);
        abort_unless($cafe->canReceiveNewOperations() && $cafe->is_open, 404);

        return response()->json($pageData->orderCatalog($cafe))
            ->header('Cache-Control', 'no-store, private');
    }

    public function show(Request $request, int $order): JsonResponse
    {
        $visitor = $this->visitor($request);
        $record = DB::table('orders')->useWritePdo()->where('user_id', $visitor->id)
            ->select(['id', 'cafe_id', 'table_id', 'order_code', 'order_type', 'status',
                'subtotal', 'discount_amount', 'tax_amount', 'total_amount', 'note', 'ordered_at'])
            ->addSelect(['payment_status' => DB::table('payments')->select('status')
                ->whereColumn('payments.order_id', 'orders.id')->orderByDesc('payments.id')->limit(1)])
            ->find($order);
        abort_unless($record, 404);

        $items = DB::table('order_items')->where('order_id', $record->id)
            ->get(['menu_item_id', 'quantity', 'unit_price', 'total_price']);

        return response()->json(['order' => $record, 'items' => $items])
            ->header('Cache-Control', 'no-store, private');
    }

    public function recover(Request $request, string $reference, VisitorOrders $orders): JsonResponse
    {
        $visitor = $this->visitor($request);
        $data = $request->validate(['cafe_id' => ['required', 'integer', 'min:1']]);
        abort_unless(preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $reference) === 1, 404);
        $code = $orders->codeFor($visitor, (int) $data['cafe_id'], $reference);
        $record = DB::table('orders')->useWritePdo()->where('user_id', $visitor->id)
            ->where('cafe_id', $data['cafe_id'])->where('order_code', $code)
            ->select(['id', 'order_code', 'status', 'subtotal', 'tax_amount', 'total_amount'])
            ->addSelect(['payment_status' => DB::table('payments')->select('status')
                ->whereColumn('payments.order_id', 'orders.id')->orderByDesc('payments.id')->limit(1)])
            ->first();
        abort_unless($record, 404);

        return response()->json(['order' => $record])->header('Cache-Control', 'no-store, private');
    }

    private function visitor(Request $request): User
    {
        $visitor = $request->user();
        abort_unless($visitor instanceof User && $visitor->role === 'visitor'
            && $visitor->deactivated_at === null && $visitor->hasVerifiedEmail(), 403);

        return $visitor;
    }
}
