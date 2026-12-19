<?php

namespace App\Http\Requests\SmokeTest;

use App\Policies\SmokeTestPolicy;
use App\Services\SmokeTest\Readiness;
use App\Services\SmokeTest\SmokeWorkflow;
use App\Support\LogRedactor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class SmokeRequest extends FormRequest
{
    public array $abilities;

    public function authorize(SmokeTestPolicy $policy): bool
    {
        $this->abilities = $policy->abilities($this->user());
        // Changes to assignments and outcomes can share a PATCH. Require every applicable grant.
        $required = match ($this->route()->getActionMethod()) {
            'overview','environments','cases','suites','runs','show','results','download' => [],
            'createCase','updateCase','archive','createSuite','updateSuite' => ['manage'],
            'start' => $this->has('tester_id') && (int) $this->input('tester_id') !== $this->user()->id ? ['execute', 'assign'] : ['execute'],
            'finalize','retry','upload','comment' => ['execute'],
            'change' => array_merge($this->has('assignee_id') ? ['assign'] : [],
                $this->hasAny(['actual_result', 'reason', 'status', 'bug_reference', 'trace_id']) ? ['execute'] : []),
            'export' => ['export'],
            default => ['deny']
        };

        return ! array_diff(['view', ...$required], $this->abilities);
    }

    public function rules(): array
    {
        $method = $this->route()->getActionMethod();
        $version = ['version' => 'required|integer|min:1'];
        $environment = Rule::in(SmokeWorkflow::ENVIRONMENTS);
        $filters = ['search' => 'sometimes|string|max:120', 'per_page' => 'integer|min:1|max:200', 'page' => 'integer|min:1|max:100000',
            'environment' => ['sometimes', $environment], 'priority' => 'in:P0,P1', 'module' => 'string|max:80',
            'open' => 'boolean', 'assignee_id' => 'integer|min:1', 'status' => Rule::in(Readiness::STATUSES)];
        $staff = function ($attribute, $value, $fail) {
            if (! SmokeTestPolicy::staff()->where('u.id', $value)->exists()) {
                $fail('Choose an active platform staff member.');
            }
        };
        $ids = ['case_ids' => 'required|array|list|min:1|max:200', 'case_ids.*' => 'integer|min:1|distinct'];
        $edit = str_starts_with($method, 'update');
        $required = $edit ? 'sometimes|required' : 'required';

        return match ($method) {
            'cases','suites','runs','results' => $filters,
            'createCase','updateCase' => ($edit ? $version : []) + [
                'code' => $edit ? 'missing' : 'required|regex:/^SM-[0-9]{3,20}$/D|unique:smoke_test_cases,code',
                'module' => "$required|string|max:80", 'title' => "$required|string|max:255",
                'priority' => "$required|in:P0,P1", 'prerequisites' => "$required|string|max:3000",
                'steps' => "$required|array|list|min:1|max:30", 'steps.*' => 'required|string|max:500',
                'expected_result' => "$required|string|max:3000", 'cleanup' => "$required|string|max:2000",
                'environments' => "$required|array|list|min:1|max:2", 'environments.*' => ['distinct', $environment],
            ],
            'createSuite','updateSuite' => ($edit ? $version : []) + [
                'name' => [...explode('|', $required), 'string', 'max:120', Rule::unique('smoke_test_suites')->ignore((int) $this->route('suite'))],
                'case_ids' => ($edit ? 'sometimes|' : '').$ids['case_ids'], 'case_ids.*' => $ids['case_ids.*'],
            ],
            'start' => [
                'submission_id' => 'required|uuid|unique:smoke_test_runs,submission_id',
                'suite_id' => 'required_without:case_ids|prohibits:case_ids|integer|min:1',
                'case_ids' => 'required_without:suite_id|array|list|min:1|max:200', 'case_ids.*' => $ids['case_ids.*'],
                'tester_id' => ['bail', 'sometimes', 'integer', $staff], 'parent_id' => 'sometimes|integer|min:1',
                'branch' => ['required', 'string', 'max:160', 'regex:~^[a-zA-Z0-9][a-zA-Z0-9._/-]*$~D'],
                'commit_sha' => ['required', 'string', 'regex:/^[a-f0-9]{7,64}$/iD'], 'environment' => ['required', $environment],
            ],
            'change' => $version + [
                'status' => 'sometimes|required|string|in:in_progress,passed,failed,blocked,skipped',
                'actual_result' => 'nullable|string|max:4000', 'reason' => 'nullable|string|max:2000',
                'assignee_id' => ['bail', 'nullable', 'integer', $staff],
                'trace_id' => ['nullable', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_-]+$/D'],
                'bug_reference' => ['nullable', 'string', 'max:80', 'regex:~^#?[a-zA-Z0-9][a-zA-Z0-9._/-]*$~D'],
            ],
            'comment' => $version + ['body' => 'required|string|max:2000'],
            'upload' => $version + ['reviewed' => 'accepted', 'screenshot' => 'bail|required|file|max:4096|mimes:jpg,jpeg,png|dimensions:max_width=4096,max_height=4096'],
            'archive','finalize','retry' => $version,
            default => []
        };
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            foreach ($validator->validated() as $key => $value) {
                if (in_array($key, ['submission_id', 'commit_sha', 'case_ids', 'screenshot'], true)) {
                    continue;
                }
                foreach ((array) $value as $text) {
                    if (! is_string($text)) {
                        continue;
                    }
                    if ($this->sensitive($key, $text)) {
                        $validator->errors()->add($key, 'Remove credentials, personal data or unsafe content before saving.');
                        break;
                    }
                }
            }
        }];
    }

    private function sensitive(string $key, string $text): bool
    {
        $patterns = [
            '~\b(?:password|passwd|pwd|pin|authorization|cookie|(?:access[_ -]?|refresh[_ -]?)?token|secret|api[_ -]?key|x-app-key)["\x27]?\s*(?:[:=]|\bis\s)~i',
            '~\b(?:bearer|basic)\s+\S+|eyJ[\w-]+\.[\w-]+\.[\w-]+|(?:gh[pousr]_|github_pat_|sk_live_|sk_test_)\w+|-----BEGIN .*PRIVATE KEY~i',
            '~[^\s@]+@[^\s@]+\.\w+|<\s*script\b|://[^/\s:]+:[^/\s]+@~i',
        ];
        if (! in_array($key, ['code', 'trace_id', 'bug_reference', 'branch'], true)) {
            $patterns[] = '/(?<!\w)\+?(?:\d[ .()-]?){9,19}(?!\w)/';
        }
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text) !== 0) {
                return true;
            }
        }

        return LogRedactor::redactString($text) !== $text;
    }
}
