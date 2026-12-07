<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Scheduler heartbeat for infrastructure queue/cron monitoring
Schedule::call(function () {
    try {
        Cache::put('monitoring:auth:scheduler:last_seen', now()->toIso8601String(), 86400);
    } catch (Throwable) {
        // Safe fall-through
    }
})->name('monitoring:auth:scheduler:heartbeat')->everyMinute();

// Scheduler heartbeat for infrastructure queue/cron monitoring
Schedule::call(function () {
    try {
        Cache::put('monitoring:auth:scheduler:last_seen', now()->toIso8601String(), 86400);
    } catch (Throwable) {
        // Safe fall-through
    }
})->name('monitoring:auth:scheduler:heartbeat')->everyMinute();

// CodeBridges Meeting Module Scheduled Background Turnovers & Reminders
Schedule::command('meetings:auto-release')->everyMinute()->withoutOverlapping();
Schedule::command('meetings:send-reminders')->everyMinute()->withoutOverlapping();

// Customer Store Credit & Digital Voucher Daily Expiration Sweep
Schedule::command('store-credit:expire')->dailyAt('00:05')->withoutOverlapping();

// Inactive & Expired Sessions Periodic Cleanup Sweep
Schedule::command('sessions:cleanup-inactive')->hourly()->withoutOverlapping();

// Automated Daily Encrypted Auth Database Backup
Schedule::command('backup:database-encrypted --destination=minio')->dailyAt('02:15')->withoutOverlapping();

// SaaS Subscription Renewal & Trial Expiration Alerts
Schedule::command('subscription:check-renewals')->dailyAt('08:00')->withoutOverlapping();
Schedule::command('subscription:trial-rollover')->dailyAt('00:15')->withoutOverlapping();
Schedule::command('billing:reconcile-subscriptions')->hourly()->withoutOverlapping();

// Horizon queue metrics snapshot for supervisor monitoring
Schedule::command('horizon:snapshot')->everyFiveMinutes()->withoutOverlapping();

// Retry pending transactional security state outbox events to shared Redis
Schedule::command('security:reconcile-outbox')->everyMinute()->withoutOverlapping();
