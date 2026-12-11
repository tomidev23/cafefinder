<?php

namespace App\Http\Requests;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class VisitorOrderRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User
            && $user->role === UserRole::VISITOR->value
            && $user->deactivated_at === null
            && $user->hasVerifiedEmail();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'cafe_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'uuid:4'],
            'payment_method' => ['required', 'in:cash_on_site'],
            'order_type' => ['required', 'in:dine-in,take-away'],
            'table_id' => ['nullable', 'integer', 'min:1', 'required_if:order_type,dine-in', 'prohibited_unless:order_type,dine-in'],
            'note' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'items.*' => ['required', 'array'],
            'items.*.menu_item_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'between:1,99'],
        ];
    }
}
