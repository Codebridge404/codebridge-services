<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-27
 * Task: Platform Operator Control Plane & Internal Staff RBAC
 */

use App\Http\Controllers\Billing\PlatformBillingController;
use App\Http\Controllers\Billing\SubscriptionAddonController;
use App\Http\Controllers\System\SuperAdminPlatformController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| CodeBridge Platform Billing & Payment Routes
|--------------------------------------------------------------------------
*/

// Public Provider Webhook Ingestion (Signature-Verified & Throttled)
Route::post('/billing/webhooks/{providerUuid}', [PlatformBillingController::class, 'handleProviderWebhook'])
    ->middleware('throttle:60,1');

// Authenticated Tenant Billing Routes
Route::middleware(['auth:sanctum', 'pos_scope', 'workspace', 'api_rate_limit:standard'])->prefix('billing')->group(function () {
    // Staff-accessible module entitlement check (no financial/payment history exposed)
    Route::get('/entitlements', [PlatformBillingController::class, 'showEntitlements']);
    Route::get('/providers', [PlatformBillingController::class, 'listTenantProviders'])
        ->middleware('role:super_admin,organization,admin,accountant');
    Route::get('/subscription', [PlatformBillingController::class, 'showSubscription'])
        ->middleware('role:super_admin,organization,admin,accountant,outlet_manager');
    Route::post('/checkout', [PlatformBillingController::class, 'initiateCheckout'])
        ->middleware('role:super_admin,organization,admin,accountant');
    Route::post('/subscriptions/{uuid}/cancel', [PlatformBillingController::class, 'cancelSubscription'])
        ->middleware('role:super_admin,organization,admin,accountant');
    Route::post('/subscriptions/{uuid}/resume', [PlatformBillingController::class, 'resumeSubscription'])
        ->middleware('role:super_admin,organization,admin,accountant');
    Route::get('/payments', [PlatformBillingController::class, 'listPayments'])
        ->middleware('role:super_admin,organization,admin,accountant');
    Route::get('/summary', [PlatformBillingController::class, 'billingSummary'])
        ->middleware('role:super_admin,organization,admin,accountant');
    Route::get('/history', [PlatformBillingController::class, 'billingHistory'])
        ->middleware('role:super_admin,organization,admin,accountant');
    Route::get('/subscriptions/{uuid}/refund-preview', [PlatformBillingController::class, 'refundPreview'])
        ->middleware('role:super_admin,organization,admin,accountant');
    Route::get('/refunds', [PlatformBillingController::class, 'listTenantRefundRequests'])
        ->middleware('role:super_admin,organization,admin,accountant');
    Route::post('/refunds/{uuid}/withdraw', [PlatformBillingController::class, 'withdrawRefundRequest'])
        ->middleware('role:super_admin,organization,admin,accountant');
    Route::get('/refund-requests', [PlatformBillingController::class, 'listTenantRefundRequests'])
        ->middleware('role:super_admin,organization,admin,accountant');
    Route::post('/payments/{uuid}/refund-request', [PlatformBillingController::class, 'storeRefundRequest'])
        ->middleware('role:super_admin,organization,admin,accountant');
    Route::get('/addons', [SubscriptionAddonController::class, 'listAvailableAddons'])
        ->middleware('role:super_admin,organization,admin,accountant');
    Route::get('/addons/active', [SubscriptionAddonController::class, 'listActiveTenantAddons'])
        ->middleware('role:super_admin,organization,admin,accountant');
    Route::post('/addons/preview', [SubscriptionAddonController::class, 'preview'])
        ->middleware('role:super_admin,organization,admin,accountant');
    Route::post('/addons/checkout', [SubscriptionAddonController::class, 'checkout'])
        ->middleware('role:super_admin,organization,admin,accountant');
    Route::post('/addons/{uuid}/cancel', [SubscriptionAddonController::class, 'cancel'])
        ->middleware('role:super_admin,organization,admin,accountant');
    Route::get('/usage', [SubscriptionAddonController::class, 'usage'])
        ->middleware('role:super_admin,organization,admin,accountant,outlet_manager');
});

// Platform Billing Operations (Platform Billing Operators & Super Admin)
Route::middleware(['auth:sanctum', 'pos_scope', 'platform_permission:platform.billing.manage', 'api_rate_limit:standard'])->prefix('super-admin/billing')->group(function () {
    Route::get('/providers', [PlatformBillingController::class, 'listProviders']);
    Route::get('/payments', [SuperAdminPlatformController::class, 'listOrders']);
    Route::post('/payments/{uuid}/override', [PlatformBillingController::class, 'overridePayment']);
    Route::get('/refund-requests', [PlatformBillingController::class, 'listAllRefundRequests']);
    Route::get('/refunds', [PlatformBillingController::class, 'listAllRefundRequests']);
    Route::post('/refund-requests/{uuid}/review', [PlatformBillingController::class, 'reviewRefundRequest']);
    Route::get('/cancellations', [PlatformBillingController::class, 'listSuperAdminCancellations']);
    Route::post('/subscriptions/{uuid}/cancel', [PlatformBillingController::class, 'superAdminCancelSubscription']);
    Route::post('/subscriptions/{uuid}/resume', [PlatformBillingController::class, 'superAdminResumeSubscription']);
    Route::post('/tenants/{tenantId}/restore-default-plan', [PlatformBillingController::class, 'superAdminRestoreDefaultPlan']);
    Route::get('/addons', [SubscriptionAddonController::class, 'superAdminIndex']);
    Route::post('/addons', [SubscriptionAddonController::class, 'superAdminStore']);
    Route::put('/addons/{uuid}', [SubscriptionAddonController::class, 'superAdminUpdate']);
    Route::patch('/addons/{uuid}/status', [SubscriptionAddonController::class, 'superAdminToggleStatus']);
});

// Platform Super-Admin Only Provider Credential Management (requires super_admin + step-up reauth)
Route::middleware(['auth:sanctum', 'pos_scope', 'role:super_admin', 'api_rate_limit:standard'])->prefix('super-admin/billing')->group(function () {
    Route::post('/providers', [PlatformBillingController::class, 'storeProvider']);
    Route::patch('/providers/{uuid}', [PlatformBillingController::class, 'updateProvider']);
});
