<?php

use App\Http\Controllers\Organization\UserController;
use App\Http\Controllers\System\RoleController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Dynamic RBAC Roles Management
|--------------------------------------------------------------------------
*/
Route::middleware('role:organization,admin,super_admin,outlet_manager')->group(function () {
    Route::get('/roles', [RoleController::class, 'index']);
    Route::get('/roles/presets', [RoleController::class, 'presets']);
    Route::post('/roles', [RoleController::class, 'store']);
    Route::post('/roles/{id}/clone', [RoleController::class, 'clone']);
    Route::get('/roles/permissions', [UserController::class, 'permissions']);
    Route::get('/roles/{id}', [RoleController::class, 'show']);
    Route::put('/roles/{id}', [RoleController::class, 'update']);
    Route::delete('/roles/{id}', [RoleController::class, 'destroy']);
});
