<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

class StoreRefundRequest extends FormRequest
{
    public const ALLOWED_REASONS = [
        'accidental_purchase',
        'duplicate_charge',
        'missing_features',
        'technical_issues',
        'not_as_expected',
        'other',
    ];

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
            'refund_type' => ['nullable', 'in:full,partial'],
            'requested_amount' => ['nullable', 'numeric', 'min:0.01'],
            'reason' => ['required', 'string', 'in:'.implode(',', self::ALLOWED_REASONS)],
            'details' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
