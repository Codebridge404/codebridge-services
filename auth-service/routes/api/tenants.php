<?php

use App\Http\Controllers\Organization\OrganizationSuiteController;
use App\Http\Controllers\Organization\SubscriptionPlanController;
use App\Http\Controllers\Organization\TenantController;
use App\Http\Controllers\Organization\TenantModuleController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Tenant Profile, Quota & Module Subscriptions
|--------------------------------------------------------------------------
*/
Route::get('/tenants/subscription-plans', [SubscriptionPlanController::class, 'publicPlans']);
Route::get('/tenants/quota-usage', [TenantController::class, 'quotaUsage']);
Route::get('/tenants/profile', [TenantController::class, 'getProfile']);
Route::match(['put', 'post'], '/tenants/profile', [TenantController::class, 'updateProfile']);
Route::get('/tenants/modules', [TenantModuleController::class, 'index']);
Route::put('/tenants/modules', [TenantModuleController::class, 'update']);

// #9 Multi-Branch Active Outlet Context Switcher (Any authenticated tenant member)
Route::post('/tenants/switch-outlet', [OrganizationSuiteController::class, 'switchOutlet'])->middleware('throttle:60,1');

// #13 Multi-Store Enterprise Policy (Read)
Route::get('/tenants/multi-store-policy', [OrganizationSuiteController::class, 'getMultiStorePolicy'])->middleware('throttle:60,1');

// Organization Admin / Owner Suite Endpoints (#8, #11, #13, #14, #15)
Route::middleware(['role:organization,organization_owner,owner,admin,tenant_admin,super_admin', 'throttle:60,1'])->group(function () {
    Route::get('/tenants/billing/invoices', [OrganizationSuiteController::class, 'listBillingInvoices']);
    Route::post('/tenants/billing/upgrade', [OrganizationSuiteController::class, 'upgradePlan']);

    Route::get('/tenants/domains', [OrganizationSuiteController::class, 'listDomains']);
    Route::post('/tenants/domains', [OrganizationSuiteController::class, 'storeDomain']);
    Route::post('/tenants/domains/{id}/verify', [OrganizationSuiteController::class, 'verifyDomain'])->whereNumber('id');
    Route::delete('/tenants/domains/{id}', [OrganizationSuiteController::class, 'destroyDomain'])->whereNumber('id');

    Route::post('/tenants/multi-store-policy/activate', [OrganizationSuiteController::class, 'activateMultiStoreBundle']);

    Route::get('/organization/api-keys', [OrganizationSuiteController::class, 'listApiKeys']);
    Route::post('/organization/api-keys', [OrganizationSuiteController::class, 'storeApiKey']);
    Route::delete('/organization/api-keys/{id}', [OrganizationSuiteController::class, 'destroyApiKey'])->whereNumber('id');
    Route::post('/organization/webhooks', [OrganizationSuiteController::class, 'storeWebhook']);
    Route::delete('/organization/webhooks/{id}', [OrganizationSuiteController::class, 'destroyWebhook'])->whereNumber('id');

    Route::get('/tenants/export-data', [OrganizationSuiteController::class, 'listExports']);
    Route::post('/tenants/export-data', [OrganizationSuiteController::class, 'createExport']);
    Route::get('/tenants/export-data/{id}/download', [OrganizationSuiteController::class, 'downloadExport'])->whereNumber('id');

    // Organization Enhancement Suite (#17, #19, #20, #21)
    Route::get('/organization/onboarding-status', [OrganizationSuiteController::class, 'onboardingStatus']);
    Route::get('/organization/approval-rules', [OrganizationSuiteController::class, 'getApprovalRules']);
    Route::put('/organization/approval-rules', [OrganizationSuiteController::class, 'updateApprovalRules']);
    Route::get('/organization/templates', [OrganizationSuiteController::class, 'getDocumentTemplates']);
    Route::put('/organization/templates', [OrganizationSuiteController::class, 'updateDocumentTemplates']);
    Route::get('/organization/scheduled-reports', [OrganizationSuiteController::class, 'listScheduledReports']);
    Route::post('/organization/scheduled-reports', [OrganizationSuiteController::class, 'storeScheduledReport']);
    Route::delete('/organization/scheduled-reports/{id}', [OrganizationSuiteController::class, 'destroyScheduledReport']);
});
