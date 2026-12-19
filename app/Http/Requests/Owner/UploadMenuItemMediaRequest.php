<?php

namespace App\Http\Requests\Owner;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UploadMenuItemMediaRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $owner = $this->user();

        return $owner instanceof User
            && $owner->role === UserRole::OWNER_CAFFE->value
            && $owner->deactivated_at === null
            && $owner->hasVerifiedEmail()
            && $owner->ownedCafe()->exists();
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
            'menu_item_id' => ['prohibited'],
            'image_media_id' => ['prohibited'],
            'media_asset_id' => ['prohibited'],
            'purpose' => ['prohibited'],
            'disk' => ['prohibited'],
            'object_key' => ['prohibited'],
            'path' => ['prohibited'],
            'media_path' => ['prohibited'],
        ];
    }
}
