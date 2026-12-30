<?php

/**
 * Author: Antigravity Team
 * Date: 2026-11-21
 * Task: BD-0173 - Allow multi-level workers.dev and pages.dev origins in CORS
 */

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Configures settings for cross-origin resource sharing (CORS).
    | Supports environment-driven allowed origins for security (preventing
    | wildcard origin vulnerabilities when credentials/cookies are transmitted).
    |
    */

    'paths' => ['api/*', 'docs/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'CORS_ALLOWED_ORIGINS',
        'https://codebridge-service.vercel.app,https://codebridgesfront.codebridge2026.workers.dev,https://codebridge.servicefixit.me,https://staging-codebridge.servicefixit.me,https://staging.codebridge.servicefixit.me,https://staging-codebridge-docs.servicefixit.me,https://codebridge-docs.servicefixit.me,http://localhost:3000,http://localhost:3001,http://localhost:5173,http://localhost:8080,http://127.0.0.1:3000,http://127.0.0.1:3001,http://127.0.0.1:5173'
    ))))),

    'allowed_origins_patterns' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'CORS_ALLOWED_ORIGIN_PATTERNS',
        '#^https://([a-z0-9-]+\.)?servicefixit\.me$#,#^https://([a-z0-9-]+\.)?codebridgesfront\.codebridge2026\.workers\.dev$#,#^https://([a-z0-9-]+\.)?codebridge(-[a-z0-9-]+)?\.pages\.dev$#'
    ))))),

    'allowed_headers' => [
        'Accept',
        'Accept-Language',
        'Authorization',
        'Cache-Control',
        'Content-Type',
        'Origin',
        'Pragma',
        'X-2FA-Code',
        'X-App-Key',
        'X-Bakong-Token',
        'X-Client-Key',
        'X-CSRF-TOKEN',
        'X-Device-Id',
        'X-Grant-Token',
        'X-Idempotency-Key',
        'X-Reauth-Password',
        'X-Request-ID',
        'X-Requested-With',
        'X-Step-Up-Token',
        'X-Target-Tenant-ID',
        'X-Tenant-ID',
        'X-Tenant-Workspace',
        'X-XSRF-TOKEN',
    ],

    'exposed_headers' => [
        'Authorization',
        'X-Request-ID',
        'X-Trace-ID',
        'X-Total-Count',
        'X-RateLimit-Limit',
        'X-RateLimit-Remaining',
        'Retry-After',
        'X-App-Key',
        'X-Client-Key',
        'Deprecation',
        'Sunset',
        'Link',
        'X-Deprecated-Replacement',
    ],

    'max_age' => 86400,

    'supports_credentials' => true,

];
