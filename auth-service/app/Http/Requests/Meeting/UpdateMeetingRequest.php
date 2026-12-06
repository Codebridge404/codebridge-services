<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-05
 * Task: Meeting Management Phase 2-4 Request Validation
 */

namespace App\Http\Requests\Meeting;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateMeetingRequest extends FormRequest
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
            'title' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'start_time' => ['sometimes', 'date'],
            'end_time' => ['sometimes', 'date', 'after:start_time'],
            'room_id' => ['sometimes', 'integer'],
            'meeting_link' => ['nullable', 'url:http,https', 'max:500'],
            'video_provider' => ['nullable', 'string', 'in:none,google_meet,zoom,ms_teams,custom'],
            'catering_budget' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'cost_center' => ['nullable', 'string', 'max:120'],
            'timezone' => ['nullable', 'string', 'max:64'],
        ];
    }
}
