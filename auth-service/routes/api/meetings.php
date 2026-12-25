<?php

use App\Http\Controllers\Meeting\MeetingActionItemController;
use App\Http\Controllers\Meeting\MeetingController;
use App\Http\Controllers\Meeting\MeetingIssueController;
use App\Http\Controllers\Meeting\MeetingLogisticsController;
use App\Http\Controllers\Meeting\MeetingMinutesController;
use App\Http\Controllers\Meeting\MeetingNotificationController;
use App\Http\Controllers\Meeting\MeetingRoomController;
use App\Http\Controllers\Meeting\MeetingSettingController;
use App\Http\Controllers\Meeting\MeetingTelegramController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Meeting Management Systems (MMS)
|--------------------------------------------------------------------------
*/
Route::get('/meetings/stats', [MeetingController::class, 'stats']);
Route::get('/meetings/analytics/costs', [MeetingController::class, 'analyticsCosts']);
Route::get('/meetings/analytics/catering', [MeetingController::class, 'cateringBudgetSummary']);
Route::get('/meetings/hrm-availability', [MeetingController::class, 'hrmAvailability']);
Route::get('/meetings', [MeetingController::class, 'index']);
Route::post('/meetings', [MeetingController::class, 'store']);
// MMS Governance & Specific Meeting by ID
Route::whereNumber('id')->group(function () {
    Route::get('/meetings/{id}', [MeetingController::class, 'show']);
    Route::put('/meetings/{id}', [MeetingController::class, 'update']);
    Route::delete('/meetings/{id}', [MeetingController::class, 'destroy']);
    Route::post('/meetings/{id}/check-in', [MeetingController::class, 'checkIn']);
    Route::post('/meetings/{id}/check-in-badge', [MeetingController::class, 'checkInBadge']);
    Route::post('/meetings/{id}/provision-video', [MeetingController::class, 'provisionVideoLink']);
    Route::post('/meetings/{id}/post-expense', [MeetingController::class, 'postExpense']);
    Route::get('/meetings/{id}/feedback', [MeetingController::class, 'getFeedback']);
    Route::post('/meetings/{id}/feedback', [MeetingController::class, 'submitFeedback']);
    Route::get('/meetings/{id}/visitor-passes', [MeetingController::class, 'visitorPasses']);
    Route::post('/meetings/{id}/visitor-passes', [MeetingController::class, 'issueVisitorPass']);
    Route::post('/meetings/{id}/ai-summarize', [MeetingController::class, 'aiSummarize']);
    Route::get('/meetings/{id}/ics', [MeetingController::class, 'exportIcs']);

    Route::patch('/meetings/{id}/approve', [MeetingController::class, 'approve']);
    Route::patch('/meetings/{id}/reject', [MeetingController::class, 'reject']);
    Route::patch('/meetings/{id}/end-early', [MeetingController::class, 'endEarly']);
    Route::patch('/meetings/{id}/cancel', [MeetingController::class, 'cancel']);
    Route::patch('/meetings/{id}/rsvp', [MeetingController::class, 'rsvp']);

    Route::get('/meetings/{id}/attachments', [MeetingController::class, 'attachments']);
    Route::post('/meetings/{id}/attachments', [MeetingController::class, 'storeAttachment']);
    Route::delete('/meetings/{id}/attachments/{attachmentId}', [MeetingController::class, 'destroyAttachment']);

    Route::get('/meetings/{id}/minutes', [MeetingMinutesController::class, 'show']);
    Route::post('/meetings/{id}/minutes', [MeetingMinutesController::class, 'storeOrUpdate']);

    Route::get('/meetings/{id}/actions', [MeetingActionItemController::class, 'meetingActions']);
    Route::post('/meetings/{id}/actions', [MeetingActionItemController::class, 'store']);
});

