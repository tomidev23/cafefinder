<?php

namespace App\Http\Requests;

use App\Services\Pos\PosMoney;
use Illuminate\Contracts\Validation\ValidationRule;

class PosCheckoutRequest extends PosHoldRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'uuid:4'],
            'payment_method' => ['required', 'string', 'in:cash'],
            'cash_confirmed' => ['required', 'accepted'],
            'cash_received' => ['bail', 'required', 'string', PosMoney::INPUT_RULE],
            'expected_total_minor' => ['required', 'integer', 'min:0', 'max:'.PosMoney::MAX_MINOR],
            'pos_session_id' => ['required', 'integer', 'min:1'],
            'held_order_id' => ['nullable', 'integer', 'min:1'],
            ...parent::rules(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'payment_method.in' => 'Checkout ini hanya menerima pembayaran tunai.',
            'cash_received.regex' => 'Masukkan nominal rupiah dengan paling banyak dua angka desimal.',
            'cash_confirmed.accepted' => 'Konfirmasikan uang tunai sudah diterima.',
        ];
    }
}
