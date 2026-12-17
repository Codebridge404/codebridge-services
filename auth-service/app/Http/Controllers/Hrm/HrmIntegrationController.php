<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-17
 * Task: HRM-Phase-4 - Cross-Module Integrations (#11-#16)
 */

namespace App\Http\Controllers\Hrm;

use App\Http\Controllers\Controller;
use App\Support\SchemaGuard;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class HrmIntegrationController extends Controller
{
    private function requireTenantId(Request $request): ?int
    {
        $tid = $this->getTenantId($request);

        return ($tid !== null && $tid !== '' && $tid !== 'all') ? (int) $tid : null;
    }

    private function operationsBaseUrl(): string
    {
        return rtrim((string) config('services.operations.url', 'http://codebridge-operations-service:8000'), '/');
    }

    private function internalHeaders(): array
    {
        $token = (string) config('services.internal.token', config('services.operations.internal_token', ''));

        return $token !== '' ? ['X-Internal-Service-Token' => $token, 'Accept' => 'application/json'] : ['Accept' => 'application/json'];
    }

    // -------------------------------------------------------------------------
    // #11 Provision User Account on Hire
    // -------------------------------------------------------------------------

    public function provisionUser(Request $request, int $employeeId): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $validated = $request->validate([
            'role' => ['sometimes', 'in:employee,cashier,inventory_clerk,accountant,outlet_manager,supervisor,meeting_organizer'],
            'password' => ['nullable', 'string', 'min:8'],
        ]);

        $emp = DB::table('employees')->where('id', $employeeId)->where('tenant_id', $tenantId)->first();
        if (! $emp) {
            return response()->json(['status' => 'error', 'message' => 'Employee not found.'], 404);
        }
        if ($emp->user_id) {
            return response()->json(['status' => 'error', 'message' => 'Employee is already linked to a user account.'], 422);
        }
        if (empty($emp->email)) {
            return response()->json(['status' => 'error', 'message' => 'Employee email is required to provision a user account.'], 422);
        }
        if (DB::table('users')->where('email', $emp->email)->exists()) {
            return response()->json(['status' => 'error', 'message' => 'A user account with this email already exists. Use the Staff Invitation flow instead.'], 422);
        }

        $tempPassword = $validated['password'] ?: Str::password(14);
        $role = $validated['role'] ?? 'employee';
        $actor = $request->user();

        $userId = DB::transaction(function () use ($tenantId, $emp, $tempPassword, $role) {
            $now = now();
            $uid = DB::table('users')->insertGetId([
                'name' => trim($emp->first_name.' '.$emp->last_name),
                'email' => $emp->email,
                'password' => Hash::make($tempPassword),
                'tenant_id' => $tenantId,
                'role' => $role,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if (SchemaGuard::hasTable('tenant_users')) {
                DB::table('tenant_users')->insertOrIgnore([
                    'tenant_id' => $tenantId,
                    'user_id' => $uid,
                    'role' => $role,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            DB::table('employees')->where('id', $emp->id)->update(['user_id' => $uid, 'updated_at' => $now]);

            return $uid;
        });

        $this->recordAuditLog('hrm.employee.user_provisioned', 'hrm', 'employees', (string) $employeeId, ['user_id' => $userId, 'role' => $role], null, $actor?->id, $actor?->name, $tenantId);

        return response()->json([
            'status' => 'success',
            'data' => [
                'employee_id' => $employeeId,
                'user_id' => $userId,
                'email' => $emp->email,
                'role' => $role,
            ],
        ], 201);
    }

    // -------------------------------------------------------------------------
    // #11 + #16 Offboarding Cascade & Orphaned SaaS Seat Flagging
    // -------------------------------------------------------------------------

    public function offboardEmployee(Request $request, int $employeeId): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'revoke_access' => ['sometimes', 'boolean'],
        ]);

        $actor = $request->user();
        $revoke = (bool) ($validated['revoke_access'] ?? true);

        $summary = DB::transaction(function () use ($tenantId, $employeeId, $validated, $revoke) {
            $emp = DB::table('employees')->where('id', $employeeId)->where('tenant_id', $tenantId)->lockForUpdate()->first();
            if (! $emp) {
                return null;
            }

            $now = now();
            DB::table('employees')->where('id', $employeeId)->update([
                'status' => 'terminated',
                'is_active' => false,
                'terminated_at' => $now,
                'termination_reason' => $validated['reason'],
                'updated_at' => $now,
            ]);

            $tokensRevoked = 0;
            $sessionsRevoked = 0;
            $pinsDisabled = 0;

            if ($revoke && $emp->user_id) {
                DB::table('users')->where('id', $emp->user_id)->update(['is_active' => false, 'updated_at' => $now]);

                if (SchemaGuard::hasTable('personal_access_tokens')) {
                    $tokensRevoked = DB::table('personal_access_tokens')->where('tokenable_id', $emp->user_id)->delete();
                }
                if (SchemaGuard::hasTable('user_sessions')) {
                    $sessionsRevoked = DB::table('user_sessions')->where('user_id', $emp->user_id)->delete();
                }
                if (SchemaGuard::hasTable('user_pos_pins')) {
                    $pinsDisabled = DB::table('user_pos_pins')->where('user_id', $emp->user_id)->where('tenant_id', $tenantId)->update(['is_active' => false, 'updated_at' => $now]);
                }
            }

            // #16: Identify orphaned paid SaaS seats in subscription_members
            $orphanedSeats = [];
            if (SchemaGuard::hasTable('subscription_members') && SchemaGuard::hasTable('subscriptions')) {
                $seats = DB::table('subscription_members as sm')
                    ->join('subscriptions as s', 'sm.subscription_id', '=', 's.id')
                    ->where('s.tenant_id', $tenantId)
                    ->where(function ($q) use ($emp) {
                        if ($emp->user_id) {
                            $q->where('sm.user_id', $emp->user_id);
                        }
                        if ($emp->email) {
                            $q->orWhere('sm.email', $emp->email);
                        }
                    })
                    ->get(['sm.id as member_id', 's.id as subscription_id', 's.name as tool_name', 'sm.email']);
                $orphanedSeats = $seats->toArray();
            }

            return [
                'employee_id' => $employeeId,
                'status' => 'terminated',
                'tokens_revoked' => $tokensRevoked,
                'sessions_revoked' => $sessionsRevoked,
                'pins_disabled' => $pinsDisabled,
                'orphaned_saas_seats' => $orphanedSeats,
            ];
        });

        if (! $summary) {
            return response()->json(['status' => 'error', 'message' => 'Employee not found.'], 404);
        }

        $this->recordAuditLog('hrm.employee.offboarded', 'hrm', 'employees', (string) $employeeId, $summary, $validated['reason'], $actor?->id, $actor?->name, $tenantId);

        return response()->json(['status' => 'success', 'data' => $summary]);
    }

    // -------------------------------------------------------------------------
    // #12 POS Shift Attendance & Commission Sync (Proxy to operations-service)
    // -------------------------------------------------------------------------

    public function posCommissions(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $from = $request->query('from') ?: now()->startOfMonth()->toDateString();
        $to = $request->query('to') ?: now()->endOfMonth()->toDateString();

        try {
            $resp = Http::timeout(6)->withHeaders($this->internalHeaders())
                ->get($this->operationsBaseUrl().'/api/v1/internal/hrm/pos-commissions', [
                    'tenant_id' => $tenantId,
                    'from' => $from,
                    'to' => $to,
                ]);
            if ($resp->successful()) {
                return response()->json(['status' => 'success', 'data' => $resp->json('data', [])]);
            }
        } catch (\Throwable) {
            // Fall through with explicit degraded status
        }

        return response()->json([
            'status' => 'error',
            'code' => 'OPERATIONS_SERVICE_UNAVAILABLE',
            'message' => 'Unable to reach operations-service for POS shift commission telemetry.',
            'data' => [],
        ], 503);
    }

    // -------------------------------------------------------------------------
    // #13 Post Payroll Run to Financial Ledger
    // -------------------------------------------------------------------------

    public function postPayrollLedger(Request $request, int $runId): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $run = DB::table('hrm_payroll_runs')->where('id', $runId)->where('tenant_id', $tenantId)->first();
        if (! $run) {
            return response()->json(['status' => 'error', 'message' => 'Payroll run not found.'], 404);
        }
        if ($run->status !== 'approved') {
            return response()->json(['status' => 'error', 'message' => 'Only approved payroll runs can be posted to the ledger.'], 422);
        }
        if (! empty($run->ledger_voucher_ref)) {
            return response()->json(['status' => 'error', 'message' => 'Payroll run is already posted.', 'voucher_ref' => $run->ledger_voucher_ref], 422);
        }

        try {
            $resp = Http::timeout(8)->withHeaders($this->internalHeaders())
                ->post($this->operationsBaseUrl().'/api/v1/internal/hrm/payroll-expense', [
                    'tenant_id' => $tenantId,
                    'payroll_run_uuid' => $run->uuid,
                    'label' => $run->label,
                    'total_net' => (float) $run->total_net,
                    'total_gross' => (float) $run->total_gross,
                    'total_nssf_employer' => (float) $run->total_nssf_employer,
                    'currency' => $run->currency,
                    'pay_date' => $run->pay_date,
                ]);
            if (! $resp->successful()) {
                return response()->json(['status' => 'error', 'message' => 'Operations service rejected payroll ledger posting.'], 502);
            }
            $voucherRef = (string) ($resp->json('data.voucher_ref') ?: 'PAY-'.$run->id);
        } catch (\Throwable) {
            return response()->json(['status' => 'error', 'message' => 'Operations service unavailable for ledger posting.'], 503);
        }

        DB::table('hrm_payroll_runs')->where('id', $runId)->update([
            'status' => 'posted',
            'ledger_voucher_ref' => $voucherRef,
            'ledger_posted_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('hrm_payroll_runs')->find($runId)]);
    }

    // -------------------------------------------------------------------------
    // #14 Meetings Leave & Shift Availability Sync
    // -------------------------------------------------------------------------

    public function availability(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $date = $request->query('date') ? Carbon::parse((string) $request->query('date'))->toDateString() : now()->toDateString();

        $onLeave = DB::table('hrm_leave_requests as lr')
            ->join('employees as e', 'lr.employee_id', '=', 'e.id')
            ->where('lr.tenant_id', $tenantId)
            ->where('lr.status', 'approved')
            ->where('lr.start_date', '<=', $date)
            ->where('lr.end_date', '>=', $date)
            ->get(['e.id as employee_id', 'e.user_id', 'e.first_name', 'e.last_name', 'lr.start_date', 'lr.end_date']);

        $restDays = DB::table('hrm_shift_schedules as s')
            ->join('employees as e', 's.employee_id', '=', 'e.id')
            ->where('s.tenant_id', $tenantId)
            ->where('s.shift_date', $date)
            ->where('s.is_rest_day', true)
            ->get(['e.id as employee_id', 'e.user_id', 'e.first_name', 'e.last_name']);

        return response()->json([
            'status' => 'success',
            'data' => [
                'date' => $date,
                'on_leave' => $onLeave->map(fn ($r) => [
                    'employee_id' => $r->employee_id,
                    'user_id' => $r->user_id,
                    'name' => trim($r->first_name.' '.$r->last_name),
                    'start_date' => $r->start_date,
                    'end_date' => $r->end_date,
                ]),
                'rest_day' => $restDays->map(fn ($r) => [
                    'employee_id' => $r->employee_id,
                    'user_id' => $r->user_id,
                    'name' => trim($r->first_name.' '.$r->last_name),
                ]),
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // #15 Inventory Warehouse Custody & Accountability Audit
    // -------------------------------------------------------------------------

    public function inventoryActions(Request $request, int $employeeId): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $emp = DB::table('employees')->where('id', $employeeId)->where('tenant_id', $tenantId)->first();
        if (! $emp) {
            return response()->json(['status' => 'error', 'message' => 'Employee not found.'], 404);
        }
        if (! $emp->user_id) {
            return response()->json(['status' => 'success', 'data' => []]);
        }

        try {
            $resp = Http::timeout(6)->withHeaders($this->internalHeaders())
                ->get($this->operationsBaseUrl()."/api/v1/internal/hrm/employees/{$emp->user_id}/inventory-actions", [
                    'tenant_id' => $tenantId,
                ]);
            if ($resp->successful()) {
                return response()->json(['status' => 'success', 'data' => $resp->json('data', [])]);
            }
        } catch (\Throwable) {
            // Fall through
        }

        return response()->json([
            'status' => 'error',
            'code' => 'OPERATIONS_SERVICE_UNAVAILABLE',
            'message' => 'Unable to reach operations-service for inventory custody logs.',
            'data' => [],
        ], 503);
    }
}
