<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: Financial-Phases-1-5, BE-89 - Complete Financial & Accounting API Routes with Tiered RBAC
 */

use App\Http\Controllers\Api\V1\Finance\FinanceArApBankController;
use App\Http\Controllers\Api\V1\Finance\FinanceGlController;
use App\Http\Controllers\Api\V1\Finance\FinanceIntegrationGovController;
use App\Http\Controllers\Api\V1\Finance\FinanceReportFxTaxController;
use App\Http\Controllers\Api\V1\FinanceController;
use Illuminate\Support\Facades\Route;

$readRoles = 'role:organization,organization_owner,owner,admin,tenant_admin,super_admin,outlet_manager,accountant,supervisor';
$opsRoles = 'role:organization,organization_owner,owner,admin,tenant_admin,super_admin,accountant';
$directorRoles = 'role:organization,organization_owner,owner,admin,tenant_admin,super_admin';

/*
|--------------------------------------------------------------------------
| Corporate Finance, Expenses & Bank Accounts (Existing Protected Routes)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'module:finance', $readRoles])->group(function () {
    Route::get('/expenses', [FinanceController::class, 'expenses']);
    Route::get('/income', [FinanceController::class, 'incomes']);
    Route::get('/bank-accounts', [FinanceController::class, 'bankAccounts']);

    // Read-tier Financial Suite endpoints
    Route::prefix('finance')->group(function () {
        Route::get('/accounts', [FinanceGlController::class, 'listAccounts']);
        Route::get('/journals', [FinanceGlController::class, 'listJournals']);
        Route::get('/settings', [FinanceGlController::class, 'getSettings']);
        Route::get('/periods', [FinanceGlController::class, 'listPeriods']);

        Route::get('/invoices', [FinanceArApBankController::class, 'listInvoices']);
        Route::get('/invoices/aging', [FinanceArApBankController::class, 'invoiceAging']);
        Route::get('/invoices/{id}/html', [FinanceArApBankController::class, 'invoiceHtml'])->whereNumber('id');
        Route::get('/bills', [FinanceArApBankController::class, 'listBills']);
        Route::get('/bank-accounts/{bankAccountId}/statements', [FinanceArApBankController::class, 'listBankStatements'])->whereNumber('bankAccountId');

        Route::get('/reports/trial-balance', [FinanceReportFxTaxController::class, 'trialBalance']);
        Route::get('/reports/pnl', [FinanceReportFxTaxController::class, 'pnl']);
        Route::get('/reports/balance-sheet', [FinanceReportFxTaxController::class, 'balanceSheet']);
        Route::get('/reports/cash-flow', [FinanceReportFxTaxController::class, 'cashFlow']);
        Route::get('/reports/gdt-tax', [FinanceReportFxTaxController::class, 'gdtTaxReport']);
        Route::get('/reports/gdt-tax/csv', [FinanceReportFxTaxController::class, 'gdtTaxCsv']);

        Route::get('/integrations/pos-shifts', [FinanceIntegrationGovController::class, 'listPosShifts']);
        Route::get('/integrations/meeting-costs', [FinanceIntegrationGovController::class, 'listCostAllocations']);
        Route::get('/budgets', [FinanceIntegrationGovController::class, 'listBudgets']);
        Route::get('/fixed-assets', [FinanceIntegrationGovController::class, 'listFixedAssets']);
        Route::get('/approvals', [FinanceIntegrationGovController::class, 'listApprovals']);
        Route::get('/audit-logs', [FinanceIntegrationGovController::class, 'listAuditLogs']);
    });
});

/*
|--------------------------------------------------------------------------
| Accounting Operations Tier (Accountants & Admins)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'module:finance', $opsRoles])->group(function () {
    Route::post('/expenses', [FinanceController::class, 'storeExpense']);
    Route::post('/income', [FinanceController::class, 'storeIncome']);
    Route::post('/bank-accounts', [FinanceController::class, 'storeBankAccount']);
});

Route::middleware(['auth:sanctum', 'module:finance', $opsRoles])->prefix('finance')->group(function () {
    Route::post('/accounts', [FinanceGlController::class, 'storeAccount']);
    Route::post('/accounts/import-gdt-preset', [FinanceGlController::class, 'importGdtPreset']);
    Route::put('/accounts/{id}', [FinanceGlController::class, 'updateAccount'])->whereNumber('id');
    Route::delete('/accounts/{id}', [FinanceGlController::class, 'destroyAccount'])->whereNumber('id');

    Route::post('/journals', [FinanceGlController::class, 'storeJournal']);
    Route::post('/journals/{id}/post', [FinanceGlController::class, 'postJournal'])->whereNumber('id');
    Route::post('/journals/{id}/reverse', [FinanceGlController::class, 'reverseJournal'])->whereNumber('id');

    Route::post('/invoices', [FinanceArApBankController::class, 'storeInvoice']);
    Route::patch('/invoices/{id}', [FinanceArApBankController::class, 'updateInvoice'])->whereNumber('id');
    Route::post('/invoices/{id}/payment', [FinanceArApBankController::class, 'recordInvoicePayment'])->whereNumber('id');

    Route::post('/bills', [FinanceArApBankController::class, 'storeBill']);
    Route::patch('/bills/{id}', [FinanceArApBankController::class, 'updateBill'])->whereNumber('id');
    Route::post('/bills/{id}/payment', [FinanceArApBankController::class, 'recordBillPayment'])->whereNumber('id');
    Route::post('/bills/batch-pay', [FinanceArApBankController::class, 'batchPayBills']);

    Route::post('/bank-accounts/{bankAccountId}/import-statement', [FinanceArApBankController::class, 'importBankStatement'])->whereNumber('bankAccountId');
    Route::post('/statements/{lineId}/match', [FinanceArApBankController::class, 'matchBankStatement'])->whereNumber('lineId');

    Route::post('/integrations/pos-shift-post', [FinanceIntegrationGovController::class, 'posShiftPost']);
    Route::post('/integrations/inventory-sync', [FinanceIntegrationGovController::class, 'inventorySync']);
    Route::post('/integrations/hrm-payroll-post', [FinanceIntegrationGovController::class, 'hrmPayrollPost']);
    Route::post('/integrations/subscription-post', [FinanceIntegrationGovController::class, 'subscriptionPost']);
    Route::post('/integrations/meeting-costs', [FinanceIntegrationGovController::class, 'storeCostAllocation']);
    Route::post('/interbranch-transfer', [FinanceIntegrationGovController::class, 'interbranchTransfer']);

    Route::post('/budgets', [FinanceIntegrationGovController::class, 'storeBudget']);
    Route::delete('/budgets/{id}', [FinanceIntegrationGovController::class, 'destroyBudget'])->whereNumber('id');

    Route::post('/fixed-assets', [FinanceIntegrationGovController::class, 'storeFixedAsset']);
    Route::post('/fixed-assets/run-depreciation', [FinanceIntegrationGovController::class, 'runDepreciation']);

    Route::post('/approvals', [FinanceIntegrationGovController::class, 'storeApproval']);
});

/*
|--------------------------------------------------------------------------
| Director / Approval Tier (Settings, Period Locks, Maker-Checker Decisions)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'module:finance', $directorRoles])->prefix('finance')->group(function () {
    Route::put('/settings', [FinanceGlController::class, 'updateSettings']);
    Route::post('/periods/close', [FinanceGlController::class, 'closePeriod']);
    Route::post('/periods/reopen', [FinanceGlController::class, 'reopenPeriod']);
    Route::post('/fx/revalue', [FinanceReportFxTaxController::class, 'revalueFx']);
    Route::patch('/approvals/{id}/approve', [FinanceIntegrationGovController::class, 'approveRequest'])->whereNumber('id');
    Route::patch('/approvals/{id}/reject', [FinanceIntegrationGovController::class, 'rejectRequest'])->whereNumber('id');
});
