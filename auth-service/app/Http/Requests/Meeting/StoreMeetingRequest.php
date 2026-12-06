<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-05
 * Task: Meeting Management Phase 2-4 Request Validation
 */

namespace App\Http\Requests\Meeting;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreMeetingRequest extends FormRequest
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
            'room_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'start_time' => ['required', 'date'],
            'end_time' => ['required', 'date', 'after:start_time'],
            'meeting_type' => ['nullable', 'string'],
            'meeting_link' => ['nullable', 'url:http,https', 'max:500'],
            'virtual_link' => ['nullable', 'url:http,https', 'max:500'],
            'video_provider' => ['nullable', 'string', 'in:none,google_meet,zoom,ms_teams,custom'],
            'auto_provision_video' => ['nullable', 'boolean'],
            'catering_budget' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'catering_items' => ['nullable', 'array'],
            'catering_items.*.name' => ['required_with:catering_items', 'string', 'max:160'],
            'catering_items.*.quantity' => ['required_with:catering_items', 'integer', 'min:1', 'max:10000'],
            'catering_items.*.unit_price' => ['required_with:catering_items', 'numeric', 'min:0', 'max:100000'],
            'cost_center' => ['nullable', 'string', 'max:120'],
            'outlet_id' => ['nullable', 'integer'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'attendees' => ['nullable', 'array'],
            'materials' => ['nullable', 'array'],
            'materials.*.material_id' => ['required', 'integer', 'distinct', 'exists:meeting_materials,id'],
            'materials.*.quantity' => ['required', 'integer', 'min:1'],
            'attendees.*.user_id' => ['nullable', 'integer', 'exists:users,id'],
            'attendees.*.name' => ['nullable', 'string', 'max:255'],
            'attendees.*.email' => ['nullable', 'email'],
            'attendees.*.role' => ['nullable', 'string'],
            'staff_ids' => ['nullable', 'array'],
            'staff_ids.*' => ['integer', 'distinct', 'exists:meeting_staff,id'],
            'is_recurring' => ['nullable', 'boolean'],
            'recurrence_type' => ['nullable', 'string', 'in:none,daily,weekly,bi_weekly,monthly'],
            'occurrences_count' => ['nullable', 'integer', 'min:1', 'max:52'],
        ];
    }
}
