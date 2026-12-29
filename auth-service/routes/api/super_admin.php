<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-27
 * Task: Platform Operator Control Plane & Internal Staff RBAC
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
use App\Http\Controllers\System\SuperAdminPhase2Controller;
use App\Http\Controllers\System\SuperAdminPlatformController;
use App\Http\Controllers\System\SuperAdminSearchController;
use App\Http\Controllers\System\SuperAdminTenantOpsController;
use App\Http\Controllers\System\SupportController;
use App\Http\Controllers\System\TelemetryController;
use App\Http\Middleware\RequirePlatformAdmin;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Super Admin & Platform Operator Control Plane Routes
|--------------------------------------------------------------------------
*/
Route::prefix('super-admin')->group(function () {
    // Smoke Test Suites & Runs (DevOps + Super Admin)
    Route::middleware('platform_permission:platform.smoke_tests.manage')->group(function () {
        require __DIR__.'/smoke_tests.php';
    });

    // Global Platform Control Plane Omni-Search
    Route::middleware('platform_permission:platform.dashboard.view')->group(function () {
        Route::get('/search', [SuperAdminSearchController::class, 'index'])
            ->middleware('throttle:60,1');
    });

    // Tenant Read Access (Support, Ops, Super Admin)
    Route::middleware('platform_permission:platform.tenants.view|platform.tenants.manage')->group(function () {
        Route::get('/tenants', [TenantController::class, 'index']);
        Route::get('/tenants/{id}', [TenantController::class, 'show']);
        Route::get('/tenants/{id}/domains', [SuperAdminTenantOpsController::class, 'listDomains']);
    });

    // Tenant Lifecycle Management (Ops + Super Admin)
    Route::middleware('platform_permission:platform.tenants.manage')->group(function () {
        Route::post('/tenants', [TenantController::class, 'register']);
        Route::match(['put', 'patch'], '/tenants/{id}', [TenantController::class, 'update']);
        Route::put('/tenants/{id}/subscription', [TenantController::class, 'updateSubscription']);
        Route::post('/tenants/{id}/suspend', [TenantController::class, 'suspend']);
        Route::delete('/tenants/{id}', [TenantController::class, 'destroy']);
    });

    // Subscription Plans, Client Tiers & Payment Gateways Read (Billing + Super Admin)
    Route::middleware('platform_permission:platform.billing.manage')->group(function () {
        Route::get('/subscription-plans', [SubscriptionPlanController::class, 'index']);
        Route::post('/subscription-plans', [SubscriptionPlanController::class, 'store']);
        Route::match(['put', 'patch'], '/subscription-plans/{id}', [SubscriptionPlanController::class, 'update']);
        Route::delete('/subscription-plans/{id}', [SubscriptionPlanController::class, 'destroy']);

        Route::get('/client-tiers', [ClientTierController::class, 'index']);
        Route::post('/client-tiers', [ClientTierController::class, 'store']);
        Route::match(['put', 'patch'], '/client-tiers/{id}', [ClientTierController::class, 'update']);
        Route::delete('/client-tiers/{id}', [ClientTierController::class, 'destroy']);

        Route::get('/gateways', [SuperAdminPlatformController::class, 'listGateways']);
    });

    // Subscription Renewal Radar & Grace Period Management (Billing + Super Admin)
    Route::middleware('platform_permission:platform.radar.manage')->group(function () {
        Route::get('/subscriptions/expiring', [PlatformSubscriptionRadarController::class, 'expiring']);
        Route::post('/subscriptions/{id}/extend-grace-period', [PlatformSubscriptionRadarController::class, 'extendGracePeriod']);
    });

    // SaaS Promo Codes Management (Billing + Super Admin)
    Route::middleware('platform_permission:platform.promos.manage')->group(function () {
        Route::get('/promo-codes', [PlatformPromoCodeController::class, 'index']);
        Route::post('/promo-codes', [PlatformPromoCodeController::class, 'store']);
        Route::get('/promo-codes/{id}', [PlatformPromoCodeController::class, 'show']);
        Route::patch('/promo-codes/{id}', [PlatformPromoCodeController::class, 'update']);
        Route::delete('/promo-codes/{id}', [PlatformPromoCodeController::class, 'destroy']);
    });

    // Platform Orders & Invoices Read (Support, Billing, Super Admin)
    Route::middleware('platform_permission:platform.orders.view|platform.billing.manage')->group(function () {
        Route::get('/platform/orders', [SuperAdminPlatformController::class, 'listOrders']);
        Route::get('/platform/orders/{id}/invoice', [SuperAdminPlatformController::class, 'orderInvoice']);
    });

    // Cross-Tenant SaaS Revenue & Tenant Health Analytics (Auditor, Billing, Super Admin)
    Route::middleware('platform_permission:platform.analytics.view|platform.reports.view')->group(function () {
        Route::get('/analytics/revenue', [SuperAdminPlatformController::class, 'revenueAnalytics']);
        Route::get('/analytics/tenant-health', [SuperAdminPlatformController::class, 'tenantHealth']);
    });

    // Platform Support Desk (Support + Super Admin)
    Route::middleware('platform_permission:platform.support.manage')->group(function () {
        Route::get('/support/tickets', [SupportController::class, 'tickets']);
        Route::post('/support/tickets', [SupportController::class, 'storeTicket']);
        Route::put('/support/tickets/{id}', [SupportController::class, 'updateTicket']);
    });

    // Broadcast Announcements (Support, Communications, Super Admin)
    Route::middleware('platform_permission:platform.communications.manage|platform.support.manage')->group(function () {
        Route::get('/support/announcements', [SupportController::class, 'announcements']);
        Route::post('/support/announcements', [SupportController::class, 'storeAnnouncement']);
        Route::patch('/support/announcements/{id}/toggle', [SupportController::class, 'toggleAnnouncement']);
        Route::delete('/support/announcements/{id}', [SupportController::class, 'destroyAnnouncement']);
    });

    // Platform Modules Master CRUD Management (Ops + Super Admin)
    Route::middleware('platform_permission:platform.modules.manage')->group(function () {
        Route::get('/platform-modules', [PlatformModuleController::class, 'index']);
        Route::post('/platform-modules', [PlatformModuleController::class, 'store']);
        Route::put('/platform-modules/{id}', [PlatformModuleController::class, 'update']);
        Route::delete('/platform-modules/{id}', [PlatformModuleController::class, 'destroy']);
        Route::get('/platform-modules/{slug}/diagnostics', [PlatformModuleController::class, 'diagnostics'])
            ->middleware('throttle:60,1');
    });

    // Quota Overage Checks (Ops + Super Admin)
    Route::middleware('platform_permission:platform.quotas.manage')->group(function () {
        Route::post('/quotas/check-overages', [SuperAdminPhase2Controller::class, 'checkQuotaOverages']);
    });

    // Infrastructure Telemetry & Diagnostics Read (DevOps + Super Admin)
    Route::middleware('platform_permission:platform.telemetry.view|platform.infra.manage')->group(function () {
        Route::get('/infrastructure/telemetry', [TelemetryController::class, 'index']);
        Route::get('/infrastructure/server', \App\Http\Controllers\System\VpsController::class);
        Route::get('/infrastructure/storage', [TelemetryController::class, 'storageConfig']);
        Route::get('/infrastructure/queues', [QueueMonitorController::class, 'index']);
        Route::get('/infrastructure/backups', [SuperAdminPlatformController::class, 'listBackups']);
        Route::get('/infrastructure/slow-queries', [SuperAdminPlatformController::class, 'slowQueries']);
        Route::get('/infrastructure/error-logs', [SuperAdminPlatformController::class, 'errorLogs']);
        Route::get('/infrastructure/redis-health', [SuperAdminPhase2Controller::class, 'redisHealth']);
    });

    // Infrastructure Operations (DevOps + Super Admin)
    Route::middleware('platform_permission:platform.infra.manage')->group(function () {
        Route::post('/infrastructure/storage/test', [TelemetryController::class, 'testStorageConnection']);
        Route::post('/infrastructure/queues/{service}/retry/{job_id}', [QueueMonitorController::class, 'retry']);
        Route::get('/feature-flags', [SuperAdminPlatformController::class, 'listFeatureFlags']);
        Route::get('/maintenance', [MaintenanceController::class, 'show']);
    });

    // Webhook & Notification Delivery Log & Replay (DevOps + Super Admin)
    Route::middleware('platform_permission:platform.telemetry.view|platform.deliveries.replay')->group(function () {
        Route::get('/deliveries', [PlatformDeliveryController::class, 'index']);
        Route::get('/deliveries/{id}', [PlatformDeliveryController::class, 'show']);
    });
    Route::middleware('platform_permission:platform.deliveries.replay')->group(function () {
        Route::post('/deliveries/{id}/replay', [PlatformDeliveryController::class, 'replay']);
    });

    // Security IP Rules Read (Auditor + Super Admin)
    Route::middleware('platform_permission:platform.security.view')->group(function () {
        Route::get('/security/ip-rules', [IpRuleController::class, 'index']);
    });

    // Retention Policies Read (Settings + Super Admin)
    Route::middleware('platform_permission:platform.settings.manage')->group(function () {
        Route::get('/retention-policies', [SuperAdminPhase2Controller::class, 'getRetentionPolicies']);
    });

    // Strictly Super-Admin-Only High-Privilege & Step-Up Reauth Controls
    Route::middleware(RequirePlatformAdmin::class)->group(function () {
        // Platform Maintenance Mode Update & Emergency Lockdown Controls
        Route::put('/maintenance', [MaintenanceController::class, 'update']);
        Route::post('/lockdown/force-logout', [MaintenanceController::class, 'forceLogoutAll']);
        Route::post('/lockdown/freeze-checkouts', [MaintenanceController::class, 'toggleFreezeCheckouts']);
        Route::post('/lockdown/broadcast', [MaintenanceController::class, 'emergencyBroadcast']);

        // Platform IP Allowlist, Rate-Limit & WAF Rule Mutations
        Route::post('/security/ip-rules', [IpRuleController::class, 'store']);
        Route::delete('/security/ip-rules/{id}', [IpRuleController::class, 'destroy']);

        // BE #7: Secure Short-Lived Tenant Impersonation
        Route::post('/impersonate/{tenant_id}', [SuperAdminTenantOpsController::class, 'impersonate'])
            ->middleware('throttle:5,1,impersonate:')
            ->middleware(RequirePlatformAdmin::class.':reauth');

        // BE #8: Tenant Trial Override
        Route::put('/tenants/{id}/trial', [SuperAdminTenantOpsController::class, 'overrideTrial'])
            ->middleware(RequirePlatformAdmin::class.':reauth');

        // BE #39: Tenant Encrypted Data Export
        Route::post('/tenants/{id}/export', [SuperAdminTenantOpsController::class, 'exportTenant'])
            ->middleware('throttle:3,1,exportTenant:')
            ->middleware(RequirePlatformAdmin::class.':reauth');

        // BE #41: Tenant Custom Domains Mutations & DNS TXT Verification
        Route::post('/tenants/{id}/domains', [SuperAdminTenantOpsController::class, 'storeDomain'])
            ->middleware(RequirePlatformAdmin::class.':reauth');
        Route::post('/tenants/{id}/domains/{domainId}/verify-dns', [SuperAdminTenantOpsController::class, 'verifyDomain'])
            ->middleware('throttle:6,1,verifyDomain:')
            ->middleware(RequirePlatformAdmin::class.':reauth');
        Route::delete('/tenants/{id}/domains/{domainId}', [SuperAdminTenantOpsController::class, 'destroyDomain'])
            ->middleware(RequirePlatformAdmin::class.':reauth');

        // BE #14: Platform Payment Gateway Credential Mutations
        Route::post('/gateways', [SuperAdminPlatformController::class, 'storeGateway'])
            ->middleware(RequirePlatformAdmin::class.':reauth');
        Route::match(['put', 'patch'], '/gateways/{id}', [SuperAdminPlatformController::class, 'updateGateway'])
            ->middleware(RequirePlatformAdmin::class.':reauth');

        // BE #27: Platform Orders Manual Payment Approval / Rejection
        Route::post('/platform/orders/{id}/approve', [SuperAdminPlatformController::class, 'approveOrder'])
            ->middleware(RequirePlatformAdmin::class.':reauth');
        Route::post('/platform/orders/{id}/reject', [SuperAdminPlatformController::class, 'rejectOrder'])
            ->middleware(RequirePlatformAdmin::class.':reauth');

        // BE #28: Platform Feature Flags Mutations
        Route::post('/feature-flags', [SuperAdminPlatformController::class, 'storeFeatureFlag'])
            ->middleware(RequirePlatformAdmin::class.':reauth');
        Route::put('/feature-flags/{id}', [SuperAdminPlatformController::class, 'updateFeatureFlag'])
            ->middleware(RequirePlatformAdmin::class.':reauth');
        Route::delete('/feature-flags/{id}', [SuperAdminPlatformController::class, 'destroyFeatureFlag'])
            ->middleware(RequirePlatformAdmin::class.':reauth');

        // BE #20: Platform Backups Trigger & Download
        Route::post('/infrastructure/backups', [SuperAdminPlatformController::class, 'triggerBackup'])
            ->middleware('throttle:3,1,triggerBackup:')
            ->middleware(RequirePlatformAdmin::class.':reauth');
        Route::get('/infrastructure/backups/{id}/download', [SuperAdminPlatformController::class, 'downloadBackup'])
            ->middleware('throttle:5,1,downloadBackup:')
            ->middleware(RequirePlatformAdmin::class.':reauth');

        // BE #47 & #48: Provision Wizard & Retention Policies Update
        Route::post('/tenants/provision-wizard', [SuperAdminPhase2Controller::class, 'provisionWizard'])
            ->middleware(RequirePlatformAdmin::class.':reauth');
        Route::put('/retention-policies', [SuperAdminPhase2Controller::class, 'updateRetentionPolicies'])
            ->middleware(RequirePlatformAdmin::class.':reauth');
    });
});
