<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 1-5 - Complete SaaS Subscription API Routes
 */

use App\Http\Controllers\Subscription\SubscriptionController;
use App\Http\Controllers\Subscription\SubscriptionEnterpriseController;
use App\Http\Controllers\Subscription\SubscriptionOperationsController;
use Illuminate\Support\Facades\Route;

Route::prefix('subscriptions')->group(function () {
    // Read-only / Reporting / Catalog endpoints
    Route::middleware('role:super_admin,organization,admin,outlet_manager,accountant,supervisor')->group(function () {
        Route::get('/catalog', [SubscriptionController::class, 'catalog']);
        Route::get('/forecast', [SubscriptionController::class, 'forecast']);
        Route::get('/alerts', [SubscriptionController::class, 'alerts']);
        Route::get('/insights', [SubscriptionController::class, 'insights']);
        Route::get('/budgets', [SubscriptionController::class, 'budgets']);
        Route::get('/calendar/feed.ics', [SubscriptionController::class, 'calendarFeed'])->middleware('api_rate_limit:expensive');
        Route::get('/export/csv', [SubscriptionController::class, 'exportCsv'])->middleware('api_rate_limit:expensive');

        Route::get('/import/batches', [SubscriptionOperationsController::class, 'importBatches']);
        Route::get('/exchange-rates', [SubscriptionOperationsController::class, 'exchangeRates']);
        Route::get('/ledger-syncs', [SubscriptionOperationsController::class, 'ledgerSyncs']);
        Route::get('/webhooks', [SubscriptionOperationsController::class, 'listWebhooks']);
        Route::get('/quota-status', [SubscriptionOperationsController::class, 'quotaStatus']);

        Route::get('/shadow-it/detect', [SubscriptionEnterpriseController::class, 'detectShadowIt']);
        Route::get('/benchmarks/{category}', [SubscriptionEnterpriseController::class, 'benchmarks']);
        Route::get('/payments/virtual-card', [SubscriptionEnterpriseController::class, 'listVirtualCards']);
        Route::get('/vendors/compliance', [SubscriptionEnterpriseController::class, 'listCompliance']);
        Route::get('/procurement/requests', [SubscriptionEnterpriseController::class, 'listProcurement']);
        Route::get('/billing/intercompany-recharge', [SubscriptionEnterpriseController::class, 'listIntercompany']);
        Route::get('/contracts/co-terming', [SubscriptionEnterpriseController::class, 'coTerming']);
        Route::get('/tax/ledgers', [SubscriptionEnterpriseController::class, 'listTaxLedgers']);
        Route::get('/forecast/annual', [SubscriptionEnterpriseController::class, 'annualScenarioForecast']);

        Route::get('/', [SubscriptionController::class, 'index']);
        Route::get('/{id}', [SubscriptionController::class, 'show']);
        Route::get('/{id}/price-history', [SubscriptionController::class, 'priceHistory']);
        Route::get('/{id}/splits', [SubscriptionController::class, 'getSplits']);
        Route::get('/{id}/attachments', [SubscriptionController::class, 'listAttachments']);
        Route::get('/{id}/attachments/{attachmentId}/download', [SubscriptionController::class, 'downloadAttachment']);
        Route::get('/{id}/members', [SubscriptionOperationsController::class, 'listMembers']);
        Route::get('/{id}/notice-milestones', [SubscriptionOperationsController::class, 'listNoticeMilestones']);
    });

    // Platform Super Admin only: Shared Exchange Rate Sync
    Route::post('/exchange-rates/sync', [SubscriptionOperationsController::class, 'syncExchangeRates'])
        ->middleware('role:super_admin');

    // High-privilege Admin/Owner actions: Webhooks, Virtual Cards, Procurement Approval
    Route::middleware('role:super_admin,organization,admin')->group(function () {
        Route::post('/webhooks', [SubscriptionOperationsController::class, 'storeWebhook']);
        Route::delete('/webhooks/{webhookUuid}', [SubscriptionOperationsController::class, 'deleteWebhook']);
        Route::post('/payments/virtual-card', [SubscriptionEnterpriseController::class, 'createVirtualCard']);
        Route::patch('/payments/virtual-card/{cardUuid}/toggle', [SubscriptionEnterpriseController::class, 'toggleVirtualCard']);
        Route::put('/procurement/{id}/approve', [SubscriptionEnterpriseController::class, 'approveProcurement']);
    });

    // Finance & Subscription Management mutations
    Route::middleware('role:super_admin,organization,admin,accountant')->group(function () {
        Route::post('/budgets', [SubscriptionController::class, 'storeBudget']);
        Route::delete('/budgets/{budgetId}', [SubscriptionController::class, 'destroyBudget']);

        Route::post('/import/csv', [SubscriptionOperationsController::class, 'importCsv'])->middleware('api_rate_limit:expensive');
        Route::post('/import/{batchUuid}/rollback', [SubscriptionOperationsController::class, 'rollbackImport']);
        Route::post('/payments/khqr-match', [SubscriptionOperationsController::class, 'matchKhqrPayment']);

        Route::post('/ocr/invoice-extract', [SubscriptionEnterpriseController::class, 'ocrExtract'])->middleware('api_rate_limit:expensive');
        Route::post('/shadow-it/resolve', [SubscriptionEnterpriseController::class, 'resolveShadowIt']);
        Route::post('/integrations/sso-sync', [SubscriptionEnterpriseController::class, 'ssoSync']);
        Route::post('/vendors/compliance', [SubscriptionEnterpriseController::class, 'storeCompliance']);
        Route::post('/procurement/requests', [SubscriptionEnterpriseController::class, 'createProcurement']);
        Route::post('/billing/intercompany-recharge', [SubscriptionEnterpriseController::class, 'createIntercompanyRecharge']);
        Route::post('/tax/calculate', [SubscriptionEnterpriseController::class, 'calculateTax']);

        Route::post('/', [SubscriptionController::class, 'store'])->middleware('subscription_quota');
        Route::match(['put', 'patch'], '/{id}', [SubscriptionController::class, 'update']);
        Route::delete('/{id}', [SubscriptionController::class, 'destroy']);
        Route::post('/{id}/splits', [SubscriptionController::class, 'saveSplits']);
        Route::post('/{id}/attachments', [SubscriptionController::class, 'uploadAttachment']);
        Route::delete('/{id}/attachments/{attachmentId}', [SubscriptionController::class, 'deleteAttachment']);
        Route::post('/{id}/ledger-sync', [SubscriptionOperationsController::class, 'syncToLedger']);
        Route::post('/{id}/members/sync', [SubscriptionOperationsController::class, 'syncMembers']);
        Route::post('/{id}/members/{memberId}/reclaim', [SubscriptionOperationsController::class, 'reclaimMember']);
        Route::post('/{id}/notice-milestones', [SubscriptionOperationsController::class, 'storeNoticeMilestone']);
    });
});
