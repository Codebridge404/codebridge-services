<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

class AddonCheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isCheckout = str_ends_with($this->path(), '/checkout');

        return [
            'provider_account_id' => $isCheckout ? ['required', 'integer'] : ['nullable', 'integer'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.addon_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:500'],
        ];
    }
}
