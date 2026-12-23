<?php

use App\Http\Controllers\Internal\ApprovalRuleController;
use App\Http\Controllers\Internal\InternalSecurityStateController;
use App\Http\Middleware\InternalServiceAuthMiddleware;
use Illuminate\Support\Facades\Route;

Route::middleware([InternalServiceAuthMiddleware::class, 'throttle:300,1'])
    ->prefix('internal')
    ->group(function () {
        Route::post('/approval-rule', ApprovalRuleController::class);
        Route::get('/security-state/{type}/{id}', [InternalSecurityStateController::class, 'show']);
    });
