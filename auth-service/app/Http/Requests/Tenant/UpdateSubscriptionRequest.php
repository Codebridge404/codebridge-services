<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateSubscriptionRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'plan_name' => ['required', 'string'],
            'price' => ['required', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'billing_cycle' => ['required', 'in:monthly,quarterly,yearly,annual'],
            'expires_at' => ['nullable', 'date'],
            'client_tier' => ['nullable', 'string', 'max:60', 'exists:client_tiers,code'],
            'max_outlets' => ['nullable', 'integer', 'min:1'],
            'max_registers' => ['nullable', 'integer', 'min:1'],
            'max_users' => ['nullable', 'integer', 'min:1'],
            'module_keys' => ['nullable', 'array'],
            'module_keys.*' => ['string', 'exists:platform_modules,id'],
            'sync_modules' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
