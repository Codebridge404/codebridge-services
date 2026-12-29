<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-17
 * Task: HRM-Phases-1-5 - Complete HRM API Routes
 */

use App\Http\Controllers\Hrm\HrmEssAndReviewController;
use App\Http\Controllers\Hrm\HrmIntegrationController;
use App\Http\Controllers\Hrm\HrmPayrollReportController;
use App\Http\Controllers\Hrm\HrmPolicyHolidayLeaveController;
use App\Http\Controllers\Hrm\HrmScheduleDocumentQrController;
use Illuminate\Support\Facades\Route;

Route::prefix('hrm')->group(function () {
    // Employee Self-Service (ESS) — strictly scoped to authenticated employee's own records
    Route::middleware('role:super_admin,organization,organization_owner,owner,admin,tenant_admin,outlet_manager,supervisor,accountant,hr_manager,crm_manager,inventory_clerk,cashier,employee,meeting_organizer,platform_ops,platform_billing,platform_support,platform_devops,platform_auditor')->group(function () {
        Route::get('/me/profile', [HrmEssAndReviewController::class, 'myProfile']);
        Route::get('/me/payslips', [HrmEssAndReviewController::class, 'myPayslips']);
        Route::get('/me/payslips/{id}/html', [HrmEssAndReviewController::class, 'myPayslipHtml'])->whereNumber('id');
        Route::get('/me/leave-balance', [HrmEssAndReviewController::class, 'myLeaveBalance']);
        Route::get('/me/leaves', [HrmEssAndReviewController::class, 'myLeaves']);
        Route::post('/me/leaves', [HrmEssAndReviewController::class, 'submitMyLeave']);
        Route::get('/leave-types', [HrmPolicyHolidayLeaveController::class, 'listLeaveTypes']);
        Route::get('/holidays', [HrmPolicyHolidayLeaveController::class, 'listHolidays']);
        Route::get('/availability', [HrmIntegrationController::class, 'availability']);
        Route::patch('/leaves/{id}/cancel', [HrmPolicyHolidayLeaveController::class, 'cancelLeave'])->whereNumber('id');
    });

    // HR Managers, Admins & Outlet Managers
    Route::middleware('role:super_admin,organization,organization_owner,owner,admin,tenant_admin,hr_manager,outlet_manager,supervisor,accountant')->group(function () {
        // Phase 1: Settings, Holidays, Leaves
        Route::get('/settings', [HrmPolicyHolidayLeaveController::class, 'getSettings']);
        Route::get('/leaves', [HrmPolicyHolidayLeaveController::class, 'listLeaves']);
        Route::get('/leaves/balances', [HrmPolicyHolidayLeaveController::class, 'listLeaveBalances']);
        Route::post('/leaves', [HrmPolicyHolidayLeaveController::class, 'storeLeave']);

        // Phase 2: Schedules, QR, Documents
        Route::get('/schedules', [HrmScheduleDocumentQrController::class, 'listSchedules']);
        Route::get('/outlets/{outletId}/attendance-qr', [HrmScheduleDocumentQrController::class, 'outletAttendanceQr'])->whereNumber('outletId');
        Route::get('/documents', [HrmScheduleDocumentQrController::class, 'listDocuments']);
        Route::get('/documents/{id}/download', [HrmScheduleDocumentQrController::class, 'downloadDocument'])->whereNumber('id');

        // Phase 3: Advances, Reimbursements, Payroll & Reports (Read)
        Route::get('/advances', [HrmPayrollReportController::class, 'listAdvances']);
        Route::get('/reimbursements', [HrmPayrollReportController::class, 'listReimbursements']);
        Route::get('/payroll/runs', [HrmPayrollReportController::class, 'listPayrollRuns']);
        Route::get('/payroll/slips', [HrmPayrollReportController::class, 'listPayrollSlips']);
        Route::get('/payroll/slips/{id}/html', [HrmPayrollReportController::class, 'showPayrollSlipHtml'])->whereNumber('id');
        Route::get('/reports/statutory', [HrmPayrollReportController::class, 'statutoryReport']);
        Route::get('/reports/statutory/csv', [HrmPayrollReportController::class, 'exportStatutoryCsv']);

        // Phase 4 & 5: Integrations & Reviews (Read)
        Route::get('/pos-commissions', [HrmIntegrationController::class, 'posCommissions']);
        Route::get('/employees/{employeeId}/inventory-actions', [HrmIntegrationController::class, 'inventoryActions'])->whereNumber('employeeId');
        Route::get('/reviews', [HrmEssAndReviewController::class, 'listReviews']);
    });

    // HR Operations Mutations (Leaves, Schedules, Documents, Advances, Draft Payroll, Reviews)
    Route::middleware('role:super_admin,organization,organization_owner,owner,admin,tenant_admin,hr_manager,outlet_manager,accountant')->group(function () {
        Route::patch('/leaves/{id}/approve', [HrmPolicyHolidayLeaveController::class, 'approveLeave'])->whereNumber('id');
        Route::patch('/leaves/{id}/reject', [HrmPolicyHolidayLeaveController::class, 'rejectLeave'])->whereNumber('id');

        Route::post('/schedules', [HrmScheduleDocumentQrController::class, 'storeSchedule']);
        Route::put('/schedules/{id}', [HrmScheduleDocumentQrController::class, 'updateSchedule'])->whereNumber('id');
        Route::delete('/schedules/{id}', [HrmScheduleDocumentQrController::class, 'destroySchedule'])->whereNumber('id');

        Route::post('/documents', [HrmScheduleDocumentQrController::class, 'storeDocument']);
        Route::delete('/documents/{id}', [HrmScheduleDocumentQrController::class, 'destroyDocument'])->whereNumber('id');

        Route::post('/advances', [HrmPayrollReportController::class, 'storeAdvance']);
        Route::patch('/advances/{id}/status', [HrmPayrollReportController::class, 'updateAdvanceStatus'])->whereNumber('id');
        Route::post('/reimbursements', [HrmPayrollReportController::class, 'storeReimbursement']);
        Route::patch('/reimbursements/{id}/status', [HrmPayrollReportController::class, 'updateReimbursementStatus'])->whereNumber('id');

        Route::post('/payroll/run', [HrmPayrollReportController::class, 'runPayroll']);
        Route::patch('/payroll/slips/{id}/adjustment', [HrmPayrollReportController::class, 'updatePayrollSlipAdjustment'])->whereNumber('id');

        Route::post('/reviews', [HrmEssAndReviewController::class, 'storeReview']);
        Route::put('/reviews/{id}', [HrmEssAndReviewController::class, 'updateReview'])->whereNumber('id');
        Route::post('/alerts/dispatch-expiring', [HrmEssAndReviewController::class, 'dispatchExpiringAlerts']);
    });

    // High-Privilege Org Admin / HR Manager Mutations (Settings, Holidays, Payroll Approve/Post, Provision, Offboard)
    Route::middleware('role:super_admin,organization,organization_owner,owner,admin,tenant_admin,hr_manager')->group(function () {
        Route::put('/settings', [HrmPolicyHolidayLeaveController::class, 'updateSettings']);
        Route::post('/holidays', [HrmPolicyHolidayLeaveController::class, 'storeHoliday']);
        Route::post('/holidays/import-preset', [HrmPolicyHolidayLeaveController::class, 'importHolidayPreset']);
        Route::delete('/holidays/{id}', [HrmPolicyHolidayLeaveController::class, 'destroyHoliday'])->whereNumber('id');

        Route::post('/payroll/runs/{id}/approve', [HrmPayrollReportController::class, 'approvePayrollRun'])->whereNumber('id');
        Route::post('/payroll/{runId}/post-ledger', [HrmIntegrationController::class, 'postPayrollLedger'])->whereNumber('runId');

        Route::post('/employees/{employeeId}/provision-user', [HrmIntegrationController::class, 'provisionUser'])->whereNumber('employeeId');
        Route::post('/employees/{employeeId}/offboard', [HrmIntegrationController::class, 'offboardEmployee'])->whereNumber('employeeId');
    });
});
