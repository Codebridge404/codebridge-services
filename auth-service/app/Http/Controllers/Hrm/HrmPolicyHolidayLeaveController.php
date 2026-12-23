<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-17
 * Task: HRM-Phase-1 - Policies (#10), Public Holidays (#20), and Leave Management (#5)
 */

namespace App\Http\Controllers\Hrm;

use App\Http\Controllers\Controller;
use App\Services\NotificationInboxService;
use App\Services\OrganizationApprovalRules;
use App\Services\UserAuthorizationService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class HrmPolicyHolidayLeaveController extends Controller
{
    private function requireTenantId(Request $request): ?int
    {
        $tid = $this->getTenantId($request);

        return ($tid !== null && $tid !== '' && $tid !== 'all') ? (int) $tid : null;
    }

    private function ensureDefaultSettings(int $tenantId): object
    {
        $row = DB::table('hrm_settings')->where('tenant_id', $tenantId)->first();
        if ($row) {
            return $row;
        }

        $now = now();
        DB::table('hrm_settings')->insertOrIgnore([
            'tenant_id' => $tenantId,
            'daily_work_hours' => 8.00,
            'grace_minutes' => 15,
            'weekday_ot_multiplier' => 1.50,
            'weekend_ot_multiplier' => 2.00,
            'holiday_ot_multiplier' => 2.00,
            'nssf_employee_rate' => 2.00,
            'nssf_employer_rate' => 4.60,
            'nssf_cap_khr' => 1200000.00,
            'exchange_rate_khr' => 4100.00,
            'leave_carry_over_max' => 5.00,
            'working_days' => json_encode(['mon', 'tue', 'wed', 'thu', 'fri']),
            'alert_channels' => json_encode(['in_app' => true, 'email' => false, 'telegram' => false]),
            'alert_rules' => json_encode([
                'leave_status' => true,
                'payslip_released' => true,
                'probation_reminder_days' => 14,
                'document_expiry_days' => 30,
            ]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return DB::table('hrm_settings')->where('tenant_id', $tenantId)->first();
    }

    private function formatSettings(object $row): array
    {
        return [
            'tenant_id' => (int) $row->tenant_id,
            'daily_work_hours' => (float) $row->daily_work_hours,
            'grace_minutes' => (int) $row->grace_minutes,
            'weekday_ot_multiplier' => (float) $row->weekday_ot_multiplier,
            'weekend_ot_multiplier' => (float) $row->weekend_ot_multiplier,
            'holiday_ot_multiplier' => (float) $row->holiday_ot_multiplier,
            'nssf_employee_rate' => (float) $row->nssf_employee_rate,
            'nssf_employer_rate' => (float) $row->nssf_employer_rate,
            'nssf_cap_khr' => (float) $row->nssf_cap_khr,
            'exchange_rate_khr' => (float) $row->exchange_rate_khr,
            'leave_carry_over_max' => (float) $row->leave_carry_over_max,
            'working_days' => json_decode((string) $row->working_days, true) ?: ['mon', 'tue', 'wed', 'thu', 'fri'],
            'alert_channels' => json_decode((string) $row->alert_channels, true) ?: ['in_app' => true, 'email' => false, 'telegram' => false],
            'alert_rules' => json_decode((string) $row->alert_rules, true) ?: [
                'leave_status' => true,
                'payslip_released' => true,
                'probation_reminder_days' => 14,
                'document_expiry_days' => 30,
            ],
        ];
    }

    public function getSettings(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->formatSettings($this->ensureDefaultSettings($tenantId)),
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $validated = $request->validate([
            'daily_work_hours' => ['sometimes', 'numeric', 'min:1', 'max:24'],
            'grace_minutes' => ['sometimes', 'integer', 'min:0', 'max:180'],
            'weekday_ot_multiplier' => ['sometimes', 'numeric', 'min:1', 'max:5'],
            'weekend_ot_multiplier' => ['sometimes', 'numeric', 'min:1', 'max:5'],
            'holiday_ot_multiplier' => ['sometimes', 'numeric', 'min:1', 'max:5'],
            'nssf_employee_rate' => ['sometimes', 'numeric', 'min:0', 'max:30'],
            'nssf_employer_rate' => ['sometimes', 'numeric', 'min:0', 'max:30'],
            'nssf_cap_khr' => ['sometimes', 'numeric', 'min:0'],
            'exchange_rate_khr' => ['sometimes', 'numeric', 'min:100'],
            'leave_carry_over_max' => ['sometimes', 'numeric', 'min:0', 'max:60'],
            'working_days' => ['sometimes', 'array'],
            'working_days.*' => ['in:mon,tue,wed,thu,fri,sat,sun'],
            'alert_channels' => ['sometimes', 'array'],
            'alert_rules' => ['sometimes', 'array'],
        ]);

        $this->ensureDefaultSettings($tenantId);

        $update = [];
        foreach (['daily_work_hours', 'grace_minutes', 'weekday_ot_multiplier', 'weekend_ot_multiplier', 'holiday_ot_multiplier', 'nssf_employee_rate', 'nssf_employer_rate', 'nssf_cap_khr', 'exchange_rate_khr', 'leave_carry_over_max'] as $col) {
            if (array_key_exists($col, $validated)) {
                $update[$col] = $validated[$col];
            }
        }
        foreach (['working_days', 'alert_channels', 'alert_rules'] as $jsonCol) {
            if (array_key_exists($jsonCol, $validated)) {
                $update[$jsonCol] = json_encode($validated[$jsonCol]);
            }
        }
        $update['updated_at'] = now();

        DB::table('hrm_settings')->where('tenant_id', $tenantId)->update($update);
        $this->recordAuditLog('hrm.settings.updated', 'hrm', 'hrm_settings', (string) $tenantId, $validated, null, $request->user()?->id, $request->user()?->name, $tenantId);

        return response()->json([
            'status' => 'success',
            'data' => $this->formatSettings($this->ensureDefaultSettings($tenantId)),
        ]);
    }

    // -------------------------------------------------------------------------
    // Public Holidays (#20)
    // -------------------------------------------------------------------------

    public function listHolidays(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $year = $request->query('year');
        $query = DB::table('hrm_holidays')->where('tenant_id', $tenantId)->orderBy('holiday_date');
        if ($year && is_numeric($year)) {
            $query->whereBetween('holiday_date', ["{$year}-01-01", "{$year}-12-31"]);
        }

        return response()->json(['status' => 'success', 'data' => $query->get()]);
    }

    public function storeHoliday(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'holiday_date' => ['required', 'date'],
            'outlet_id' => ['nullable', 'integer'],
            'is_recurring' => ['sometimes', 'boolean'],
            'country_code' => ['sometimes', 'string', 'max:10'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        if (! empty($validated['outlet_id'])) {
            $validOutlet = DB::table('outlets')->where('id', $validated['outlet_id'])->where('tenant_id', $tenantId)->exists();
            if (! $validOutlet) {
                return response()->json(['status' => 'error', 'message' => 'Outlet does not belong to this organization.'], 422);
            }
        }

        $now = now();
        $id = DB::table('hrm_holidays')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'outlet_id' => $validated['outlet_id'] ?? null,
            'name' => trim($validated['name']),
            'holiday_date' => Carbon::parse($validated['holiday_date'])->toDateString(),
            'is_recurring' => (bool) ($validated['is_recurring'] ?? false),
            'country_code' => strtoupper($validated['country_code'] ?? 'KH'),
            'notes' => $validated['notes'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('hrm_holidays')->find($id)], 201);
    }

    public function destroyHoliday(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $deleted = DB::table('hrm_holidays')->where('id', $id)->where('tenant_id', $tenantId)->delete();
        if (! $deleted) {
            return response()->json(['status' => 'error', 'message' => 'Holiday not found.'], 404);
        }

        return response()->json(['status' => 'success', 'message' => 'Holiday deleted.']);
    }

    public function importHolidayPreset(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2024', 'max:2035'],
            'country_code' => ['sometimes', 'string', 'in:KH'],
        ]);

        $year = (int) $validated['year'];
        $presets = [
            ['International New Year', "{$year}-01-01"],
            ['Victory Over Genocide Day', "{$year}-01-07"],
            ['International Women Day', "{$year}-03-08"],
            ['Khmer New Year (Day 1)', "{$year}-04-14"],
            ['Khmer New Year (Day 2)', "{$year}-04-15"],
            ['Khmer New Year (Day 3)', "{$year}-04-16"],
            ['International Labor Day', "{$year}-05-01"],
            ['King Sihamoni Birthday', "{$year}-05-14"],
            ['Queen Mother Birthday', "{$year}-06-18"],
            ['Constitutional Day', "{$year}-09-24"],
            ['Independence Day', "{$year}-11-09"],
        ];

        $inserted = 0;
        $now = now();
        foreach ($presets as [$name, $date]) {
            $exists = DB::table('hrm_holidays')
                ->where('tenant_id', $tenantId)
                ->where('holiday_date', $date)
                ->where('name', $name)
                ->exists();
            if (! $exists) {
                DB::table('hrm_holidays')->insert([
                    'uuid' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'name' => $name,
                    'holiday_date' => $date,
                    'is_recurring' => true,
                    'country_code' => 'KH',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $inserted++;
            }
        }

        return response()->json([
            'status' => 'success',
            'inserted' => $inserted,
            'data' => DB::table('hrm_holidays')
                ->where('tenant_id', $tenantId)
                ->whereBetween('holiday_date', ["{$year}-01-01", "{$year}-12-31"])
                ->orderBy('holiday_date')
                ->get(),
        ]);
    }

    // -------------------------------------------------------------------------
    // Leave Management (#5)
    // -------------------------------------------------------------------------

    public static function ensureDefaultLeaveTypes(int $tenantId): void
    {
        $exists = DB::table('hrm_leave_types')->where('tenant_id', $tenantId)->exists();
        if ($exists) {
            return;
        }

        $now = now();
        $defaults = [
            ['annual', 'Annual Leave', 18.00, true, false],
            ['sick', 'Sick Leave', 10.00, true, true],
            ['maternity', 'Maternity Leave', 90.00, true, true],
            ['unpaid', 'Unpaid Leave', 30.00, false, false],
        ];
        foreach ($defaults as [$code, $name, $days, $paid, $reqAttach]) {
            DB::table('hrm_leave_types')->insertOrIgnore([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'code' => $code,
                'name' => $name,
                'default_days' => $days,
                'is_paid' => $paid,
                'requires_attachment' => $reqAttach,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public static function ensureBalance(int $tenantId, int $employeeId, int $leaveTypeId, int $year): object
    {
        $bal = DB::table('hrm_leave_balances')
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->where('leave_type_id', $leaveTypeId)
            ->where('year', $year)
            ->first();

        if ($bal) {
            return $bal;
        }

        $type = DB::table('hrm_leave_types')->where('id', $leaveTypeId)->where('tenant_id', $tenantId)->first();
        $allocated = $type ? (float) $type->default_days : 0.0;
        $now = now();

        DB::table('hrm_leave_balances')->insertOrIgnore([
            'tenant_id' => $tenantId,
            'employee_id' => $employeeId,
            'leave_type_id' => $leaveTypeId,
            'year' => $year,
            'allocated_days' => $allocated,
            'carried_over_days' => 0,
            'used_days' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return DB::table('hrm_leave_balances')
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->where('leave_type_id', $leaveTypeId)
            ->where('year', $year)
            ->first();
    }

    public function listLeaveTypes(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        self::ensureDefaultLeaveTypes($tenantId);

        return response()->json([
            'status' => 'success',
            'data' => DB::table('hrm_leave_types')->where('tenant_id', $tenantId)->where('is_active', true)->orderBy('id')->get(),
        ]);
    }

    public function listLeaveBalances(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        self::ensureDefaultLeaveTypes($tenantId);
        $year = (int) ($request->query('year') ?: now()->year);
        $employeeId = $request->query('employee_id');

        $employees = DB::table('employees')
            ->where('tenant_id', $tenantId)
            ->where('status', '!=', 'terminated')
            ->when($employeeId, fn ($q) => $q->where('id', (int) $employeeId))
            ->get();

        $types = DB::table('hrm_leave_types')->where('tenant_id', $tenantId)->where('is_active', true)->get();
        $rows = [];
        foreach ($employees as $emp) {
            foreach ($types as $type) {
                $bal = self::ensureBalance($tenantId, (int) $emp->id, (int) $type->id, $year);
                $rows[] = [
                    'employee_id' => (int) $emp->id,
                    'employee_name' => trim($emp->first_name.' '.$emp->last_name),
                    'leave_type_id' => (int) $type->id,
                    'leave_type_code' => $type->code,
                    'leave_type_name' => $type->name,
                    'year' => $year,
                    'allocated_days' => (float) $bal->allocated_days,
                    'carried_over_days' => (float) $bal->carried_over_days,
                    'used_days' => (float) $bal->used_days,
                    'remaining_days' => round((float) $bal->allocated_days + (float) $bal->carried_over_days - (float) $bal->used_days, 2),
                ];
            }
        }

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function listLeaves(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $status = $request->query('status');
        $employeeId = $request->query('employee_id');

        $rows = DB::table('hrm_leave_requests as lr')
            ->join('employees as e', 'lr.employee_id', '=', 'e.id')
            ->join('hrm_leave_types as lt', 'lr.leave_type_id', '=', 'lt.id')
            ->leftJoin('users as rv', 'lr.reviewed_by', '=', 'rv.id')
            ->where('lr.tenant_id', $tenantId)
            ->when($status, fn ($q) => $q->where('lr.status', $status))
            ->when($employeeId, fn ($q) => $q->where('lr.employee_id', (int) $employeeId))
            ->orderByDesc('lr.created_at')
            ->select([
                'lr.*',
                'e.first_name',
                'e.last_name',
                'e.employee_code',
                'lt.name as leave_type_name',
                'lt.code as leave_type_code',
                'lt.is_paid',
                'rv.name as reviewer_name',
            ])
            ->get()
            ->map(function ($r) {
                $r->employee_name = trim(($r->first_name ?? '').' '.($r->last_name ?? ''));
                unset($r->first_name, $r->last_name);

                return $r;
            });

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function calculateLeaveDays(int $tenantId, Carbon $start, Carbon $end): float
    {
        $settings = $this->formatSettings($this->ensureDefaultSettings($tenantId));
        $workingDays = $settings['working_days'];
        $dayMap = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

        $holidays = DB::table('hrm_holidays')
            ->where('tenant_id', $tenantId)
            ->whereBetween('holiday_date', [$start->toDateString(), $end->toDateString()])
            ->pluck('holiday_date')
            ->flip();

        $count = 0;
        foreach (CarbonPeriod::create($start, $end) as $date) {
            $dow = $dayMap[$date->dayOfWeek];
            if (! in_array($dow, $workingDays, true)) {
                continue;
            }
            if ($holidays->has($date->toDateString())) {
                continue;
            }
            $count++;
        }

        return (float) $count;
    }

    public function storeLeave(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $validated = $request->validate([
            'employee_id' => ['required', 'integer'],
            'leave_type_id' => ['required', 'integer'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $employee = DB::table('employees')->where('id', $validated['employee_id'])->where('tenant_id', $tenantId)->first();
        if (! $employee) {
            return response()->json(['status' => 'error', 'message' => 'Employee not found in this organization.'], 404);
        }

        $leaveType = DB::table('hrm_leave_types')->where('id', $validated['leave_type_id'])->where('tenant_id', $tenantId)->where('is_active', true)->first();
        if (! $leaveType) {
            return response()->json(['status' => 'error', 'message' => 'Leave type not found.'], 404);
        }

        $start = Carbon::parse($validated['start_date'])->startOfDay();
        $end = Carbon::parse($validated['end_date'])->startOfDay();

        $totalDays = $this->calculateLeaveDays($tenantId, $start, $end);
        if ($totalDays <= 0) {
            return response()->json(['status' => 'error', 'message' => 'Selected date range contains no working days.'], 422);
        }

        self::ensureBalance($tenantId, (int) $employee->id, (int) $leaveType->id, $start->year);

        $result = DB::transaction(function () use ($tenantId, $employee, $leaveType, $start, $end, $totalDays, $validated) {
            $overlap = DB::table('hrm_leave_requests')
                ->where('tenant_id', $tenantId)
                ->where('employee_id', $employee->id)
                ->whereIn('status', ['pending', 'approved'])
                ->where('start_date', '<=', $end->toDateString())
                ->where('end_date', '>=', $start->toDateString())
                ->lockForUpdate()
                ->exists();

            if ($overlap) {
                return ['code' => 422, 'body' => ['status' => 'error', 'message' => 'This employee already has a pending or approved leave overlapping these dates.']];
            }

            $bal = DB::table('hrm_leave_balances')
                ->where('tenant_id', $tenantId)
                ->where('employee_id', $employee->id)
                ->where('leave_type_id', $leaveType->id)
                ->where('year', $start->year)
                ->lockForUpdate()
                ->first();

            $remaining = (float) ($bal->allocated_days ?? 0) + (float) ($bal->carried_over_days ?? 0) - (float) ($bal->used_days ?? 0);
            if ($leaveType->is_paid && $totalDays > $remaining) {
                return ['code' => 422, 'body' => [
                    'status' => 'error',
                    'message' => "Insufficient {$leaveType->name} balance ({$remaining} day(s) remaining, requested {$totalDays}).",
                ]];
            }

            $now = now();
            $id = DB::table('hrm_leave_requests')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'employee_id' => $employee->id,
                'leave_type_id' => $leaveType->id,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'total_days' => $totalDays,
                'reason' => $validated['reason'] ?? null,
                'status' => 'pending',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return ['code' => 201, 'body' => ['status' => 'success', 'data' => DB::table('hrm_leave_requests')->find($id)]];
        });

        return response()->json($result['body'], $result['code']);
    }

    public function approveLeave(Request $request, int $id): JsonResponse
    {
        return $this->reviewLeave($request, $id, 'approved');
    }

    public function rejectLeave(Request $request, int $id): JsonResponse
    {
        return $this->reviewLeave($request, $id, 'rejected');
    }

    private function reviewLeave(Request $request, int $id, string $targetStatus): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $validated = $request->validate([
            'review_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $actor = $request->user();

        $result = DB::transaction(function () use ($tenantId, $id, $targetStatus, $validated, $actor) {
            $req = DB::table('hrm_leave_requests')->where('id', $id)->where('tenant_id', $tenantId)->lockForUpdate()->first();
            if (! $req) {
                return ['code' => 404, 'body' => ['status' => 'error', 'message' => 'Leave request not found.']];
            }
            if ($req->status !== 'pending') {
                return ['code' => 422, 'body' => ['status' => 'error', 'message' => 'Only pending leave requests can be reviewed.']];
            }

            if ($targetStatus === 'approved') {
                $rule = app(OrganizationApprovalRules::class)->matching($tenantId, 'leave_requests', 0);
                if ($rule) {
                    $context = UserAuthorizationService::resolveAuthorizationContext($actor, null, $tenantId, true);
                    $role = $rule['required_role'];
                    abort_unless($context['authorized'] && in_array($role, $context['roles'], true), 403, 'Required leave approval role is missing.');
                    if ($rule['require_dual_approval']) {
                        if (! $req->first_approved_by || $req->first_approval_role !== $role
                            || ! $req->first_approved_at || Carbon::parse($req->first_approved_at)->lte(now()->subMinutes(30))) {
                            DB::table('hrm_leave_requests')->where('tenant_id', $tenantId)->where('id', $id)->update([
                                'first_approved_by' => $actor->id, 'first_approved_at' => now(),
                                'first_approval_role' => $role, 'updated_at' => now(),
                            ]);

                            return ['code' => 202, 'body' => ['status' => 'pending', 'message' => 'A second leave approver is required within 30 minutes.']];
                        }
                        abort_if((int) $req->first_approved_by === (int) $actor->id, 403, 'A different leave approver is required.');
                    }
                }
                $year = Carbon::parse($req->start_date)->year;
                self::ensureBalance($tenantId, (int) $req->employee_id, (int) $req->leave_type_id, $year);
                $bal = DB::table('hrm_leave_balances')
                    ->where('tenant_id', $tenantId)
                    ->where('employee_id', $req->employee_id)
                    ->where('leave_type_id', $req->leave_type_id)
                    ->where('year', $year)
                    ->lockForUpdate()
                    ->first();

                $leaveType = DB::table('hrm_leave_types')->where('id', $req->leave_type_id)->first();
                $remaining = (float) $bal->allocated_days + (float) $bal->carried_over_days - (float) $bal->used_days;
                if ($leaveType?->is_paid && (float) $req->total_days > $remaining) {
                    return ['code' => 422, 'body' => ['status' => 'error', 'message' => 'Insufficient leave balance at approval time.']];
                }

                DB::table('hrm_leave_balances')->where('id', $bal->id)->update([
                    'used_days' => round((float) $bal->used_days + (float) $req->total_days, 2),
                    'updated_at' => now(),
                ]);
            }

            DB::table('hrm_leave_requests')->where('id', $id)->update([
                'status' => $targetStatus,
                'reviewed_by' => $actor?->id,
                'reviewed_at' => now(),
                'review_notes' => $validated['review_notes'] ?? null,
                'updated_at' => now(),
            ]);

            return ['code' => 200, 'body' => ['status' => 'success', 'data' => DB::table('hrm_leave_requests')->find($id)]];
        });

        if ($result['code'] === 200) {
            $updated = $result['body']['data'];
            $emp = DB::table('employees')->where('id', $updated->employee_id)->first();
            if ($emp?->user_id) {
                NotificationInboxService::dispatch(
                    title: 'Leave request '.$targetStatus,
                    message: "Your leave request ({$updated->start_date} to {$updated->end_date}) has been {$targetStatus}.",
                    category: 'hrm',
                    severity: $targetStatus === 'approved' ? 'success' : 'warning',
                    tenantId: $tenantId,
                    userId: (int) $emp->user_id,
                    actionUrl: '/hrm/my-portal',
                    metadata: ['leave_request_id' => $updated->id]
                );
            }
            $this->recordAuditLog("hrm.leave.{$targetStatus}", 'hrm', 'hrm_leave_requests', (string) $id, ['notes' => $validated['review_notes'] ?? null], null, $actor?->id, $actor?->name, $tenantId);
        }

        return response()->json($result['body'], $result['code']);
    }

    public function cancelLeave(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $actor = $request->user();
        $isAdmin = UserAuthorizationService::hasPlatformSuperAdminRole($actor)
            || UserAuthorizationService::isTenantAdmin($actor, $tenantId)
            || UserAuthorizationService::isOutletManager($actor, $tenantId);

        $result = DB::transaction(function () use ($tenantId, $id, $actor, $isAdmin) {
            $req = DB::table('hrm_leave_requests')
                ->where('id', $id)
                ->where('tenant_id', $tenantId)
                ->lockForUpdate()
                ->first();
            if (! $req) {
                return ['code' => 404, 'body' => ['status' => 'error', 'message' => 'Leave request not found.']];
            }
            if (! in_array($req->status, ['pending', 'approved'], true)) {
                return ['code' => 422, 'body' => ['status' => 'error', 'message' => 'Only pending or approved leave requests can be cancelled.']];
            }
            if (! $isAdmin) {
                $emp = DB::table('employees')->where('id', $req->employee_id)->where('tenant_id', $tenantId)->first();
                if (! $emp || (int) $emp->user_id !== (int) $actor?->id) {
                    return ['code' => 403, 'body' => ['status' => 'error', 'message' => 'Forbidden.']];
                }
                if ($req->status !== 'pending') {
                    return ['code' => 403, 'body' => ['status' => 'error', 'message' => 'Only administrators or managers can cancel approved leave requests.']];
                }
                if (Carbon::parse($req->start_date)->toDateString() <= now()->toDateString()) {
                    return ['code' => 422, 'body' => ['status' => 'error', 'message' => 'Cannot cancel leave requests that have already started or passed.']];
                }
            }

            if ($req->status === 'approved' && Carbon::parse($req->start_date)->toDateString() <= now()->toDateString()) {
                return ['code' => 422, 'body' => ['status' => 'error', 'message' => 'Already-started or past approved leave requests cannot be cancelled.']];
            }

            if ($req->status === 'approved') {
                $year = Carbon::parse($req->start_date)->year;
                $bal = DB::table('hrm_leave_balances')
                    ->where('tenant_id', $tenantId)
                    ->where('employee_id', $req->employee_id)
                    ->where('leave_type_id', $req->leave_type_id)
                    ->where('year', $year)
                    ->lockForUpdate()
                    ->first();
                if ($bal) {
                    DB::table('hrm_leave_balances')
                        ->where('id', $bal->id)
                        ->where('tenant_id', $tenantId)
                        ->update([
                            'used_days' => max(0.0, round((float) $bal->used_days - (float) $req->total_days, 2)),
                            'updated_at' => now(),
                        ]);
                }
            }

            DB::table('hrm_leave_requests')
                ->where('id', $id)
                ->where('tenant_id', $tenantId)
                ->update(['status' => 'cancelled', 'updated_at' => now()]);

            return ['code' => 200, 'body' => ['status' => 'success', 'data' => DB::table('hrm_leave_requests')->find($id)]];
        });

        return response()->json($result['body'], $result['code']);
    }
}
