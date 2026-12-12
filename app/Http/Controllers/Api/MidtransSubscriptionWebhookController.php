<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MidtransSubscriptionWebhookHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MidtransSubscriptionWebhookController extends Controller
{
    public function __invoke(Request $request, MidtransSubscriptionWebhookHandler $handler): JsonResponse
    {
        $data = $request->validate([
            'order_id' => ['required', 'string', 'max:50'],
            'status_code' => ['required', 'string', 'max:10'],
            'gross_amount' => ['required', 'string', 'max:32', 'regex:/\A(?:0|[1-9][0-9]*)\.[0-9]{2}\z/'],
            'signature_key' => ['required', 'string', 'size:128'],
            'transaction_id' => ['nullable', 'string', 'max:100'],
            'transaction_status' => ['nullable', 'string', 'max:32'],
            'payment_type' => ['nullable', 'string', 'max:32'],
            'currency' => ['nullable', 'string', 'size:3'],
            'fraud_status' => ['nullable', 'string', 'max:32'],
            'settlement_time' => ['nullable', 'date_format:Y-m-d H:i:s'],
            'transaction_time' => ['nullable', 'date_format:Y-m-d H:i:s'],
        ]);

        $status = $handler->handle($data);

        return response()->json(['received' => $status === 200], $status);
    }
}
