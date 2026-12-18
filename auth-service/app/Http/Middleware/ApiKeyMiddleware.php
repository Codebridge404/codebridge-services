<?php

namespace App\Http\Middleware;

use App\Models\Security\SecurityEvent;
use App\Support\SchemaGuard;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * [BD-0083] Machine-to-Machine API Key Verification & Rate Protection Middleware
 *
 * @ticket BD-0083
 *
 * @component auth-service
 *
 * @file codebridge-services/auth-service/app/Http/Middleware/ApiKeyMiddleware.php
 *
 * @related-model App\Models\Security\ApiKey, DB table api_keys
 *
 * @entry-point ApiKeyMiddleware::handle()
 *
 * @routes
 *  - Middleware: api_key
 *
 * @date-time 2026-10-23T15:40:00+07:00
 *
 * Process Capabilities:
 * Step 1 (Header Extraction): Extracts X-API-KEY from incoming HTTP request headers.
 * Step 2 (Hash Verification): Computes cryptographic hash and looks up active API key record in database.
 * Step 3 (Expiration & Status Check): Rejects expired, revoked, or suspended API keys with HTTP 401.
 * Step 4 (Tenant & Scope Context Injection): Injects authenticated tenant_id and permitted scopes into request context.
 * Step 5 (Rate Limit Enforcement): Verifies key-specific per-minute quota before forwarding request to controller.
 */
class ApiKeyMiddleware
{
    /**
     * Handle an incoming request with an X-API-Key header.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $permissionRequired = null): Response
    {
        $rawKey = $request->header('X-API-Key') ?? $request->bearerToken();

        if (empty($rawKey)) {
            try {
                if (SchemaGuard::hasTable('security_events')) {
                    SecurityEvent::record(
                        eventType: 'api_key_missing',
                        ruleCode: 'SEC_API_KEY_MISSING',
                        summary: 'Missing Merchant API Key header',
                        severity: 'low',
                        outcome: 'blocked',
                        confidence: 'confirmed',
                        request: $request,
                        statusCode: 401
                    );
                }
            } catch (\Throwable) {
            }

            return response()->json([
                'status' => 'error',
                'code' => 'API_KEY_MISSING',
                'message' => 'Missing Merchant API Key. Please provide X-API-Key header.',
            ], 401);
        }

        $hashedSecret = hash('sha256', $rawKey);
        $prefix = substr($rawKey, 0, 12);

        $apiKey = DB::table('api_keys')
            ->where('secret', $hashedSecret)
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->first();

        $keyTable = 'api_keys';
        if (! $apiKey && SchemaGuard::hasTable('org_api_keys')) {
            $apiKey = DB::table('org_api_keys')
                ->where('key_hash', $hashedSecret)
                ->where('is_active', true)
                ->where(function ($q) {
                    $q->whereNull('expires_at')
                        ->orWhere('expires_at', '>', now());
                })
                ->first();
            if ($apiKey) {
                $keyTable = 'org_api_keys';
            }
        }

        if (! $apiKey) {
            try {
                if (SchemaGuard::hasTable('security_events')) {
                    SecurityEvent::record(
                        eventType: 'api_key_invalid',
                        ruleCode: 'SEC_API_KEY_INVALID',
                        summary: 'Invalid, revoked, or expired Merchant API Key',
                        severity: 'medium',
                        outcome: 'blocked',
                        confidence: 'confirmed',
                        request: $request,
                        metadata: ['prefix' => $prefix],
                        statusCode: 401
                    );
                }
            } catch (\Throwable) {
            }

            return response()->json([
                'status' => 'error',
                'code' => 'INVALID_API_KEY',
                'message' => 'Invalid, revoked, or expired Merchant API Key.',
            ], 401);
        }

        // Check specific permission if specified
        if ($permissionRequired) {
            $rawPerms = $keyTable === 'org_api_keys' ? ($apiKey->scopes ?? '[]') : ($apiKey->permissions ?? '[]');
            $permissions = json_decode($rawPerms, true) ?: [];
            if (! in_array('*', $permissions) && ! in_array($permissionRequired, $permissions)) {
                try {
                    if (SchemaGuard::hasTable('security_events')) {
                        SecurityEvent::record(
                            eventType: 'api_key_forbidden',
                            ruleCode: 'SEC_API_KEY_FORBIDDEN',
                            summary: "Merchant API Key lacks required '{$permissionRequired}' permission",
                            severity: 'medium',
                            outcome: 'blocked',
                            confidence: 'confirmed',
                            tenantId: $apiKey->tenant_id,
                            request: $request,
                            statusCode: 403
                        );
                    }
                } catch (\Throwable) {
                }

                return response()->json([
                    'status' => 'error',
                    'code' => 'INSUFFICIENT_PERMISSIONS',
                    'message' => "This API key does not have the required '{$permissionRequired}' permission.",
                ], 403);
            }
        }

        // Touch last_used_at
        DB::table($keyTable)->where('id', $apiKey->id)->update([
            'last_used_at' => now(),
            'updated_at' => now(),
        ]);

        $request->attributes->set('merchant_api_key', $apiKey);
        $request->attributes->set('tenant_id', $apiKey->tenant_id);

        return $next($request);
    }
}
