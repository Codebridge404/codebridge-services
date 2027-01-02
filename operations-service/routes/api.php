<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-19
 * Task: POS-Enterprise-Suite - Register pos_suite.php routes
 */

use App\Http\Controllers\HealthController;
use App\Http\Controllers\Internal\InternalDiagnosticsController;
use App\Http\Controllers\Internal\InternalHrmSyncController;
use App\Http\Controllers\Internal\InternalOperationsSyncController;
use App\Http\Controllers\Internal\OrganizationReportController;
use App\Http\Middleware\InternalServiceAuthMiddleware;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    /*
    |--------------------------------------------------------------------------
    | Microservice Health Check & Internal Service Diagnostics
    |--------------------------------------------------------------------------
    */
    Route::get('/health', [HealthController::class, 'health']);
    Route::middleware([InternalServiceAuthMiddleware::class, 'throttle:120,1'])
        ->prefix('internal')
        ->group(function () {
            Route::post('/organization-report', OrganizationReportController::class);
            Route::get('/diagnostics/metrics', [InternalDiagnosticsController::class, 'metrics']);
            Route::get('/search', [InternalOperationsSyncController::class, 'search']);
            Route::get('/deliveries', [InternalOperationsSyncController::class, 'deliveries']);
            Route::get('/deliveries/{id}', [InternalOperationsSyncController::class, 'deliveries'])->whereNumber('id');
            Route::post('/deliveries/{id}/replay', [InternalOperationsSyncController::class, 'replayDelivery']);
            Route::get('/audit-logs', [InternalOperationsSyncController::class, 'auditLogs']);
            Route::get('/hrm/pos-commissions', [InternalHrmSyncController::class, 'posCommissions']);
            Route::post('/hrm/payroll-expense', [InternalHrmSyncController::class, 'recordPayrollExpense']);
            Route::get('/hrm/employees/{userId}/inventory-actions', [InternalHrmSyncController::class, 'inventoryActions'])->whereNumber('userId');
        });

    /*
    |--------------------------------------------------------------------------
    | Modular Domain Route Files
    |--------------------------------------------------------------------------
    */
    require __DIR__.'/api/catalog.php';
    require __DIR__.'/api/inventory.php';
    require __DIR__.'/api/sales.php';
    require __DIR__.'/api/shifts.php';
    require __DIR__.'/api/payments.php';
    require __DIR__.'/api/finance.php';
    require __DIR__.'/api/reports.php';
    require __DIR__.'/api/currencies.php';
    require __DIR__.'/api/pos_bff.php';
    require __DIR__.'/api/pos_suite.php';
});
