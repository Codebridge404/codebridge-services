<?php

use App\Http\Controllers\Billing\PlatformBillingController;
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
    Route::get('/subscription', [PlatformBillingController::class, 'showSubscription'])
        ->middleware('role:super_admin,organization,admin,accountant,outlet_manager');
    Route::post('/checkout', [PlatformBillingController::class, 'initiateCheckout'])
        ->middleware('role:super_admin,organization,admin,accountant');
    Route::get('/payments', [PlatformBillingController::class, 'listPayments'])
        ->middleware('role:super_admin,organization,admin,accountant');
});

// Platform Super-Admin Provider Management & Manual Overrides
Route::middleware(['auth:sanctum', 'pos_scope', 'role:super_admin', 'api_rate_limit:standard'])->prefix('super-admin/billing')->group(function () {
    Route::get('/providers', [PlatformBillingController::class, 'listProviders']);
    Route::post('/providers', [PlatformBillingController::class, 'storeProvider']);
    Route::patch('/providers/{uuid}', [PlatformBillingController::class, 'updateProvider']);
    Route::post('/payments/{uuid}/override', [PlatformBillingController::class, 'overridePayment']);
});
