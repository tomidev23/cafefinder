<?php

namespace App\Http\Requests;

use App\Enums\PosPermission;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class PosHoldRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User
            && $user->cafe !== null
            && Gate::forUser($user)->allows('usePosPermission', [$user->cafe, PosPermission::TRANSACTIONS->value]);
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'order_type' => ['required', 'string', 'in:dine-in,take-away,delivery'],
            'table_id' => ['nullable', 'integer', 'min:1', 'prohibited_unless:order_type,dine-in'],
            'note' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'items.*' => ['required', 'array'],
            'items.*.menu_item_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'between:1,99'],
        ];
    }
}
