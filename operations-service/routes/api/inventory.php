<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: Inventory-Phases-1-5 - Complete Inventory & Supply Chain Routes with Tiered RBAC
 */

use App\Http\Controllers\Api\V1\Inventory\InventoryAnalyticsCostingController;
use App\Http\Controllers\Api\V1\Inventory\InventoryAuditValuationController;
use App\Http\Controllers\Api\V1\Inventory\InventoryCoreController;
use App\Http\Controllers\Api\V1\Inventory\InventoryFulfillmentController;
use App\Http\Controllers\Api\V1\Inventory\InventoryGovernanceController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\PurchaseController;
use App\Http\Controllers\Api\V1\TransferController;
use Illuminate\Support\Facades\Route;

$readRoles = 'role:organization,organization_owner,owner,admin,tenant_admin,super_admin,outlet_manager,inventory_clerk,supervisor,accountant,cashier,employee';
$opsRoles = 'role:organization,organization_owner,owner,admin,tenant_admin,super_admin,outlet_manager,inventory_clerk';
$managerRoles = 'role:organization,organization_owner,owner,admin,tenant_admin,super_admin,outlet_manager';

Route::middleware(['auth:sanctum', 'module:inventory'])->group(function () use ($readRoles, $opsRoles, $managerRoles) {
    // Existing + New Read-Tier Routes
    Route::middleware($readRoles)->group(function () {
        Route::get('/inventory/balances', [InventoryController::class, 'balances']);
        Route::get('/inventory/nearby-outlets', [InventoryController::class, 'crossOutletStock']);
        Route::get('/inventory/cross-outlet-stock', [InventoryController::class, 'crossOutletStock']);
        Route::get('/inventory/movements', [InventoryController::class, 'movements']);
        Route::get('/inventory/expired', [InventoryController::class, 'expired']);
        Route::get('/inventory/batches', [InventoryController::class, 'batches']);
        Route::get('/inventory/transfers', [TransferController::class, 'index']);
        Route::get('/inventory/transfers/{id}', [TransferController::class, 'show']);
        Route::get('/purchases', [PurchaseController::class, 'purchases']);
        Route::get('/purchase-orders', [PurchaseController::class, 'purchaseOrders']);
        Route::get('/purchase-orders/reorder-suggestions', [PurchaseController::class, 'reorderSuggestions']);

        // Phase 1
        Route::get('/inventory/uoms', [InventoryCoreController::class, 'listUoms']);
        Route::get('/inventory/barcodes', [InventoryCoreController::class, 'listBarcodes']);
        Route::get('/inventory/locations', [InventoryCoreController::class, 'listLocations']);
        Route::get('/inventory/lots', [InventoryCoreController::class, 'listLots']);
        Route::get('/inventory/serials', [InventoryCoreController::class, 'listSerials']);
        Route::get('/inventory/fefo-pick', [InventoryCoreController::class, 'fefoPick']);

        // Phase 2
        Route::get('/inventory/three-way-match', [InventoryAuditValuationController::class, 'listThreeWayMatches']);
        Route::get('/inventory/stocktakes', [InventoryAuditValuationController::class, 'listStocktakes']);
        Route::get('/inventory/discrepancies', [InventoryAuditValuationController::class, 'listDiscrepancies']);
        Route::get('/inventory/valuation', [InventoryAuditValuationController::class, 'valuation']);

        // Phase 3
        Route::get('/inventory/analytics/abc', [InventoryAnalyticsCostingController::class, 'abcAnalytics']);
        Route::get('/inventory/analytics/forecast', [InventoryAnalyticsCostingController::class, 'demandForecast']);
        Route::get('/inventory/shrinkage-analytics', [InventoryAnalyticsCostingController::class, 'shrinkageAnalytics']);
        Route::get('/inventory/boms', [InventoryAnalyticsCostingController::class, 'listBoms']);
        Route::get('/inventory/landed-costs', [InventoryAnalyticsCostingController::class, 'listLandedCosts']);
        Route::get('/inventory/purchase-orders/fx-quote', [InventoryAnalyticsCostingController::class, 'fxQuote']);

        // Phase 4
        Route::get('/inventory/picking-waves', [InventoryFulfillmentController::class, 'listPickingWaves']);
        Route::get('/inventory/qc-inspections', [InventoryFulfillmentController::class, 'listQcInspections']);
        Route::get('/inventory/par-levels', [InventoryFulfillmentController::class, 'listParLevels']);

        // Phase 5
        Route::get('/inventory/asns', [InventoryGovernanceController::class, 'listAsns']);
        Route::get('/inventory/alert-rules', [InventoryGovernanceController::class, 'getAlertRules']);
        Route::get('/inventory/rtvs', [InventoryGovernanceController::class, 'listRtvs']);
        Route::get('/inventory/channel-buffers', [InventoryGovernanceController::class, 'listChannelBuffers']);
        Route::get('/inventory/audit-logs', [InventoryGovernanceController::class, 'listAuditLogs']);
        Route::get('/inventory/consignment-settlements', [InventoryGovernanceController::class, 'listConsignments']);
        Route::get('/inventory/periods', [InventoryGovernanceController::class, 'listPeriods']);
        Route::get('/inventory/catalog/push-branches', [InventoryGovernanceController::class, 'listCatalogPushes']);
        Route::get('/inventory/webhooks', [InventoryGovernanceController::class, 'listWebhooks']);
    });

    // Operations Tier (Clerks, Managers & Admins)
    Route::middleware($opsRoles)->group(function () {
        Route::post('/inventory/receive', [InventoryController::class, 'receive']);
        Route::post('/inventory/adjust', [InventoryController::class, 'adjust']);
        Route::post('/inventory/internal-consumption', [InventoryController::class, 'internalConsumption']);
        Route::post('/inventory/transfers', [TransferController::class, 'store']);
        Route::post('/inventory/transfers/{id}/receive', [TransferController::class, 'receive']);
        Route::patch('/inventory/transfers/{id}/dispute', [TransferController::class, 'dispute']);
        Route::patch('/inventory/transfers/{id}/resolve-dispute', [TransferController::class, 'resolveDispute']);

        Route::post('/purchase-orders', [PurchaseController::class, 'store']);
        Route::post('/purchase-orders/auto-reorder', [PurchaseController::class, 'autoReorder']);
        Route::patch('/purchase-orders/{id}/status', [PurchaseController::class, 'updateStatus']);
        Route::post('/purchase-orders/{id}/receive', [PurchaseController::class, 'receive']);

        // Phase 1
        Route::post('/inventory/uoms', [InventoryCoreController::class, 'storeUom']);
        Route::delete('/inventory/uoms/{id}', [InventoryCoreController::class, 'deleteUom'])->whereNumber('id');
        Route::post('/inventory/uoms/convert', [InventoryCoreController::class, 'convertUom']);
        Route::post('/inventory/barcodes/generate', [InventoryCoreController::class, 'generateBarcode']);
        Route::post('/inventory/locations', [InventoryCoreController::class, 'storeLocation']);
        Route::delete('/inventory/locations/{id}', [InventoryCoreController::class, 'deleteLocation'])->whereNumber('id');
        Route::post('/inventory/lots', [InventoryCoreController::class, 'storeLot']);
        Route::put('/inventory/lots/{id}', [InventoryCoreController::class, 'updateLot'])->whereNumber('id');
        Route::post('/inventory/serials', [InventoryCoreController::class, 'storeSerial']);
        Route::patch('/inventory/serials/{id}', [InventoryCoreController::class, 'updateSerial'])->whereNumber('id');

        // Phase 2
        Route::post('/inventory/three-way-match', [InventoryAuditValuationController::class, 'storeThreeWayMatch']);
        Route::post('/inventory/stocktakes', [InventoryAuditValuationController::class, 'storeStocktake']);
        Route::post('/inventory/stocktakes/{id}/count', [InventoryAuditValuationController::class, 'submitStocktakeCount'])->whereNumber('id');

        // Phase 3
        Route::post('/inventory/boms', [InventoryAnalyticsCostingController::class, 'storeBom']);
        Route::delete('/inventory/boms/{id}', [InventoryAnalyticsCostingController::class, 'deleteBom'])->whereNumber('id');
        Route::post('/inventory/boms/{id}/assemble', [InventoryAnalyticsCostingController::class, 'assembleBom'])->whereNumber('id');
        Route::post('/inventory/landed-costs', [InventoryAnalyticsCostingController::class, 'storeLandedCost']);

        // Phase 4
        Route::post('/inventory/offline-sync', [InventoryFulfillmentController::class, 'offlineSync']);
        Route::post('/inventory/picking-waves', [InventoryFulfillmentController::class, 'storePickingWave']);
        Route::put('/inventory/put-away/{id}', [InventoryFulfillmentController::class, 'updatePutAway'])->whereNumber('id');
        Route::post('/inventory/qc-inspections', [InventoryFulfillmentController::class, 'storeQcInspection']);
        Route::patch('/inventory/qc-inspections/{id}/decide', [InventoryFulfillmentController::class, 'decideQcInspection'])->whereNumber('id');
        Route::post('/inventory/par-levels', [InventoryFulfillmentController::class, 'storeParLevel']);
        Route::post('/inventory/replenishment/auto-balance', [InventoryFulfillmentController::class, 'autoBalance']);

        // Phase 5 Ops
        Route::post('/inventory/asns', [InventoryGovernanceController::class, 'storeAsn']);
        Route::patch('/inventory/asns/{id}', [InventoryGovernanceController::class, 'updateAsn'])->whereNumber('id');
        Route::post('/inventory/rtvs', [InventoryGovernanceController::class, 'storeRtv']);
        Route::patch('/inventory/rtvs/{id}', [InventoryGovernanceController::class, 'updateRtv'])->whereNumber('id');
        Route::put('/inventory/channel-buffers', [InventoryGovernanceController::class, 'upsertChannelBuffer']);
        Route::post('/inventory/consignment-settlements', [InventoryGovernanceController::class, 'storeConsignment']);
    });

    // Manager / Director Governance Tier
    Route::middleware($managerRoles)->group(function () {
        Route::patch('/inventory/discrepancies/{id}/approve', [InventoryAuditValuationController::class, 'approveDiscrepancy'])->whereNumber('id');
        Route::patch('/inventory/discrepancies/{id}/reject', [InventoryAuditValuationController::class, 'rejectDiscrepancy'])->whereNumber('id');
        Route::put('/inventory/alert-rules', [InventoryGovernanceController::class, 'updateAlertRules']);
        Route::post('/inventory/periods/close', [InventoryGovernanceController::class, 'closePeriod']);
        Route::post('/inventory/periods/reopen', [InventoryGovernanceController::class, 'reopenPeriod']);
        Route::post('/inventory/catalog/push-branches', [InventoryGovernanceController::class, 'pushCatalog']);
        Route::post('/inventory/webhooks', [InventoryGovernanceController::class, 'storeWebhook']);
        Route::delete('/inventory/webhooks/{id}', [InventoryGovernanceController::class, 'deleteWebhook'])->whereNumber('id');
        Route::post('/inventory/webhooks/deliveries/{id}/retry', [InventoryGovernanceController::class, 'retryDelivery'])->whereNumber('id');
    });
});
