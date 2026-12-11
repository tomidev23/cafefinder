<?php

namespace App\Http\Requests;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class VisitorReservationRequest extends FormRequest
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
            'table_id' => ['required', 'integer', 'min:1'],
            'reservation_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'time_slot' => ['required', 'regex:/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]-(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/'],
            'guests' => ['required', 'integer', 'between:1,100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
