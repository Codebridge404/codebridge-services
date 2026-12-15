<?php

use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\ReconciliationController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public Webhook Callbacks (Bakong / ABA PayWay / KHQR)
|--------------------------------------------------------------------------
*/
Route::post('/payments/khqr-webhook', [PaymentController::class, 'khqrWebhook'])->middleware('throttle:60,1');
Route::post('/payments/callback', [PaymentController::class, 'khqrWebhook'])->middleware('throttle:60,1');
Route::post('/pos/payments/khqr-webhook', [PaymentController::class, 'khqrWebhook'])->middleware('throttle:60,1');
Route::post('/payment-callbacks/bakong', [PaymentController::class, 'khqrWebhook'])->middleware('throttle:60,1');
Route::post('/payment-callbacks/aba', [PaymentController::class, 'abaCallback'])->middleware('throttle:60,1');

/*
|--------------------------------------------------------------------------
| Payments & KHQR Processing (Protected)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'module:pos'])->group(function () {
    Route::middleware('role:organization,organization_owner,owner,admin,super_admin,outlet_manager,supervisor,cashier')->group(function () {
        Route::post('/payments/khqr/generate', [PaymentController::class, 'generateKhqr']);
        Route::match(['get', 'post'], '/payments/{id}/status', [PaymentController::class, 'checkStatus']);
        Route::post('/payments/{id}/confirm-hash', [PaymentController::class, 'confirmHash']);
    });

    Route::middleware('role:organization,organization_owner,owner,admin,super_admin,outlet_manager,accountant,supervisor')->group(function () {
        Route::post('/payments/{id}/simulate-pay', [PaymentController::class, 'simulatePay']);

        // Payment Reconciliation
        Route::post('/reconciliation/run', [ReconciliationController::class, 'run']);
        Route::post('/reconciliation/classify', [ReconciliationController::class, 'classify']);
        Route::get('/reconciliation/exceptions', [ReconciliationController::class, 'exceptions']);
        Route::post('/reconciliation/exceptions/{id}/resolve', [ReconciliationController::class, 'resolveException']);
    });
});
