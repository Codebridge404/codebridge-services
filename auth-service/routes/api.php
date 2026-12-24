<?php

use App\Http\Controllers\HealthController;
use App\Http\Controllers\Meeting\MeetingController;
use App\Http\Controllers\Meeting\MeetingIssueController;
use App\Http\Controllers\Organization\TenantController;
use App\Http\Controllers\System\MaintenanceController;
use App\Http\Controllers\System\PlatformModuleController;
use App\Http\Controllers\System\SuperAdminPhase2Controller;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    /*
    |--------------------------------------------------------------------------
    | Microservice Health Check
    |--------------------------------------------------------------------------
    */
    Route::get('/health', [HealthController::class, 'health']);
    Route::get('/maintenance/status', [MaintenanceController::class, 'publicStatus']);
    Route::get('/public/status', [SuperAdminPhase2Controller::class, 'publicStatus'])->middleware('throttle:60,1');

    /*
    |--------------------------------------------------------------------------
    | Public Endpoints & Kiosk Displays
    |--------------------------------------------------------------------------
    */
    Route::get('/platform-modules', [PlatformModuleController::class, 'index']);
    Route::get('/platform-modules/{id}', [PlatformModuleController::class, 'show']);
    Route::post('/meeting-rooms/{roomId}/issues/public', [MeetingIssueController::class, 'report'])
        ->middleware('throttle:10,1')->name('meetings.public-issue');
    Route::get('/meetings/room-display/{roomId}', [MeetingController::class, 'roomDisplay']);
    Route::post('/meetings/{id}/check-in/public', [MeetingController::class, 'checkIn'])
        ->middleware(['signed', 'throttle:30,1'])->name('meetings.public-check-in');

    /*
    |--------------------------------------------------------------------------
    | Authentication & Identity Routes
    |--------------------------------------------------------------------------
    */
    require __DIR__.'/api/auth.php';
    require __DIR__.'/api/internal.php';
    require __DIR__.'/api/billing.php';

    /*
    |--------------------------------------------------------------------------
    | Workspace Provisioning (Authenticated Account Session Required; Pre-Workspace)
    |--------------------------------------------------------------------------
    */
    Route::middleware(['auth:sanctum', 'pos_scope'])->group(function () {
        Route::post('/tenants/register', [TenantController::class, 'register']);
    });

    /*
    |--------------------------------------------------------------------------
    | Protected Routes (Authenticated via Sanctum)
    |--------------------------------------------------------------------------
    */
    Route::middleware(['auth:sanctum', 'pos_scope', 'workspace', 'api_rate_limit:standard'])->group(function () {
        require __DIR__.'/api/users.php';
        require __DIR__.'/api/roles.php';
        require __DIR__.'/api/permissions.php';
        require __DIR__.'/api/pos_pins.php';
        require __DIR__.'/api/tenants.php';
        require __DIR__.'/api/subscriptions.php';
        require __DIR__.'/api/api_keys.php';
        require __DIR__.'/api/api_clients.php';
        require __DIR__.'/api/organization.php';
        require __DIR__.'/api/hrm.php';
        require __DIR__.'/api/notifications.php';
        require __DIR__.'/api/notification_providers.php';
        require __DIR__.'/api/crm.php';
        require __DIR__.'/api/security_events.php';
        require __DIR__.'/api/request_logs.php';
        require __DIR__.'/api/refresh_tokens.php';
        require __DIR__.'/api/user_sessions.php';
        require __DIR__.'/api/telegram_alerts.php';
        Route::middleware('meeting_access')->group(function () {
            require __DIR__.'/api/meetings.php';
        });
        require __DIR__.'/api/super_admin.php';
        require __DIR__.'/api/admin.php';
    });
});
