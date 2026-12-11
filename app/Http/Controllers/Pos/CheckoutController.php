<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Requests\PosCheckoutRequest;
use App\Models\User;
use App\Services\Pos\PosCheckout;
use Illuminate\Http\JsonResponse;

class CheckoutController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(PosCheckoutRequest $request, PosCheckout $checkout): JsonResponse
    {
        $cashier = $request->user();

        if (! $cashier instanceof User || $cashier->cafe === null) {
            abort(403);
        }

        $result = $checkout->complete($cashier, $cashier->cafe, $request->validated());

        return response()->json($result, $result['replayed'] ? 200 : 201);
    }
}
