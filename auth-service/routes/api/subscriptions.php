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
    // Phase 1 & 2 Static Routes
    Route::get('/catalog', [SubscriptionController::class, 'catalog']);
    Route::get('/forecast', [SubscriptionController::class, 'forecast']);
    Route::get('/alerts', [SubscriptionController::class, 'alerts']);
    Route::get('/insights', [SubscriptionController::class, 'insights']);
    Route::get('/budgets', [SubscriptionController::class, 'budgets']);
    Route::post('/budgets', [SubscriptionController::class, 'storeBudget']);
    Route::delete('/budgets/{budgetId}', [SubscriptionController::class, 'destroyBudget']);
    Route::get('/calendar/feed.ics', [SubscriptionController::class, 'calendarFeed']);
    Route::get('/export/csv', [SubscriptionController::class, 'exportCsv']);

    // Phase 3 & 4 Operations Routes
    Route::post('/import/csv', [SubscriptionOperationsController::class, 'importCsv']);
    Route::get('/import/batches', [SubscriptionOperationsController::class, 'importBatches']);
    Route::post('/import/{batchUuid}/rollback', [SubscriptionOperationsController::class, 'rollbackImport']);
    Route::get('/exchange-rates', [SubscriptionOperationsController::class, 'exchangeRates']);
    Route::post('/exchange-rates/sync', [SubscriptionOperationsController::class, 'syncExchangeRates'])
        ->middleware('role:super_admin');
    Route::post('/payments/khqr-match', [SubscriptionOperationsController::class, 'matchKhqrPayment']);
    Route::get('/ledger-syncs', [SubscriptionOperationsController::class, 'ledgerSyncs']);
    Route::get('/webhooks', [SubscriptionOperationsController::class, 'listWebhooks']);
    Route::post('/webhooks', [SubscriptionOperationsController::class, 'storeWebhook']);
    Route::delete('/webhooks/{webhookUuid}', [SubscriptionOperationsController::class, 'deleteWebhook']);
    Route::get('/quota-status', [SubscriptionOperationsController::class, 'quotaStatus']);

    // Phase 5 Enterprise Routes
    Route::post('/ocr/invoice-extract', [SubscriptionEnterpriseController::class, 'ocrExtract']);
    Route::get('/shadow-it/detect', [SubscriptionEnterpriseController::class, 'detectShadowIt']);
    Route::post('/shadow-it/resolve', [SubscriptionEnterpriseController::class, 'resolveShadowIt']);
    Route::get('/benchmarks/{category}', [SubscriptionEnterpriseController::class, 'benchmarks']);
    Route::post('/integrations/sso-sync', [SubscriptionEnterpriseController::class, 'ssoSync']);
    Route::get('/payments/virtual-card', [SubscriptionEnterpriseController::class, 'listVirtualCards']);
    Route::post('/payments/virtual-card', [SubscriptionEnterpriseController::class, 'createVirtualCard']);
    Route::patch('/payments/virtual-card/{cardUuid}/toggle', [SubscriptionEnterpriseController::class, 'toggleVirtualCard']);
    Route::get('/vendors/compliance', [SubscriptionEnterpriseController::class, 'listCompliance']);
    Route::post('/vendors/compliance', [SubscriptionEnterpriseController::class, 'storeCompliance']);
    Route::get('/procurement/requests', [SubscriptionEnterpriseController::class, 'listProcurement']);
    Route::post('/procurement/requests', [SubscriptionEnterpriseController::class, 'createProcurement']);
    Route::put('/procurement/{id}/approve', [SubscriptionEnterpriseController::class, 'approveProcurement']);
    Route::get('/billing/intercompany-recharge', [SubscriptionEnterpriseController::class, 'listIntercompany']);
    Route::post('/billing/intercompany-recharge', [SubscriptionEnterpriseController::class, 'createIntercompanyRecharge']);
    Route::get('/contracts/co-terming', [SubscriptionEnterpriseController::class, 'coTerming']);
    Route::get('/tax/ledgers', [SubscriptionEnterpriseController::class, 'listTaxLedgers']);
    Route::post('/tax/calculate', [SubscriptionEnterpriseController::class, 'calculateTax']);
    Route::get('/forecast/annual', [SubscriptionEnterpriseController::class, 'annualScenarioForecast']);

    // Core CRUD & Sub-Resource Routes
    Route::get('/', [SubscriptionController::class, 'index']);
    Route::post('/', [SubscriptionController::class, 'store'])->middleware('subscription_quota');
    Route::get('/{id}', [SubscriptionController::class, 'show']);
    Route::match(['put', 'patch'], '/{id}', [SubscriptionController::class, 'update']);
    Route::delete('/{id}', [SubscriptionController::class, 'destroy']);

    Route::get('/{id}/price-history', [SubscriptionController::class, 'priceHistory']);
    Route::get('/{id}/splits', [SubscriptionController::class, 'getSplits']);
    Route::post('/{id}/splits', [SubscriptionController::class, 'saveSplits']);
    Route::get('/{id}/attachments', [SubscriptionController::class, 'listAttachments']);
    Route::post('/{id}/attachments', [SubscriptionController::class, 'uploadAttachment']);
    Route::get('/{id}/attachments/{attachmentId}/download', [SubscriptionController::class, 'downloadAttachment']);
    Route::delete('/{id}/attachments/{attachmentId}', [SubscriptionController::class, 'deleteAttachment']);

    Route::post('/{id}/ledger-sync', [SubscriptionOperationsController::class, 'syncToLedger']);
    Route::get('/{id}/members', [SubscriptionOperationsController::class, 'listMembers']);
    Route::post('/{id}/members/sync', [SubscriptionOperationsController::class, 'syncMembers']);
    Route::post('/{id}/members/{memberId}/reclaim', [SubscriptionOperationsController::class, 'reclaimMember']);
    Route::get('/{id}/notice-milestones', [SubscriptionOperationsController::class, 'listNoticeMilestones']);
    Route::post('/{id}/notice-milestones', [SubscriptionOperationsController::class, 'storeNoticeMilestone']);
});
