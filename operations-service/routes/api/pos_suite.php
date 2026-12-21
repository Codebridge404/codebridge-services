<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-19
 * Task: POS-Enterprise-Suite (BE #26–#33, #37–#42) - POS Enterprise Suite Routes with Tiered RBAC
 */

use App\Http\Controllers\Api\V1\Pos\PosHospitalityController;
use App\Http\Controllers\Api\V1\Pos\PosIntegrationsController;
use App\Http\Controllers\Api\V1\Pos\PosStoredValueAndHardwareController;
use App\Http\Middleware\PosPinLockout;
use Illuminate\Support\Facades\Route;

$posReadRoles = 'role:organization,organization_owner,owner,admin,tenant_admin,super_admin,outlet_manager,supervisor,cashier,accountant,inventory_clerk,employee';
$posCashierRoles = 'role:organization,organization_owner,owner,admin,tenant_admin,super_admin,outlet_manager,supervisor,cashier';
$posManagerRoles = 'role:organization,organization_owner,owner,admin,tenant_admin,super_admin,outlet_manager,supervisor';

Route::middleware(['auth:sanctum', 'module:pos'])->group(function () use ($posReadRoles, $posCashierRoles, $posManagerRoles) {
    Route::middleware(['module:finance', 'role:organization,organization_owner,owner,admin,tenant_admin,super_admin,accountant'])->group(function () {
        Route::post('/pos/shifts/{shiftId}/sync-link', [PosIntegrationsController::class, 'syncShiftLink'])->whereNumber('shiftId');
    });

    // Read Tier
    Route::middleware($posReadRoles)->group(function () {
        // BE #26 Tips Summary
        Route::get('/pos/tips/summary', [PosHospitalityController::class, 'tipsSummary']);

        // BE #27 Reservations
        Route::get('/pos/tables/reservations', [PosHospitalityController::class, 'listReservations']);

        // BE #29 Time-Based Promotions
        Route::get('/pos/promotions/time-based', [PosHospitalityController::class, 'listPromotions']);

        // BE #37 Product Modifiers
        Route::get('/pos/products/{productId}/modifiers', [PosIntegrationsController::class, 'listModifiers'])->whereNumber('productId');

        // BE #38 & #39 Shift GL & HRM Links
        Route::get('/pos/shifts/links', [PosIntegrationsController::class, 'listShiftLinks']);

        // BE #40 Online Orders
        Route::get('/pos/online-orders', [PosIntegrationsController::class, 'listOnlineOrders']);

        // BE #41 Registers
        Route::get('/pos/registers', [PosIntegrationsController::class, 'listRegisters']);

        // BE #42 EAN-13 Variable-Weight / Scale Barcode Lookup
        Route::get('/pos/barcodes/{code}', [PosIntegrationsController::class, 'lookupBarcode']);
    });

    // Cashier / Front-of-House Operations Tier
    Route::middleware($posCashierRoles)->group(function () {
        Route::get('/pos/loyalty/customer-profile', [PosStoredValueAndHardwareController::class, 'getLoyaltyProfile']);
        Route::get('/pos/gift-cards/lookup', [PosStoredValueAndHardwareController::class, 'lookupGiftCard']);
        Route::get('/pos/gift-cards', [PosStoredValueAndHardwareController::class, 'listGiftCards']);
        // BE #26 Record Tip
        Route::post('/pos/tips', [PosHospitalityController::class, 'storeTip']);

        // BE #27 Create/Update Reservation
        Route::post('/pos/tables/reservations', [PosHospitalityController::class, 'storeReservation']);
        Route::put('/pos/tables/reservations/{id}', [PosHospitalityController::class, 'updateReservation'])->whereNumber('id');

        // BE #30 Issue & Redeem Gift Cards / Store Credit
        Route::post('/pos/store-credit/redeem', [PosStoredValueAndHardwareController::class, 'redeemStoreCredit'])->middleware(['throttle:10,1,pos-pin:', PosPinLockout::class]);

        // BE #31 Queue Hardware Print Job
        Route::post('/pos/hardware/print-job', [PosStoredValueAndHardwareController::class, 'queuePrintJob']);

        // BE #32 Supervisor PIN Override & Void Sale (enforces verified supervisor PIN in controller)
        Route::post('/pos/supervisors/override', [PosStoredValueAndHardwareController::class, 'supervisorOverride'])->middleware(['throttle:10,1,pos-pin:', PosPinLockout::class]);
        Route::post('/pos/sales/{id}/void', [PosStoredValueAndHardwareController::class, 'voidSale'])->whereNumber('id')->middleware(['throttle:10,1,pos-pin:', PosPinLockout::class]);

        // BE #33 Redeem Loyalty Points
        Route::post('/pos/loyalty/customer-profile', [PosStoredValueAndHardwareController::class, 'redeemLoyaltyPoints']);

        // BE #40 Online Order Dispatch
        Route::post('/pos/online-orders/{id}/dispatch', [PosIntegrationsController::class, 'dispatchOnlineOrder'])->whereNumber('id');
    });

    // Manager / Supervisor Configuration Tier
    Route::middleware($posManagerRoles)->group(function () {
        Route::post('/pos/gift-cards', [PosStoredValueAndHardwareController::class, 'issueGiftCard']);
        Route::get('/pos/kds/routes', [PosHospitalityController::class, 'listKdsRoutes']);
        Route::get('/pos/hardware/printers', [PosStoredValueAndHardwareController::class, 'listPrinters']);
        // BE #28 KDS Routing Rule Upsert
        Route::post('/pos/kds/route', [PosHospitalityController::class, 'upsertKdsRoute']);

        // BE #29 Time-Based Promotions CRUD
        Route::post('/pos/promotions/time-based', [PosHospitalityController::class, 'storePromotion']);
        Route::patch('/pos/promotions/time-based/{id}', [PosHospitalityController::class, 'updatePromotion'])->whereNumber('id');

        // BE #31 Printer Setup
        Route::post('/pos/hardware/printers', [PosStoredValueAndHardwareController::class, 'storePrinter']);

        // BE #37 Product Modifiers Setup
        Route::post('/pos/products/{productId}/modifiers', [PosIntegrationsController::class, 'storeModifier'])->whereNumber('productId');

        // BE #41 Register Management
        Route::post('/pos/registers', [PosIntegrationsController::class, 'storeRegister']);
        Route::patch('/pos/registers/{id}', [PosIntegrationsController::class, 'updateRegister'])->whereNumber('id');
    });
});
