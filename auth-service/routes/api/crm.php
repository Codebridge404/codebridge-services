<?php

use App\Http\Controllers\Crm\CrmController;
use App\Http\Controllers\Organization\AttendanceController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| CRM (Customer Relationship Management)
|--------------------------------------------------------------------------
*/
Route::prefix('crm')->middleware('can:crm.leads.manage')->group(function () {
    Route::get('/deals', [CrmController::class, 'deals']);
    Route::post('/deals', [CrmController::class, 'storeDeal']);
    Route::put('/deals/{id}', [CrmController::class, 'updateDeal']);
    Route::delete('/deals/{id}', [CrmController::class, 'destroyDeal']);

    Route::get('/leads', [CrmController::class, 'leads']);
    Route::post('/leads', [CrmController::class, 'storeLead']);

    Route::get('/activities', [CrmController::class, 'activities']);
    Route::post('/activities', [CrmController::class, 'storeActivity']);
    Route::get('/kpis', [CrmController::class, 'kpis']);
});

/*
|--------------------------------------------------------------------------
| Attendance & Staff Clock-In/Clock-Out
|--------------------------------------------------------------------------
*/
Route::middleware('role:organization,organization_owner,owner,admin,tenant_admin,employee,outlet_manager,supervisor,inventory_clerk,accountant,hr_manager,crm_manager,cashier,meeting_organizer,super_admin,platform_ops,platform_billing,platform_support,platform_devops,platform_auditor')->group(function () {
    Route::get('/attendance', [AttendanceController::class, 'index']);
    Route::post('/attendance/clock-in', [AttendanceController::class, 'clockIn']);
    Route::post('/attendance/clock-out', [AttendanceController::class, 'clockOut']);
});
