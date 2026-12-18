<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-17
 * Task: HRM-Phase-3 - Advances/Reimbursements (#19), Payroll Engine (#6), and Statutory Reports (#9)
 */

namespace App\Http\Controllers\Hrm;

use App\Http\Controllers\Controller;
use App\Services\Hrm\HrmPayrollCalculator;
use App\Services\NotificationInboxService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HrmPayrollReportController extends Controller
{
    private function requireTenantId(Request $request): ?int
    {
        $tid = $this->getTenantId($request);

        return ($tid !== null && $tid !== '' && $tid !== 'all') ? (int) $tid : null;
    }

    // -------------------------------------------------------------------------
    // Salary Advances & Loans (#19)
    // -------------------------------------------------------------------------

    public function listAdvances(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $rows = DB::table('hrm_advances as a')
            ->join('employees as e', 'a.employee_id', '=', 'e.id')
            ->where('a.tenant_id', $tenantId)
            ->orderByDesc('a.created_at')
            ->select(['a.*', 'e.first_name', 'e.last_name', 'e.employee_code'])
            ->get()
            ->map(function ($r) {
                $r->employee_name = trim(($r->first_name ?? '').' '.($r->last_name ?? ''));
                unset($r->first_name, $r->last_name);

                return $r;
            });

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function storeAdvance(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $validated = $request->validate([
            'employee_id' => ['required', 'integer'],
            'type' => ['sometimes', 'in:advance,loan'],
            'amount' => ['required', 'numeric', 'min:1'],
            'currency' => ['sometimes', 'string', 'max:10'],
            'installments' => ['sometimes', 'integer', 'min:1', 'max:36'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        if (! DB::table('employees')->where('id', $validated['employee_id'])->where('tenant_id', $tenantId)->exists()) {
            return response()->json(['status' => 'error', 'message' => 'Employee not found.'], 404);
        }

        $now = now();
        $id = DB::table('hrm_advances')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'employee_id' => $validated['employee_id'],
            'type' => $validated['type'] ?? 'advance',
            'amount' => round((float) $validated['amount'], 2),
            'currency' => strtoupper($validated['currency'] ?? 'USD'),
            'installments' => (int) ($validated['installments'] ?? 1),
            'remaining_amount' => round((float) $validated['amount'], 2),
            'reason' => $validated['reason'] ?? null,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('hrm_advances')->find($id)], 201);
    }

    public function updateAdvanceStatus(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $validated = $request->validate(['status' => ['required', 'in:approved,rejected']]);
        $adv = DB::table('hrm_advances')->where('id', $id)->where('tenant_id', $tenantId)->first();
        if (! $adv) {
            return response()->json(['status' => 'error', 'message' => 'Advance not found.'], 404);
        }
        if ($adv->status !== 'pending') {
            return response()->json(['status' => 'error', 'message' => 'Only pending advances can be updated.'], 422);
        }

        DB::table('hrm_advances')->where('id', $id)->update([
            'status' => $validated['status'],
            'approved_by' => $request->user()?->id,
            'approved_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('hrm_advances')->find($id)]);
    }

    // -------------------------------------------------------------------------
    // Expense Reimbursements (#19)
    // -------------------------------------------------------------------------

    public function listReimbursements(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $rows = DB::table('hrm_reimbursements as r')
            ->join('employees as e', 'r.employee_id', '=', 'e.id')
            ->where('r.tenant_id', $tenantId)
            ->orderByDesc('r.created_at')
            ->select(['r.*', 'e.first_name', 'e.last_name', 'e.employee_code'])
            ->get()
            ->map(function ($r) {
                $r->employee_name = trim(($r->first_name ?? '').' '.($r->last_name ?? ''));
                unset($r->first_name, $r->last_name);

                return $r;
            });

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function storeReimbursement(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $validated = $request->validate([
            'employee_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:180'],
            'category' => ['sometimes', 'string', 'max:60'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'currency' => ['sometimes', 'string', 'max:10'],
            'expense_date' => ['nullable', 'date'],
        ]);

        if (! DB::table('employees')->where('id', $validated['employee_id'])->where('tenant_id', $tenantId)->exists()) {
            return response()->json(['status' => 'error', 'message' => 'Employee not found.'], 404);
        }

        $now = now();
        $id = DB::table('hrm_reimbursements')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'employee_id' => $validated['employee_id'],
            'title' => trim($validated['title']),
            'category' => $validated['category'] ?? 'general',
            'amount' => round((float) $validated['amount'], 2),
            'currency' => strtoupper($validated['currency'] ?? 'USD'),
            'expense_date' => ! empty($validated['expense_date']) ? Carbon::parse($validated['expense_date'])->toDateString() : now()->toDateString(),
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('hrm_reimbursements')->find($id)], 201);
    }

    public function updateReimbursementStatus(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $validated = $request->validate(['status' => ['required', 'in:approved,rejected']]);
        $row = DB::table('hrm_reimbursements')->where('id', $id)->where('tenant_id', $tenantId)->first();
        if (! $row) {
            return response()->json(['status' => 'error', 'message' => 'Reimbursement not found.'], 404);
        }
        if ($row->status !== 'pending') {
            return response()->json(['status' => 'error', 'message' => 'Only pending reimbursements can be updated.'], 422);
        }

        DB::table('hrm_reimbursements')->where('id', $id)->update([
            'status' => $validated['status'],
            'approved_by' => $request->user()?->id,
            'approved_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('hrm_reimbursements')->find($id)]);
    }

    // -------------------------------------------------------------------------
    // Payroll Engine & Payslips (#6)
    // -------------------------------------------------------------------------

    public function listPayrollRuns(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $runs = DB::table('hrm_payroll_runs')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('period_start')
            ->get();

        return response()->json(['status' => 'success', 'data' => $runs]);
    }

    public function runPayroll(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $validated = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'pay_date' => ['nullable', 'date'],
            'currency' => ['sometimes', 'string', 'in:USD,KHR'],
            'include_pos_commissions' => ['sometimes', 'boolean'],
            'commission_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
        ]);

        $start = Carbon::parse($validated['period_start'])->toDateString();
        $end = Carbon::parse($validated['period_end'])->toDateString();
        $actor = $request->user();

        $posSalesByUser = [];
        $includeCommissions = (bool) ($validated['include_pos_commissions'] ?? false);
        if ($includeCommissions) {
            $baseUrl = rtrim((string) config('services.internal.operations_url', config('services.operations.url', 'http://codebridge-operations-service:8000')), '/');
            $token = (string) config('services.internal.token', config('services.operations.internal_token', ''));
            $headers = $token !== '' ? ['X-Internal-Service-Token' => $token, 'Accept' => 'application/json'] : ['Accept' => 'application/json'];
            try {
                $resp = Http::timeout(5)->withHeaders($headers)
                    ->get($baseUrl.'/api/v1/internal/hrm/pos-commissions', [
                        'tenant_id' => $tenantId,
                        'from' => $start,
                        'to' => $end,
                    ]);
                if (! $resp->successful()) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unable to fetch POS commissions from operations-service.',
                    ], 503);
                }
                foreach ((array) $resp->json('data', []) as $row) {
                    if (! empty($row['user_id'])) {
                        $posSalesByUser[(int) $row['user_id']] = (float) ($row['total_sales'] ?? 0);
                    }
                }
            } catch (\Throwable) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unable to reach operations-service for POS commissions.',
                ], 503);
            }
        }

        $run = DB::transaction(function () use ($tenantId, $validated, $start, $end, $actor, $includeCommissions, $posSalesByUser) {
            $settings = DB::table('hrm_settings')->where('tenant_id', $tenantId)->first();
            $dailyHours = (float) ($settings->daily_work_hours ?? 8.0);
            $weekdayOtMult = (float) ($settings->weekday_ot_multiplier ?? 1.5);
            $weekendOtMult = (float) ($settings->weekend_ot_multiplier ?? 2.0);
            $holidayOtMult = (float) ($settings->holiday_ot_multiplier ?? 2.0);
            $workingDays = isset($settings->working_days)
                ? (json_decode((string) $settings->working_days, true) ?: ['mon', 'tue', 'wed', 'thu', 'fri'])
                : ['mon', 'tue', 'wed', 'thu', 'fri'];
            $nssfEmpRate = (float) ($settings->nssf_employee_rate ?? 2.0);
            $nssfErRate = (float) ($settings->nssf_employer_rate ?? 4.6);
            $nssfCap = (float) ($settings->nssf_cap_khr ?? 1200000.0);
            $fx = (float) ($settings->exchange_rate_khr ?? 4100.0);
            if ($fx <= 0) {
                $fx = 4100.0;
            }
            $currency = strtoupper($validated['currency'] ?? 'USD');

            $holidayRows = DB::table('hrm_holidays')
                ->where('tenant_id', $tenantId)
                ->whereBetween('holiday_date', [$start, $end])
                ->get(['holiday_date', 'outlet_id']);
            $dayMap = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

            $now = now();
            $runId = DB::table('hrm_payroll_runs')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'label' => trim($validated['label']),
                'period_start' => $start,
                'period_end' => $end,
                'pay_date' => ! empty($validated['pay_date']) ? Carbon::parse($validated['pay_date'])->toDateString() : now()->toDateString(),
                'currency' => $currency,
                'status' => 'draft',
                'created_by' => $actor?->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $employees = DB::table('employees')
                ->where('tenant_id', $tenantId)
                ->where('status', '!=', 'terminated')
                ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
                ->get();

            $sumGross = 0.0;
            $sumDed = 0.0;
            $sumNet = 0.0;
            $sumNssfEr = 0.0;

            foreach ($employees as $emp) {
                $base = round((float) ($emp->salary ?? 0), 2);

                // Compute overtime from completed attendance logs in period (include user_id-only clock-ins)
                $attRows = DB::table('attendances')
                    ->where('tenant_id', $tenantId)
                    ->where(function ($q) use ($emp) {
                        $q->where('employee_id', $emp->id);
                        if (! empty($emp->user_id)) {
                            $q->orWhere('user_id', $emp->user_id);
                        }
                    })
                    ->whereNotNull('clock_in')
                    ->whereNotNull('clock_out')
                    ->whereBetween('date', [$start, $end])
                    ->get();

                $otHours = 0.0;
                $weightedOtHours = 0.0;
                foreach ($attRows as $att) {
                    $worked = max(0, Carbon::parse($att->clock_in)->diffInMinutes(Carbon::parse($att->clock_out)) / 60.0);
                    if ($worked > $dailyHours) {
                        $extra = $worked - $dailyHours;
                        $attDate = Carbon::parse($att->date ?? $att->clock_in);
                        $attDateStr = $attDate->toDateString();
                        $dow = $dayMap[$attDate->dayOfWeek];
                        $isHoliday = $holidayRows->contains(fn ($h) => $h->holiday_date === $attDateStr && ($h->outlet_id === null || (int) $h->outlet_id === (int) ($emp->outlet_id ?? 0)));
                        $isWeekend = ! in_array($dow, $workingDays, true);
                        $mult = $isHoliday ? $holidayOtMult : ($isWeekend ? $weekendOtMult : $weekdayOtMult);
                        $otHours += $extra;
                        $weightedOtHours += $extra * $mult;
                    }
                }
                $otHours = round($otHours, 2);
                $hourlyRate = $dailyHours > 0 ? ($base / (26 * $dailyHours)) : 0;
                $otPay = round($weightedOtHours * $hourlyRate, 2);

                // Approved unpaid reimbursements — lock and bind to this draft run to prevent double-counting
                $reimbRows = DB::table('hrm_reimbursements')
                    ->where('tenant_id', $tenantId)
                    ->where('employee_id', $emp->id)
                    ->where('status', 'approved')
                    ->whereNull('payroll_run_id')
                    ->lockForUpdate()
                    ->get(['id', 'amount']);
                $reimbTotal = round((float) $reimbRows->sum('amount'), 2);
                if ($reimbRows->isNotEmpty()) {
                    DB::table('hrm_reimbursements')
                        ->where('tenant_id', $tenantId)
                        ->whereIn('id', $reimbRows->pluck('id')->all())
                        ->update(['payroll_run_id' => $runId, 'updated_at' => $now]);
                }

                // Approved active advances installment deduction — lock rows to prevent concurrent draft over-deduction
                $advances = DB::table('hrm_advances')
                    ->where('tenant_id', $tenantId)
                    ->where('employee_id', $emp->id)
                    ->where('status', 'approved')
                    ->where('remaining_amount', '>', 0)
                    ->lockForUpdate()
                    ->get();
                $advDeduction = 0.0;
                foreach ($advances as $adv) {
                    $inst = round((float) $adv->amount / max(1, (int) $adv->installments), 2);
                    $advDeduction += min((float) $adv->remaining_amount, $inst);
                }
                $advDeduction = round($advDeduction, 2);

                $commRate = (float) ($validated['commission_rate'] ?? ($emp->commission_rate ?? ($settings->pos_commission_rate ?? 0)));
                $commissions = ($includeCommissions && ! empty($emp->user_id) && $commRate > 0)
                    ? round(($posSalesByUser[(int) $emp->user_id] ?? 0.0) * ($commRate / 100.0), 2)
                    : 0.0;

                $taxableGross = round($base + $otPay + $commissions, 2);
                if ($currency === 'KHR') {
                    $taxableGrossUsd = $taxableGross / $fx;
                    $nssfUsd = HrmPayrollCalculator::computeNssf($taxableGrossUsd, $nssfEmpRate, $nssfErRate, $nssfCap, $fx);
                    $salaryTaxUsd = HrmPayrollCalculator::computeCambodiaSalaryTax(max(0, $taxableGrossUsd - $nssfUsd['employee']), $fx);
                    $nssf = [
                        'employee' => round($nssfUsd['employee'] * $fx, 2),
                        'employer' => round($nssfUsd['employer'] * $fx, 2),
                    ];
                    $salaryTax = round($salaryTaxUsd * $fx, 2);
                } else {
                    $nssf = HrmPayrollCalculator::computeNssf($taxableGross, $nssfEmpRate, $nssfErRate, $nssfCap, $fx);
                    $salaryTax = HrmPayrollCalculator::computeCambodiaSalaryTax(max(0, $taxableGross - $nssf['employee']), $fx);
                }

                $gross = round($taxableGross + $reimbTotal, 2);
                $totalDed = round($nssf['employee'] + $salaryTax + $advDeduction, 2);
                $net = round(max(0, $gross - $totalDed), 2);

                DB::table('hrm_payroll_slips')->insert([
                    'uuid' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'payroll_run_id' => $runId,
                    'employee_id' => $emp->id,
                    'base_salary' => $base,
                    'overtime_hours' => $otHours,
                    'overtime_pay' => $otPay,
                    'commissions' => $commissions,
                    'reimbursements' => $reimbTotal,
                    'allowances' => 0,
                    'gross_pay' => $gross,
                    'nssf_employee' => $nssf['employee'],
                    'nssf_employer' => $nssf['employer'],
                    'salary_tax' => $salaryTax,
                    'advance_deduction' => $advDeduction,
                    'other_deductions' => 0,
                    'total_deductions' => $totalDed,
                    'net_pay' => $net,
                    'status' => 'draft',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $sumGross += $gross;
                $sumDed += $totalDed;
                $sumNet += $net;
                $sumNssfEr += $nssf['employer'];
            }

            DB::table('hrm_payroll_runs')->where('id', $runId)->update([
                'employee_count' => $employees->count(),
                'total_gross' => round($sumGross, 2),
                'total_deductions' => round($sumDed, 2),
                'total_net' => round($sumNet, 2),
                'total_nssf_employer' => round($sumNssfEr, 2),
                'updated_at' => now(),
            ]);

            return DB::table('hrm_payroll_runs')->find($runId);
        });

        $this->recordAuditLog('hrm.payroll.run_created', 'hrm', 'hrm_payroll_runs', (string) $run->id, ['label' => $run->label], null, $actor?->id, $actor?->name, $tenantId);

        return response()->json(['status' => 'success', 'data' => $run], 201);
    }

    public function approvePayrollRun(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $actor = $request->user();
        $result = DB::transaction(function () use ($tenantId, $id, $actor) {
            $run = DB::table('hrm_payroll_runs')->where('id', $id)->where('tenant_id', $tenantId)->lockForUpdate()->first();
            if (! $run) {
                return ['code' => 404, 'body' => ['status' => 'error', 'message' => 'Payroll run not found.']];
            }
            if ($run->status !== 'draft') {
                return ['code' => 422, 'body' => ['status' => 'error', 'message' => 'Only draft payroll runs can be approved.']];
            }

            $now = now();
            DB::table('hrm_payroll_runs')->where('id', $id)->update([
                'status' => 'approved',
                'approved_by' => $actor?->id,
                'approved_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('hrm_payroll_slips')->where('payroll_run_id', $id)->where('tenant_id', $tenantId)->update([
                'status' => 'approved',
                'updated_at' => $now,
            ]);

            // Settle reimbursements and decrement active advance balances atomically
            $slips = DB::table('hrm_payroll_slips')->where('payroll_run_id', $id)->where('tenant_id', $tenantId)->get();
            $slipsModified = false;
            foreach ($slips as $slip) {
                if ((float) $slip->reimbursements > 0) {
                    DB::table('hrm_reimbursements')
                        ->where('tenant_id', $tenantId)
                        ->where('employee_id', $slip->employee_id)
                        ->where('status', 'approved')
                        ->where('payroll_run_id', $id)
                        ->update(['status' => 'paid', 'updated_at' => $now]);
                }

                $collectible = max(0.0, round(
                    (float) $slip->gross_pay
                    - (float) $slip->nssf_employee
                    - (float) $slip->salary_tax
                    - (float) $slip->other_deductions,
                    2
                ));
                $scheduledAdvance = (float) $slip->advance_deduction;
                $cappedAdvance = min($scheduledAdvance, $collectible);
                $toDeduct = $cappedAdvance;
                if ($toDeduct > 0) {
                    $advances = DB::table('hrm_advances')
                        ->where('tenant_id', $tenantId)
                        ->where('employee_id', $slip->employee_id)
                        ->where('status', 'approved')
                        ->where('remaining_amount', '>', 0)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();
                    foreach ($advances as $adv) {
                        if ($toDeduct <= 0) {
                            break;
                        }
                        $apply = min((float) $adv->remaining_amount, $toDeduct);
                        $newRem = round((float) $adv->remaining_amount - $apply, 2);
                        DB::table('hrm_advances')->where('id', $adv->id)->where('tenant_id', $tenantId)->update([
                            'remaining_amount' => $newRem,
                            'status' => $newRem <= 0 ? 'repaid' : 'approved',
                            'updated_at' => $now,
                        ]);
                        $toDeduct = round($toDeduct - $apply, 2);
                    }
                }

                $effectiveNetPay = (float) $slip->net_pay;
                if ($cappedAdvance < $scheduledAdvance) {
                    $newTotalDed = round(
                        (float) $slip->nssf_employee
                        + (float) $slip->salary_tax
                        + $cappedAdvance
                        + (float) $slip->other_deductions,
                        2
                    );
                    $effectiveNetPay = round(max(0.0, (float) $slip->gross_pay - $newTotalDed), 2);
                    DB::table('hrm_payroll_slips')->where('id', $slip->id)->where('tenant_id', $tenantId)->update([
                        'advance_deduction' => $cappedAdvance,
                        'total_deductions' => $newTotalDed,
                        'net_pay' => $effectiveNetPay,
                        'updated_at' => $now,
                    ]);
                    $slipsModified = true;
                }

                $emp = DB::table('employees')->where('id', $slip->employee_id)->where('tenant_id', $tenantId)->first();
                if ($emp?->user_id) {
                    NotificationInboxService::dispatch(
                        title: "Payslip ready: {$run->label}",
                        message: "Your payslip for {$run->label} is approved. Net pay: {$run->currency} ".number_format($effectiveNetPay, 2),
                        category: 'hrm',
                        severity: 'info',
                        tenantId: $tenantId,
                        userId: (int) $emp->user_id,
                        actionUrl: '/hrm/my-portal',
                        metadata: ['payroll_run_id' => $id, 'slip_id' => $slip->id]
                    );
                }
            }

            if ($slipsModified) {
                $totals = DB::table('hrm_payroll_slips')
                    ->where('payroll_run_id', $id)
                    ->where('tenant_id', $tenantId)
                    ->selectRaw('SUM(total_deductions) as d, SUM(net_pay) as n')
                    ->first();
                DB::table('hrm_payroll_runs')->where('id', $id)->where('tenant_id', $tenantId)->update([
                    'total_deductions' => round((float) ($totals->d ?? 0), 2),
                    'total_net' => round((float) ($totals->n ?? 0), 2),
                    'updated_at' => $now,
                ]);
            }

            return ['code' => 200, 'body' => ['status' => 'success', 'data' => DB::table('hrm_payroll_runs')->find($id)]];
        });

        return response()->json($result['body'], $result['code']);
    }

    public function listPayrollSlips(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $runId = $request->query('payroll_run_id');
        $rows = DB::table('hrm_payroll_slips as s')
            ->join('employees as e', 's.employee_id', '=', 'e.id')
            ->join('hrm_payroll_runs as r', 's.payroll_run_id', '=', 'r.id')
            ->where('s.tenant_id', $tenantId)
            ->when($runId, fn ($q) => $q->where('s.payroll_run_id', (int) $runId))
            ->orderByDesc('s.id')
            ->select(['s.*', 'e.first_name', 'e.last_name', 'e.employee_code', 'e.position', 'r.label as run_label', 'r.currency', 'r.period_start', 'r.period_end'])
            ->get()
            ->map(function ($r) {
                $r->employee_name = trim(($r->first_name ?? '').' '.($r->last_name ?? ''));
                unset($r->first_name, $r->last_name);

                return $r;
            });

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function updatePayrollSlipAdjustment(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $validated = $request->validate([
            'commissions' => ['sometimes', 'numeric', 'min:0'],
            'allowances' => ['sometimes', 'numeric', 'min:0'],
            'other_deductions' => ['sometimes', 'numeric', 'min:0'],
            'adjustment_notes' => ['nullable', 'string', 'max:400'],
        ]);

        $slip = DB::table('hrm_payroll_slips')->where('id', $id)->where('tenant_id', $tenantId)->first();
        if (! $slip) {
            return response()->json(['status' => 'error', 'message' => 'Payslip not found.'], 404);
        }
        if ($slip->status !== 'draft') {
            return response()->json(['status' => 'error', 'message' => 'Approved payslips cannot be modified.'], 422);
        }

        $commissions = array_key_exists('commissions', $validated) ? (float) $validated['commissions'] : (float) $slip->commissions;
        $allowances = array_key_exists('allowances', $validated) ? (float) $validated['allowances'] : (float) $slip->allowances;
        $otherDed = array_key_exists('other_deductions', $validated) ? (float) $validated['other_deductions'] : (float) $slip->other_deductions;

        $run = DB::table('hrm_payroll_runs')
            ->where('id', $slip->payroll_run_id)
            ->where('tenant_id', $tenantId)
            ->first();
        $currency = strtoupper((string) ($run->currency ?? 'USD'));

        $settings = DB::table('hrm_settings')->where('tenant_id', $tenantId)->first();
        $nssfEmpRate = (float) ($settings->nssf_employee_rate ?? 2.0);
        $nssfErRate = (float) ($settings->nssf_employer_rate ?? 4.6);
        $nssfCap = (float) ($settings->nssf_cap_khr ?? 1200000.0);
        $fx = (float) ($settings->exchange_rate_khr ?? 4100.0);
        if ($fx <= 0) {
            $fx = 4100.0;
        }

        $taxableGross = round((float) $slip->base_salary + (float) $slip->overtime_pay + $commissions + $allowances, 2);
        if ($currency === 'KHR') {
            $taxableGrossUsd = $taxableGross / $fx;
            $nssfUsd = HrmPayrollCalculator::computeNssf($taxableGrossUsd, $nssfEmpRate, $nssfErRate, $nssfCap, $fx);
            $salaryTaxUsd = HrmPayrollCalculator::computeCambodiaSalaryTax(max(0, $taxableGrossUsd - $nssfUsd['employee']), $fx);
            $nssf = [
                'employee' => round($nssfUsd['employee'] * $fx, 2),
                'employer' => round($nssfUsd['employer'] * $fx, 2),
            ];
            $salaryTax = round($salaryTaxUsd * $fx, 2);
        } else {
            $nssf = HrmPayrollCalculator::computeNssf($taxableGross, $nssfEmpRate, $nssfErRate, $nssfCap, $fx);
            $salaryTax = HrmPayrollCalculator::computeCambodiaSalaryTax(max(0, $taxableGross - $nssf['employee']), $fx);
        }

        $gross = round($taxableGross + (float) $slip->reimbursements, 2);
        $totalDed = round($nssf['employee'] + $salaryTax + (float) $slip->advance_deduction + $otherDed, 2);
        $net = round(max(0, $gross - $totalDed), 2);

        DB::table('hrm_payroll_slips')->where('id', $id)->where('tenant_id', $tenantId)->update([
            'commissions' => $commissions,
            'allowances' => $allowances,
            'other_deductions' => $otherDed,
            'gross_pay' => $gross,
            'nssf_employee' => $nssf['employee'],
            'nssf_employer' => $nssf['employer'],
            'salary_tax' => $salaryTax,
            'total_deductions' => $totalDed,
            'net_pay' => $net,
            'adjustment_notes' => array_key_exists('adjustment_notes', $validated) ? $validated['adjustment_notes'] : $slip->adjustment_notes,
            'updated_at' => now(),
        ]);

        // Recompute parent run totals including total_nssf_employer
        $totals = DB::table('hrm_payroll_slips')
            ->where('payroll_run_id', $slip->payroll_run_id)
            ->where('tenant_id', $tenantId)
            ->selectRaw('SUM(gross_pay) as g, SUM(total_deductions) as d, SUM(net_pay) as n, SUM(nssf_employer) as ne')
            ->first();
        DB::table('hrm_payroll_runs')->where('id', $slip->payroll_run_id)->where('tenant_id', $tenantId)->update([
            'total_gross' => round((float) ($totals->g ?? 0), 2),
            'total_deductions' => round((float) ($totals->d ?? 0), 2),
            'total_net' => round((float) ($totals->n ?? 0), 2),
            'total_nssf_employer' => round((float) ($totals->ne ?? 0), 2),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('hrm_payroll_slips')->where('id', $id)->where('tenant_id', $tenantId)->first()]);
    }

    public function showPayrollSlipHtml(Request $request, int $id): Response|JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $slip = DB::table('hrm_payroll_slips')->where('id', $id)->where('tenant_id', $tenantId)->first();
        if (! $slip) {
            return response()->json(['status' => 'error', 'message' => 'Payslip not found.'], 404);
        }

        $run = DB::table('hrm_payroll_runs')->where('id', $slip->payroll_run_id)->first();
        $emp = DB::table('employees')->where('id', $slip->employee_id)->first();
        $tenant = DB::table('tenants')->where('id', $tenantId)->first();

        return response(HrmPayrollCalculator::renderPayslipHtml($slip, $run, $emp, $tenant?->name), 200)
            ->header('Content-Type', 'text/html; charset=UTF-8');
    }

    // -------------------------------------------------------------------------
    // Statutory Compliance & Workforce Analytics (#9)
    // -------------------------------------------------------------------------

    public function statutoryReport(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $year = (int) ($request->query('year') ?: now()->year);
        $month = $request->query('month') ? (int) $request->query('month') : null;

        $runsQuery = DB::table('hrm_payroll_runs')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['approved', 'paid'])
            ->whereYear('period_start', $year);
        if ($month) {
            $runsQuery->whereMonth('period_start', $month);
        }
        $runIds = $runsQuery->pluck('id');

        $slipsSummary = DB::table('hrm_payroll_slips')
            ->where('tenant_id', $tenantId)
            ->when($runIds->isNotEmpty(), fn ($q) => $q->whereIn('payroll_run_id', $runIds), fn ($q) => $q->whereRaw('1 = 0'))
            ->selectRaw('COUNT(*) as slip_count, SUM(gross_pay) as gross, SUM(nssf_employee) as nssf_emp, SUM(nssf_employer) as nssf_er, SUM(salary_tax) as tax, SUM(net_pay) as net')
            ->first();

        $activeHeadcount = DB::table('employees')->where('tenant_id', $tenantId)->where('status', '!=', 'terminated')->count();
        $terminatedCount = DB::table('employees')->where('tenant_id', $tenantId)->where('status', 'terminated')->count();
        $turnoverRate = ($activeHeadcount + $terminatedCount) > 0
            ? round(($terminatedCount / ($activeHeadcount + $terminatedCount)) * 100, 2)
            : 0.0;

        $monthly = DB::table('hrm_payroll_runs')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['approved', 'paid'])
            ->whereYear('period_start', $year)
            ->orderBy('period_start')
            ->get(['id', 'label', 'period_start', 'status', 'employee_count', 'total_gross', 'total_deductions', 'total_net', 'total_nssf_employer']);

        return response()->json([
            'status' => 'success',
            'data' => [
                'year' => $year,
                'month' => $month,
                'active_headcount' => $activeHeadcount,
                'terminated_count' => $terminatedCount,
                'turnover_rate_pct' => $turnoverRate,
                'total_gross' => round((float) ($slipsSummary->gross ?? 0), 2),
                'total_nssf_employee' => round((float) ($slipsSummary->nssf_emp ?? 0), 2),
                'total_nssf_employer' => round((float) ($slipsSummary->nssf_er ?? 0), 2),
                'total_salary_tax' => round((float) ($slipsSummary->tax ?? 0), 2),
                'total_net' => round((float) ($slipsSummary->net ?? 0), 2),
                'monthly_runs' => $monthly,
            ],
        ]);
    }

    public function exportStatutoryCsv(Request $request): StreamedResponse|JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $year = (int) ($request->query('year') ?: now()->year);
        $month = $request->query('month') ? (int) $request->query('month') : null;
        $rows = DB::table('hrm_payroll_slips as s')
            ->join('employees as e', 's.employee_id', '=', 'e.id')
            ->join('hrm_payroll_runs as r', 's.payroll_run_id', '=', 'r.id')
            ->where('s.tenant_id', $tenantId)
            ->whereIn('r.status', ['approved', 'paid'])
            ->whereYear('r.period_start', $year)
            ->when($month, fn ($q) => $q->whereMonth('r.period_start', $month))
            ->orderBy('r.period_start')
            ->get(['r.label', 'r.period_start', 'e.employee_code', 'e.first_name', 'e.last_name', 's.gross_pay', 's.nssf_employee', 's.nssf_employer', 's.salary_tax', 's.net_pay']);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            HrmPayrollCalculator::writeSafeCsvRow($out, ['Payroll Run', 'Period Start', 'Employee Code', 'Employee Name', 'Gross Pay', 'NSSF Employee', 'NSSF Employer', 'Salary Tax (ToS)', 'Net Pay']);
            foreach ($rows as $r) {
                HrmPayrollCalculator::writeSafeCsvRow($out, [
                    $r->label,
                    $r->period_start,
                    $r->employee_code,
                    trim(($r->first_name ?? '').' '.($r->last_name ?? '')),
                    $r->gross_pay,
                    $r->nssf_employee,
                    $r->nssf_employer,
                    $r->salary_tax,
                    $r->net_pay,
                ]);
            }
            fclose($out);
        }, "hrm-statutory-{$year}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
