<?php

namespace App\Http\Requests\Owner;

use App\Enums\UserRole;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveDowngradePromotionSelectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->role === UserRole::OWNER_CAFFE->value
            && $user->deactivated_at === null && $user->hasVerifiedEmail();
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'schedule_key' => ['required', 'uuid'],
            'promotion_ids' => ['required', 'array', 'max:3'],
            'promotion_ids.*' => ['required', 'integer', 'min:1', 'distinct:strict', Rule::exists('cafe_promotions', 'id')],
        ];
    }
}
