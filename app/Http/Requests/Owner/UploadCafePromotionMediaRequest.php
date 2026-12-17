<?php

namespace App\Http\Requests\Owner;

use App\Models\CafePromotion;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UploadCafePromotionMediaRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $promotion = $this->route('promotion');

        return $promotion instanceof CafePromotion
            && ($this->user()?->can('update', $promotion) ?? false);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'image' => ['required', 'file', 'max:2048'],
            'cafe_id' => ['prohibited'],
            'media_asset_id' => ['prohibited'],
            'media_id' => ['prohibited'],
            'purpose' => ['prohibited'],
            'disk' => ['prohibited'],
            'object_key' => ['prohibited'],
            'media_path' => ['prohibited'],
        ];
    }
}
