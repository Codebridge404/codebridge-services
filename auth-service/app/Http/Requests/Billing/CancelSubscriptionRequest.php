<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

class CancelSubscriptionRequest extends FormRequest
{
    public const ALLOWED_REASONS = [
        'too_expensive',
        'purchased_wrong_plan',
        'duplicate_payment',
        'missing_features',
        'technical_issues',
        'switching_platform',
        'no_longer_needed',
        'business_closed',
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
            'reason' => ['required', 'string', 'in:'.implode(',', self::ALLOWED_REASONS)],
            'feedback' => ['nullable', 'string', 'max:1000'],
            'confirm' => ['required', 'accepted'],
            'request_refund' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'confirm.accepted' => 'You must confirm the subscription cancellation before proceeding.',
            'reason.in' => 'Please select a valid cancellation reason.',
        ];
    }
}
