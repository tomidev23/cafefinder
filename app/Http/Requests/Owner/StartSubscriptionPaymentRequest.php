<?php

namespace App\Http\Requests\Owner;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StartSubscriptionPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User && $this->user()->can('manage-subscription');
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'payment_method' => ['required', Rule::in(['qris', 'virtual_account'])],
            'idempotency_key' => ['required', 'string', 'min:16', 'max:100', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
        ];
    }
}
