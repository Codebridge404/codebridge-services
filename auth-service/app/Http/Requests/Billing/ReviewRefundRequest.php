<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

class ReviewRefundRequest extends FormRequest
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
        return [
            'approve' => ['required', 'boolean'],
            'approved_amount' => ['nullable', 'numeric', 'min:0.01'],
            'provider_reference' => ['required_if:approve,true', 'nullable', 'string', 'max:120'],
            'admin_notes' => ['nullable', 'string', 'max:1000'],
            'revoke_access' => ['nullable', 'boolean'],
        ];
    }
}
