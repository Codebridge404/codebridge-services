<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: SuperAdmin-Platform - Register BE #7, #8, #14, #15, #20, #26, #27, #28, #39, #40, #41 routes
 */

use App\Http\Controllers\Billing\PlatformPromoCodeController;
use App\Http\Controllers\Billing\PlatformSubscriptionRadarController;
use App\Http\Controllers\Organization\ClientTierController;
use App\Http\Controllers\Organization\SubscriptionPlanController;
use App\Http\Controllers\Organization\TenantController;
use App\Http\Controllers\Security\IpRuleController;
use App\Http\Controllers\System\MaintenanceController;
use App\Http\Controllers\System\PlatformDeliveryController;
use App\Http\Controllers\System\PlatformModuleController;
use App\Http\Controllers\System\QueueMonitorController;
use App\Http\Controllers\System\SuperAdminPlatformController;
use App\Http\Controllers\System\SuperAdminSearchController;
use App\Http\Controllers\System\SuperAdminTenantOpsController;
use App\Http\Controllers\System\SupportController;
use App\Http\Controllers\System\TelemetryController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Super Admin Platform & Tenant Management
|--------------------------------------------------------------------------
*/
Route::middleware('role:super_admin')->prefix('super-admin')->group(function () {
    require __DIR__.'/smoke_tests.php';
    Route::get('/tenants', [TenantController::class, 'index']);
    Route::get('/subscription-plans', [SubscriptionPlanController::class, 'index']);
    Route::post('/subscription-plans', [SubscriptionPlanController::class, 'store']);
    Route::match(['put', 'patch'], '/subscription-plans/{id}', [SubscriptionPlanController::class, 'update']);
    Route::delete('/subscription-plans/{id}', [SubscriptionPlanController::class, 'destroy']);
    Route::get('/client-tiers', [ClientTierController::class, 'index']);
    Route::post('/client-tiers', [ClientTierController::class, 'store']);
    Route::match(['put', 'patch'], '/client-tiers/{id}', [ClientTierController::class, 'update']);
    Route::delete('/client-tiers/{id}', [ClientTierController::class, 'destroy']);
    Route::post('/tenants', [TenantController::class, 'register']);
    Route::get('/tenants/{id}', [TenantController::class, 'show']);
    Route::match(['put', 'patch'], '/tenants/{id}', [TenantController::class, 'update']);
    Route::put('/tenants/{id}/subscription', [TenantController::class, 'updateSubscription']);
    Route::post('/tenants/{id}/suspend', [TenantController::class, 'suspend']);
    Route::delete('/tenants/{id}', [TenantController::class, 'destroy']);

    // Infrastructure Telemetry & Object Storage Governance (BD-0136)
    Route::get('/infrastructure/telemetry', [TelemetryController::class, 'index']);
    Route::get('/infrastructure/storage', [TelemetryController::class, 'storageConfig']);
    Route::post('/infrastructure/storage/test', [TelemetryController::class, 'testStorageConnection']);
    Route::get('/infrastructure/queues', [QueueMonitorController::class, 'index']);
    Route::post('/infrastructure/queues/{service}/retry/{job_id}', [QueueMonitorController::class, 'retry']);

    // Platform Support Desk & Broadcast Announcements
    Route::get('/support/tickets', [SupportController::class, 'tickets']);
    Route::post('/support/tickets', [SupportController::class, 'storeTicket']);
    Route::put('/support/tickets/{id}', [SupportController::class, 'updateTicket']);
    Route::get('/support/announcements', [SupportController::class, 'announcements']);
    Route::post('/support/announcements', [SupportController::class, 'storeAnnouncement']);
    Route::patch('/support/announcements/{id}/toggle', [SupportController::class, 'toggleAnnouncement']);
    Route::delete('/support/announcements/{id}', [SupportController::class, 'destroyAnnouncement']);

    // Platform Modules Master CRUD Management
    Route::get('/platform-modules', [PlatformModuleController::class, 'index']);
    Route::post('/platform-modules', [PlatformModuleController::class, 'store']);
    Route::put('/platform-modules/{id}', [PlatformModuleController::class, 'update']);
    Route::delete('/platform-modules/{id}', [PlatformModuleController::class, 'destroy']);
    Route::get('/platform-modules/{slug}/diagnostics', [PlatformModuleController::class, 'diagnostics'])
        ->middleware('throttle:60,1');

    // Platform Maintenance Mode & Scheduled Downtime
    Route::get('/maintenance', [MaintenanceController::class, 'show']);
    Route::put('/maintenance', [MaintenanceController::class, 'update']);

    // System Command & Emergency Lockdown Controls
    Route::post('/lockdown/force-logout', [MaintenanceController::class, 'forceLogoutAll']);
    Route::post('/lockdown/freeze-checkouts', [MaintenanceController::class, 'toggleFreezeCheckouts']);
    Route::post('/lockdown/broadcast', [MaintenanceController::class, 'emergencyBroadcast']);

    // Platform IP Allowlist, Rate-Limit & WAF Rules
    Route::get('/security/ip-rules', [IpRuleController::class, 'index']);
    Route::post('/security/ip-rules', [IpRuleController::class, 'store']);
    Route::delete('/security/ip-rules/{id}', [IpRuleController::class, 'destroy']);

    // Global Super Admin Omni-Search
    Route::get('/search', [SuperAdminSearchController::class, 'index'])
        ->middleware('throttle:60,1');

    // Subscription Renewal Radar, Grace Period & SaaS Promo Codes
    Route::get('/subscriptions/expiring', [PlatformSubscriptionRadarController::class, 'expiring']);
    Route::post('/subscriptions/{id}/extend-grace-period', [PlatformSubscriptionRadarController::class, 'extendGracePeriod']);

    Route::get('/promo-codes', [PlatformPromoCodeController::class, 'index']);
    Route::post('/promo-codes', [PlatformPromoCodeController::class, 'store']);
    Route::get('/promo-codes/{id}', [PlatformPromoCodeController::class, 'show']);
    Route::patch('/promo-codes/{id}', [PlatformPromoCodeController::class, 'update']);
    Route::delete('/promo-codes/{id}', [PlatformPromoCodeController::class, 'destroy']);

    // Webhook & Notification Delivery Log & Replay
    Route::get('/deliveries', [PlatformDeliveryController::class, 'index']);
    Route::get('/deliveries/{id}', [PlatformDeliveryController::class, 'show']);
    Route::post('/deliveries/{id}/replay', [PlatformDeliveryController::class, 'replay']);

    // BE #7: Secure Short-Lived Tenant Impersonation
    Route::post('/impersonate/{tenant_id}', [SuperAdminTenantOpsController::class, 'impersonate']);

    // BE #8: Tenant Trial Override
    Route::put('/tenants/{id}/trial', [SuperAdminTenantOpsController::class, 'overrideTrial']);

    // BE #39: Tenant Encrypted Data Export
    Route::post('/tenants/{id}/export', [SuperAdminTenantOpsController::class, 'exportTenant']);

    // BE #41: Tenant Custom Domains & DNS TXT Verification
    Route::get('/tenants/{id}/domains', [SuperAdminTenantOpsController::class, 'listDomains']);
    Route::post('/tenants/{id}/domains', [SuperAdminTenantOpsController::class, 'storeDomain']);
    Route::post('/tenants/{id}/domains/{domainId}/verify-dns', [SuperAdminTenantOpsController::class, 'verifyDomain']);
    Route::delete('/tenants/{id}/domains/{domainId}', [SuperAdminTenantOpsController::class, 'destroyDomain']);

    // BE #14: Platform Payment Gateway Integration (masked metadata only)
    Route::get('/gateways', [SuperAdminPlatformController::class, 'listGateways']);
    Route::post('/gateways', [SuperAdminPlatformController::class, 'storeGateway']);
    Route::match(['put', 'patch'], '/gateways', [SuperAdminPlatformController::class, 'updateGateway']);
    Route::match(['put', 'patch'], '/gateways/{id}', [SuperAdminPlatformController::class, 'updateGateway']);

    // BE #15 & #26: Cross-Tenant SaaS Revenue & Tenant Health Analytics
    Route::get('/analytics/revenue', [SuperAdminPlatformController::class, 'revenueAnalytics']);
    Route::get('/analytics/tenant-health', [SuperAdminPlatformController::class, 'tenantHealth']);

    // BE #27: Platform Orders & Manual Payment Approval
    Route::get('/platform/orders', [SuperAdminPlatformController::class, 'listOrders']);
    Route::post('/platform/orders/{id}/approve', [SuperAdminPlatformController::class, 'approveOrder']);
    Route::post('/platform/orders/{id}/reject', [SuperAdminPlatformController::class, 'rejectOrder']);
    Route::get('/platform/orders/{id}/invoice', [SuperAdminPlatformController::class, 'orderInvoice']);

    // BE #28: Platform Feature Flags CRUD
    Route::get('/feature-flags', [SuperAdminPlatformController::class, 'listFeatureFlags']);
    Route::post('/feature-flags', [SuperAdminPlatformController::class, 'storeFeatureFlag']);
    Route::put('/feature-flags/{id}', [SuperAdminPlatformController::class, 'updateFeatureFlag']);
    Route::delete('/feature-flags/{id}', [SuperAdminPlatformController::class, 'destroyFeatureFlag']);

    // BE #20 & #40: Platform Backups, Slow Queries & Error Logs
    Route::get('/infrastructure/backups', [SuperAdminPlatformController::class, 'listBackups']);
    Route::post('/infrastructure/backups', [SuperAdminPlatformController::class, 'triggerBackup']);
    Route::get('/infrastructure/backups/{id}/download', [SuperAdminPlatformController::class, 'downloadBackup']);
    Route::get('/infrastructure/slow-queries', [SuperAdminPlatformController::class, 'slowQueries']);
    Route::get('/infrastructure/error-logs', [SuperAdminPlatformController::class, 'errorLogs']);
});
