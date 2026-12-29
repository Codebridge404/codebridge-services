<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-27
 * Task: Platform Operator Control Plane & Internal Staff RBAC
 */

use App\Http\Controllers\Billing\PlatformBillingController;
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
    Route::get('/payments', [PlatformBillingController::class, 'listPayments'])
        ->middleware('role:super_admin,organization,admin,accountant');
});

// Platform Billing Operations (Platform Billing Operators & Super Admin)
Route::middleware(['auth:sanctum', 'pos_scope', 'platform_permission:platform.billing.manage', 'api_rate_limit:standard'])->prefix('super-admin/billing')->group(function () {
    Route::get('/providers', [PlatformBillingController::class, 'listProviders']);
    Route::get('/payments', [SuperAdminPlatformController::class, 'listOrders']);
    Route::post('/payments/{uuid}/override', [PlatformBillingController::class, 'overridePayment']);
});

// Platform Super-Admin Only Provider Credential Management (requires super_admin + step-up reauth)
Route::middleware(['auth:sanctum', 'pos_scope', 'role:super_admin', 'api_rate_limit:standard'])->prefix('super-admin/billing')->group(function () {
    Route::post('/providers', [PlatformBillingController::class, 'storeProvider']);
    Route::patch('/providers/{uuid}', [PlatformBillingController::class, 'updateProvider']);
});
