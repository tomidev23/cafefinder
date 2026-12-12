<?php

namespace App\Http\Requests\Owner;

use App\Enums\BillingInterval;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IssueSubscriptionInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User && $this->user()->can('manage-subscription');
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'plan_slug' => ['required', 'string', 'max:64', 'exists:subscription_plans,slug'],
            'billing_interval' => ['required', Rule::enum(BillingInterval::class)],
            'idempotency_key' => ['required', 'string', 'min:16', 'max:100', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
        ];
    }
}
