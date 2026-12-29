<?php

use App\Http\Controllers\Crm\CustomerController;
use App\Http\Controllers\Crm\CustomerLoyaltyController;
use App\Http\Controllers\Crm\GiftCardController;
use App\Http\Controllers\Crm\StoreCreditInvoiceController;
use App\Http\Controllers\Organization\DepartmentController;
use App\Http\Controllers\Organization\EmployeeController;
use App\Http\Controllers\Organization\OrganizationSuiteController;
use App\Http\Controllers\Organization\OutletController;
use App\Http\Controllers\Organization\SupplierController;
use App\Http\Controllers\Security\AuditLogController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Organization Read-Only Endpoints
|--------------------------------------------------------------------------
*/
Route::get('/outlets', [OutletController::class, 'index']);
Route::get('/departments', [DepartmentController::class, 'index'])
    ->middleware('role:organization,organization_owner,owner,admin,tenant_admin,hr_manager,crm_manager,outlet_manager,supervisor,employee,meeting_organizer,super_admin');
Route::get('/suppliers', [SupplierController::class, 'index'])
    ->middleware('role:organization,organization_owner,owner,admin,tenant_admin,outlet_manager,inventory_clerk,accountant,super_admin');
Route::get('/customers', [CustomerController::class, 'index'])
    ->middleware('role:organization,organization_owner,owner,admin,tenant_admin,crm_manager,outlet_manager,accountant,cashier,super_admin');

/*
|--------------------------------------------------------------------------
| Organization Management & Administrative Mutations
|--------------------------------------------------------------------------
*/
Route::middleware('role:organization,admin,super_admin,outlet_manager')->group(function () {
    // Outlets CRUD & POS Business Profiles
    Route::get('/outlets/business-profiles', [OutletController::class, 'listBusinessProfiles']);
    Route::get('/outlets/staff-transfers', [OrganizationSuiteController::class, 'listStaffTransfers']);
    Route::post('/outlets', [OutletController::class, 'store'])->middleware('quota:outlets');
    Route::put('/outlets/{id}', [OutletController::class, 'update']);
    Route::delete('/outlets/{id}', [OutletController::class, 'destroy']);
    Route::get('/outlets/{id}/terminal-settings', [OutletController::class, 'getTerminalSettings']);
    Route::patch('/outlets/{id}/terminal-settings', [OutletController::class, 'updateTerminalSettings']);
    Route::get('/outlets/{id}/business-profile', [OutletController::class, 'getBusinessProfile']);
    Route::patch('/outlets/{id}/business-profile', [OutletController::class, 'updateBusinessProfile']);
    Route::post('/outlets/{id}/receipt-branding', [OutletController::class, 'updateReceiptBranding']);

    // Suppliers CRUD
    Route::post('/suppliers', [SupplierController::class, 'store']);
    Route::put('/suppliers/{id}', [SupplierController::class, 'update']);
    Route::delete('/suppliers/{id}', [SupplierController::class, 'destroy']);
});

// HRM Directory & Departments Management (Org Admins, Outlet Managers & HR Managers)
Route::middleware('role:organization,organization_owner,owner,admin,tenant_admin,super_admin,outlet_manager,hr_manager')->group(function () {
    Route::post('/departments', [DepartmentController::class, 'store']);
    Route::put('/departments/{id}', [DepartmentController::class, 'update']);
    Route::delete('/departments/{id}', [DepartmentController::class, 'destroy']);

    Route::get('/employees', [EmployeeController::class, 'index']);
    Route::post('/employees', [EmployeeController::class, 'store']);
    Route::put('/employees/{id}', [EmployeeController::class, 'update']);
    Route::delete('/employees/{id}', [EmployeeController::class, 'destroy']);
});

// CRM Customers, Loyalty, Gift Cards & Vouchers (Org Admins, Outlet Managers & CRM Managers)
Route::middleware('role:organization,organization_owner,owner,admin,tenant_admin,super_admin,outlet_manager,crm_manager')->group(function () {
    Route::get('/gift-cards', [GiftCardController::class, 'index']);
    Route::post('/gift-cards', [GiftCardController::class, 'store'])->middleware('throttle:30,1');

    Route::post('/customers', [CustomerController::class, 'store']);
    Route::put('/customers/{id}', [CustomerController::class, 'update']);
    Route::delete('/customers/{id}', [CustomerController::class, 'destroy']);
    Route::middleware('throttle:30,1')->group(function () {
        Route::post('/customers/{id}/store-credit', [CustomerLoyaltyController::class, 'adjustStoreCredit']);
        Route::post('/customers/{id}/loyalty', [CustomerLoyaltyController::class, 'adjustLoyaltyPoints']);
        Route::post('/customers/{id}/convert-points', [CustomerLoyaltyController::class, 'convertPointsToCredit']);
        Route::post('/customers/{id}/credit/topup-invoice', [StoreCreditInvoiceController::class, 'topUp']);
        Route::post('/vouchers/issue', [StoreCreditInvoiceController::class, 'issueVoucher']);
        Route::post('/vouchers/redeem', [StoreCreditInvoiceController::class, 'redeemVoucher']);
    });
    Route::get('/customers/{id}/history', [CustomerLoyaltyController::class, 'getHistory']);

    Route::get('/customers/{id}/credit/invoices', [StoreCreditInvoiceController::class, 'customerInvoices']);
    Route::get('/customers/credit/invoices/{invoiceId}', [StoreCreditInvoiceController::class, 'showInvoice']);
    Route::get('/customers/{id}/credit/statement', [StoreCreditInvoiceController::class, 'statement']);
    Route::post('/customers/credit/process-expirations', [StoreCreditInvoiceController::class, 'expireNow']);

    Route::get('/vouchers', [StoreCreditInvoiceController::class, 'vouchers']);
});

Route::get('/audit-logs', [AuditLogController::class, 'index'])
    ->middleware('role:organization,organization_owner,owner,admin,tenant_admin');

Route::middleware('role:organization,organization_owner,owner,admin,tenant_admin,super_admin,outlet_manager')->group(function () {
    Route::get('/outlets/{id}/hours', [OrganizationSuiteController::class, 'getOutletHours']);
    Route::put('/outlets/{id}/hours', [OrganizationSuiteController::class, 'updateOutletHours']);
});

Route::post('/outlets/{id}/transfer-staff', [OrganizationSuiteController::class, 'transferStaff'])
    ->whereNumber('id')
    ->middleware('role:organization,organization_owner,owner,admin,tenant_admin,super_admin');
