<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-17
 * Task: HRM-Phase-5 - Employee Self-Service (#17), Performance Appraisals (#21), and HR Alerts (#22)
 */

namespace App\Http\Controllers\Hrm;

use App\Http\Controllers\Controller;
use App\Services\Hrm\HrmPayrollCalculator;
use App\Services\NotificationInboxService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class HrmEssAndReviewController extends Controller
{
    private function requireTenantId(Request $request): ?int
    {
        $tid = $this->getTenantId($request);

        return ($tid !== null && $tid !== '' && $tid !== 'all') ? (int) $tid : null;
    }

    private function resolveOwnEmployee(Request $request, int $tenantId): ?object
    {
        $user = $request->user();
        if (! $user) {
            return null;
        }

        return DB::table('employees')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $user->id)
            ->first();
    }

    // -------------------------------------------------------------------------
    // #17 Employee Self-Service (ESS) Portal APIs
    // -------------------------------------------------------------------------

    public function myProfile(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $emp = $this->resolveOwnEmployee($request, $tenantId);
        if (! $emp) {
            return response()->json(['status' => 'success', 'data' => null]);
        }

        $dept = $emp->department_id ? DB::table('departments')->where('id', $emp->department_id)->where('tenant_id', $tenantId)->first(['id', 'name']) : null;
        $outlet = $emp->outlet_id ? DB::table('outlets')->where('id', $emp->outlet_id)->where('tenant_id', $tenantId)->first(['id', 'name']) : null;

        return response()->json([
            'status' => 'success',
            'data' => [
                'employee' => $emp,
                'department' => $dept,
                'outlet' => $outlet,
                'probation_days_remaining' => $this->probationDaysRemaining($emp),
            ],
        ]);
    }

    public function myPayslips(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $emp = $this->resolveOwnEmployee($request, $tenantId);
        if (! $emp) {
            return response()->json(['status' => 'success', 'data' => []]);
        }

        $slips = DB::table('hrm_payroll_slips as s')
            ->join('hrm_payroll_runs as r', 's.payroll_run_id', '=', 'r.id')
            ->where('s.tenant_id', $tenantId)
            ->where('s.employee_id', $emp->id)
            ->whereIn('s.status', ['approved', 'paid'])
            ->orderByDesc('r.period_start')
            ->select(['s.*', 'r.label as run_label', 'r.currency', 'r.period_start', 'r.period_end', 'r.pay_date'])
            ->get();

        return response()->json(['status' => 'success', 'data' => $slips]);
    }

    public function myPayslipHtml(Request $request, int $id)
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $emp = $this->resolveOwnEmployee($request, $tenantId);
        if (! $emp) {
            return response()->json(['status' => 'error', 'message' => 'Employee profile not found.'], 404);
        }

        $slip = DB::table('hrm_payroll_slips')
            ->where('id', $id)
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $emp->id)
            ->whereIn('status', ['approved', 'paid'])
            ->first();

        if (! $slip) {
            return response()->json(['status' => 'error', 'message' => 'Payslip not found.'], 404);
        }

        $run = DB::table('hrm_payroll_runs')->where('id', $slip->payroll_run_id)->first();
        $tenant = DB::table('tenants')->where('id', $tenantId)->first();

        return response(HrmPayrollCalculator::renderPayslipHtml($slip, $run, $emp, $tenant?->name), 200)
            ->header('Content-Type', 'text/html; charset=UTF-8');
    }

    public function myLeaveBalance(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $emp = $this->resolveOwnEmployee($request, $tenantId);
        if (! $emp) {
            return response()->json(['status' => 'success', 'data' => []]);
        }

        HrmPolicyHolidayLeaveController::ensureDefaultLeaveTypes($tenantId);
        $year = (int) ($request->query('year') ?: now()->year);
        $types = DB::table('hrm_leave_types')->where('tenant_id', $tenantId)->where('is_active', true)->get();

        $rows = [];
        foreach ($types as $t) {
            $bal = HrmPolicyHolidayLeaveController::ensureBalance($tenantId, (int) $emp->id, (int) $t->id, $year);
            $rows[] = [
                'leave_type_id' => (int) $t->id,
                'code' => $t->code,
                'name' => $t->name,
                'allocated_days' => (float) $bal->allocated_days,
                'carried_over_days' => (float) $bal->carried_over_days,
                'used_days' => (float) $bal->used_days,
                'remaining_days' => round((float) $bal->allocated_days + (float) $bal->carried_over_days - (float) $bal->used_days, 2),
            ];
        }

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function myLeaves(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $emp = $this->resolveOwnEmployee($request, $tenantId);
        if (! $emp) {
            return response()->json(['status' => 'success', 'data' => []]);
        }

        $rows = DB::table('hrm_leave_requests as lr')
            ->join('hrm_leave_types as lt', 'lr.leave_type_id', '=', 'lt.id')
            ->where('lr.tenant_id', $tenantId)
            ->where('lr.employee_id', $emp->id)
            ->orderByDesc('lr.created_at')
            ->select(['lr.*', 'lt.name as leave_type_name', 'lt.code as leave_type_code'])
            ->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function submitMyLeave(Request $request, HrmPolicyHolidayLeaveController $leaveController): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $emp = $this->resolveOwnEmployee($request, $tenantId);
        if (! $emp) {
            return response()->json(['status' => 'error', 'message' => 'Your user account is not linked to an employee profile.'], 422);
        }

        $request->merge(['employee_id' => (int) $emp->id]);

        return $leaveController->storeLeave($request);
    }

    // -------------------------------------------------------------------------
    // #21 Performance Appraisals & Probation Tracking
    // -------------------------------------------------------------------------

    private function probationDaysRemaining(object $emp): ?int
    {
        $end = $emp->probation_ends_at
            ? Carbon::parse($emp->probation_ends_at)->startOfDay()
            : ($emp->hire_date ? Carbon::parse($emp->hire_date)->addDays(90)->startOfDay() : null);

        if (! $end) {
            return null;
        }

        $diff = (int) now()->startOfDay()->diffInDays($end, false);

        return $diff >= 0 ? $diff : 0;
    }

    public function listReviews(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $employeeId = $request->query('employee_id');
        $rows = DB::table('hrm_reviews as r')
            ->join('employees as e', 'r.employee_id', '=', 'e.id')
            ->leftJoin('users as rv', 'r.reviewer_id', '=', 'rv.id')
            ->where('r.tenant_id', $tenantId)
            ->when($employeeId, fn ($q) => $q->where('r.employee_id', (int) $employeeId))
            ->orderByDesc('r.review_date')
            ->select(['r.*', 'e.first_name', 'e.last_name', 'e.employee_code', 'rv.name as reviewer_name'])
            ->get()
            ->map(function ($r) {
                $r->employee_name = trim(($r->first_name ?? '').' '.($r->last_name ?? ''));
                unset($r->first_name, $r->last_name);
                $r->kpi_scores = json_decode((string) $r->kpi_scores, true) ?: [];

                return $r;
            });

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function storeReview(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $validated = $request->validate([
            'employee_id' => ['required', 'integer'],
            'review_type' => ['required', 'in:probation,quarterly,annual,ad_hoc'],
            'period_label' => ['required', 'string', 'max:80'],
            'review_date' => ['required', 'date'],
            'overall_score' => ['required', 'numeric', 'min:0', 'max:5'],
            'kpi_scores' => ['sometimes', 'array'],
            'strengths' => ['nullable', 'string', 'max:2000'],
            'improvements' => ['nullable', 'string', 'max:2000'],
            'salary_recommendation' => ['nullable', 'numeric', 'min:0'],
            'status' => ['sometimes', 'in:draft,submitted,acknowledged'],
        ]);

        if (! DB::table('employees')->where('id', $validated['employee_id'])->where('tenant_id', $tenantId)->exists()) {
            return response()->json(['status' => 'error', 'message' => 'Employee not found.'], 404);
        }

        $now = now();
        $id = DB::table('hrm_reviews')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'employee_id' => $validated['employee_id'],
            'reviewer_id' => $request->user()?->id,
            'review_type' => $validated['review_type'],
            'period_label' => trim($validated['period_label']),
            'review_date' => Carbon::parse($validated['review_date'])->toDateString(),
            'overall_score' => round((float) $validated['overall_score'], 2),
            'kpi_scores' => json_encode($validated['kpi_scores'] ?? []),
            'strengths' => $validated['strengths'] ?? null,
            'improvements' => $validated['improvements'] ?? null,
            'salary_recommendation' => $validated['salary_recommendation'] ?? null,
            'status' => $validated['status'] ?? 'submitted',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('hrm_reviews')->find($id)], 201);
    }

    public function updateReview(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        if (! DB::table('hrm_reviews')->where('id', $id)->where('tenant_id', $tenantId)->exists()) {
            return response()->json(['status' => 'error', 'message' => 'Review not found.'], 404);
        }

        $validated = $request->validate([
            'overall_score' => ['sometimes', 'numeric', 'min:0', 'max:5'],
            'strengths' => ['nullable', 'string', 'max:2000'],
            'improvements' => ['nullable', 'string', 'max:2000'],
            'salary_recommendation' => ['nullable', 'numeric', 'min:0'],
            'status' => ['sometimes', 'in:draft,submitted,acknowledged'],
        ]);

        DB::table('hrm_reviews')->where('id', $id)->update(array_merge($validated, ['updated_at' => now()]));

        return response()->json(['status' => 'success', 'data' => DB::table('hrm_reviews')->find($id)]);
    }

    // -------------------------------------------------------------------------
    // #22 Dispatch HR Expiring Contract / Probation Alerts
    // -------------------------------------------------------------------------

    public function dispatchExpiringAlerts(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $settings = DB::table('hrm_settings')->where('tenant_id', $tenantId)->first();
        $alertChannels = isset($settings->alert_channels)
            ? (json_decode((string) $settings->alert_channels, true) ?: ['in_app' => true])
            : ['in_app' => true];
        $alertRules = isset($settings->alert_rules)
            ? (json_decode((string) $settings->alert_rules, true) ?: [])
            : [];

        if (array_key_exists('in_app', $alertChannels) && ! (bool) $alertChannels['in_app']) {
            return response()->json(['status' => 'success', 'data' => ['alerts_dispatched' => 0]]);
        }

        $docDays = max(1, (int) ($alertRules['document_expiry_days'] ?? 30));
        $probDays = max(1, (int) ($alertRules['probation_reminder_days'] ?? 14));

        $recentKeys = [];
        if (Schema::hasTable('user_notifications')) {
            $recent = DB::table('user_notifications')
                ->where('tenant_id', $tenantId)
                ->where('category', 'hrm')
                ->where('created_at', '>=', now()->subHours(24))
                ->pluck('metadata');
            foreach ($recent as $rawMeta) {
                $meta = is_string($rawMeta) ? json_decode($rawMeta, true) : null;
                if (! empty($meta['alert_key'])) {
                    $recentKeys[(string) $meta['alert_key']] = true;
                } elseif (! empty($meta['document_id'])) {
                    $recentKeys['doc:'.$meta['document_id']] = true;
                }
            }
        }

        $today = now()->toDateString();
        $docCutoff = now()->addDays($docDays)->toDateString();

        $expiringDocs = DB::table('hrm_documents as d')
            ->join('employees as e', 'd.employee_id', '=', 'e.id')
            ->where('d.tenant_id', $tenantId)
            ->whereBetween('d.expires_at', [$today, $docCutoff])
            ->get(['d.id', 'd.title', 'd.expires_at', 'e.first_name', 'e.last_name']);

        $sent = 0;
        foreach ($expiringDocs as $doc) {
            $alertKey = "doc:{$doc->id}";
            if (isset($recentKeys[$alertKey])) {
                continue;
            }
            $name = trim($doc->first_name.' '.$doc->last_name);
            NotificationInboxService::dispatch(
                title: "HR Document expiring: {$doc->title}",
                message: "{$name}'s document ({$doc->title}) expires on {$doc->expires_at}.",
                category: 'hrm',
                severity: 'warning',
                tenantId: $tenantId,
                targetRole: 'organization',
                actionUrl: '/hrm/documents',
                metadata: ['document_id' => $doc->id, 'alert_key' => $alertKey]
            );
            $recentKeys[$alertKey] = true;
            $sent++;
        }

        $probCol = null;
        foreach (['probation_ends_at', 'probation_end_date', 'probation_end'] as $candidate) {
            if (Schema::hasTable('employees') && Schema::hasColumn('employees', $candidate)) {
                $probCol = $candidate;
                break;
            }
        }

        if ($probCol !== null) {
            $probCutoff = now()->addDays($probDays)->toDateString();
            $upcomingProbations = DB::table('employees')
                ->where('tenant_id', $tenantId)
                ->where('status', '!=', 'terminated')
                ->whereNotNull($probCol)
                ->whereBetween($probCol, [$today, $probCutoff])
                ->get(['id', 'first_name', 'last_name', $probCol]);

            foreach ($upcomingProbations as $emp) {
                $endDate = (string) $emp->{$probCol};
                $alertKey = "probation:{$emp->id}";
                if (isset($recentKeys[$alertKey])) {
                    continue;
                }
                $name = trim(($emp->first_name ?? '').' '.($emp->last_name ?? ''));
                NotificationInboxService::dispatch(
                    title: "Probation ending soon: {$name}",
                    message: "{$name}'s probation period ends on {$endDate}.",
                    category: 'hrm',
                    severity: 'info',
                    tenantId: $tenantId,
                    targetRole: 'organization',
                    actionUrl: '/hrm/employees',
                    metadata: ['employee_id' => $emp->id, 'probation_end_date' => $endDate, 'alert_key' => $alertKey]
                );
                $recentKeys[$alertKey] = true;
                $sent++;
            }
        }

        return response()->json(['status' => 'success', 'data' => ['alerts_dispatched' => $sent]]);
    }
}
