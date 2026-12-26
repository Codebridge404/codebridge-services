<?php

namespace App\Http\Requests\Auth;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SendVerificationLinkRequest extends FormRequest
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
            /**
             * The email address of the account to receive the verification link.
             * (Optional if authenticated via Bearer token, required if unauthenticated).
             *
             * @example admin@codebridge.dev
             */
            'email' => [$this->user() ? 'nullable' : 'required', 'string', 'email', 'max:254'],

            /**
             * Whether to immediately dispatch the verification email (default: true).
             *
             * @example true
             */
            'send_mail' => ['nullable', 'boolean'],
        ];
    }
}
