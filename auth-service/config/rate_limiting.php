<?php

return [
    /*
    |--------------------------------------------------------------------------
    | API Rate Limiting Configuration
    |--------------------------------------------------------------------------
    |
    | Controls per-user, plan-based per-tenant, and expensive-endpoint limits.
    | Counters use the configured cache store (Redis in staging/production so
    | multiple application pods share counters) and fail open if Redis is down.
    |
    */

    'enabled' => (bool) env('API_RATE_LIMITING_ENABLED', true),

    // Null uses the application's default cache store (CACHE_STORE=redis in prod/staging).
    'cache_store' => env('RATE_LIMIT_CACHE_STORE'),

    // Fail open when Redis/cache is unavailable so normal POS traffic is not blocked by outages.
    'fail_open_on_cache_error' => (bool) env('RATE_LIMIT_FAIL_OPEN', true),

    'decay_seconds' => (int) env('RATE_LIMIT_DECAY_SECONDS', 60),

    'per_user_per_minute' => (int) env('RATE_LIMIT_USER_PER_MINUTE', 120),

    'per_guest_ip_per_minute' => (int) env('RATE_LIMIT_GUEST_IP_PER_MINUTE', 60),

    'expensive_per_minute' => (int) env('RATE_LIMIT_EXPENSIVE_PER_MINUTE', 15),

    'tenant_tiers' => [
        'free_personal' => (int) env('RATE_LIMIT_TENANT_FREE_PER_MINUTE', 120),
        'business_runner' => (int) env('RATE_LIMIT_TENANT_PRO_PER_MINUTE', 300),
        'enterprise_org' => (int) env('RATE_LIMIT_TENANT_ENTERPRISE_PER_MINUTE', 1000),
        'default' => (int) env('RATE_LIMIT_TENANT_DEFAULT_PER_MINUTE', 240),
    ],
];
