<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreMerchantQrisInstrumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'image' => ['required', 'file', 'max:2048'],
            'merchantProfileId' => ['nullable', 'ulid'],
            'providerLabel' => ['required_without:merchantProfileId', 'nullable', 'string', 'max:100'],
            'registeredMerchantName' => ['required_without:merchantProfileId', 'nullable', 'string', 'max:160'],
            'outletLabel' => ['nullable', 'string', 'max:120'],
            'merchantIdentifier' => ['nullable', 'string', 'max:120'],
            'ownerDeclaration' => ['required', 'accepted'],
        ];
    }
}