// Meeting Rooms
Route::get('/meeting-rooms', [MeetingRoomController::class, 'index']);
Route::post('/meeting-rooms', [MeetingRoomController::class, 'store']);
Route::put('/meeting-rooms/{id}', [MeetingRoomController::class, 'update']);
Route::delete('/meeting-rooms/{id}', [MeetingRoomController::class, 'destroy']);

Route::post('/meetings/recurring/preview', [MeetingController::class, 'previewRecurring']);
Route::post('/meetings/visitor-passes/{passCode}/check-in', [MeetingController::class, 'checkInVisitorPass']);
Route::get('/meetings/actions/my', [MeetingActionItemController::class, 'myActions']);
Route::patch('/meetings/actions/{id}/status', [MeetingActionItemController::class, 'updateStatus']);
Route::delete('/meetings/actions/{id}', [MeetingActionItemController::class, 'destroy']);

// Equipment & Logistics Inventory
Route::get('/meetings/materials', [MeetingLogisticsController::class, 'getMaterials']);
Route::post('/meetings/materials', [MeetingLogisticsController::class, 'storeMaterial']);
Route::put('/meetings/materials/{id}', [MeetingLogisticsController::class, 'updateMaterial']);
Route::post('/meetings/materials/{id}/sync-inventory', [MeetingLogisticsController::class, 'syncInventory']);
Route::delete('/meetings/materials/{id}', [MeetingLogisticsController::class, 'deleteMaterial']);

// Dedicated Support Staff Roster
Route::get('/meetings/staff', [MeetingLogisticsController::class, 'getStaff']);
Route::post('/meetings/staff', [MeetingLogisticsController::class, 'storeStaff']);
Route::put('/meetings/staff/{id}', [MeetingLogisticsController::class, 'updateStaff']);
Route::delete('/meetings/staff/{id}', [MeetingLogisticsController::class, 'deleteStaff']);

// Room Defect & Facility Issues
Route::get('/meetings/issues', [MeetingIssueController::class, 'index']);
Route::post('/meeting-rooms/{roomId}/issues', [MeetingIssueController::class, 'report']);
// Deprecated alias (canonical: POST /api/v1/meeting-rooms/{roomId}/issues)
Route::post('/meetings/rooms/{roomId}/issues', [MeetingIssueController::class, 'report'])
    ->middleware('deprecated_route:/api/v1/meeting-rooms/{roomId}/issues');
Route::patch('/meetings/issues/{id}/status', [MeetingIssueController::class, 'updateStatus']);

// In-App Notifications
Route::get('/meetings/notifications', [MeetingNotificationController::class, 'index']);
Route::patch('/meetings/notifications/{id}/read', [MeetingNotificationController::class, 'markRead']);
Route::post('/meetings/notifications/mark-all-read', [MeetingNotificationController::class, 'markAllRead']);

// Runtime Governance & Dynamic System Settings
Route::get('/meetings/system-settings', [MeetingSettingController::class, 'index']);
Route::put('/meetings/system-settings/batch', [MeetingSettingController::class, 'batchUpdate']);
Route::post('/meetings/system-settings/reset', [MeetingSettingController::class, 'reset']);

// Telegram Bot Alerts Gateway & Dynamic Templates Engine
Route::get('/meetings/telegram/status', [MeetingTelegramController::class, 'status']);
Route::get('/meetings/telegram/config', [MeetingTelegramController::class, 'config']);
Route::put('/meetings/telegram/config', [MeetingTelegramController::class, 'updateConfig']);
Route::post('/meetings/telegram/validate-token', [MeetingTelegramController::class, 'validateToken']);
Route::post('/meetings/telegram/test', [MeetingTelegramController::class, 'test']);
Route::get('/meetings/telegram/templates', [MeetingTelegramController::class, 'templates']);
Route::put('/meetings/telegram/templates/{type}', [MeetingTelegramController::class, 'updateTemplate']);
Route::post('/meetings/telegram/templates/{type}/reset', [MeetingTelegramController::class, 'resetTemplate']);
Route::post('/meetings/telegram/templates/preview', [MeetingTelegramController::class, 'previewTemplate']);
