<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-05
 * Task: Unified Cross-Module Notification Inbox Routes
 */

use App\Http\Controllers\System\NotificationInboxController;
use Illuminate\Support\Facades\Route;

Route::prefix('notifications')->group(function () {
    Route::get('/', [NotificationInboxController::class, 'index']);
    Route::get('/unread-count', [NotificationInboxController::class, 'unreadCount']);
    Route::post('/mark-all-read', [NotificationInboxController::class, 'markAllRead']);
    Route::patch('/{id}/read', [NotificationInboxController::class, 'markRead']);
    Route::delete('/{id}', [NotificationInboxController::class, 'destroy']);
});
