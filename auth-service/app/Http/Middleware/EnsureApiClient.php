<?php

namespace App\Http\Middleware;

use App\Models\Security\SecurityEvent;
use App\Support\SchemaGuard;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsureApiClient
{
    /**
     * Handle an incoming request.
     * Enforces registered and active api_clients for every API request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        // 1. Allow CORS preflight OPTIONS requests without header check
        if ($request->isMethod('OPTIONS')) {
            return $next($request);
        }

        // 2. Explicit compatible policy for browser-opened links, payment callbacks & health checks
        if ($this->shouldSkip($request)) {
            return $next($request);
        }

        // Support both X-App-Key and legacy/alias X-Client-Key
        $appKey = $request->header('X-App-Key');
        $clientKey = $request->header('X-Client-Key');
        $key = (app()->environment('testing') && $clientKey && $appKey === 'client_test_suite_key')
            ? $clientKey
            : ($appKey ?? $clientKey);

        if (! is_string($key) || $key === '' || strlen($key) > 100) {
            try {
                if (SchemaGuard::hasTable('security_events')) {
                    SecurityEvent::record(
                        eventType: 'app_key_missing',
                        ruleCode: 'SEC_APP_KEY_REQUIRED',
                        summary: 'API request rejected: missing or invalid X-App-Key header format',
                        severity: 'low',
                        outcome: 'blocked',
                        confidence: 'confirmed',
                        request: $request,
                        statusCode: 401
                    );
                }
            } catch (\Throwable) {
                // Safeguard
            }

            return response()->json([
                'code' => 'APP_KEY_REQUIRED',
                'message' => 'A valid X-App-Key header is required.',
            ], 401);
        }

        $hashedKey = hash('sha256', $key);

        $client = DB::table('api_clients')
            ->where(function ($query) use ($hashedKey, $key) {
                $query->where('client_key', $hashedKey)
                    ->orWhere('client_key', $key);
            })
            ->where('is_active', true)
            ->first();

        $matched = false;
        if ($client) {
            $dbKey = (string) $client->client_key;
            $isDbKeyHashed = strlen($dbKey) === 64 && ctype_xdigit($dbKey);

            if ($isDbKeyHashed) {
                $matched = hash_equals($dbKey, $hashedKey);
            } else {
                $matched = hash_equals($dbKey, $key);
            }
        }

        if (! $client || ! $matched) {
            try {
                if (SchemaGuard::hasTable('security_events')) {
                    SecurityEvent::record(
                        eventType: 'app_key_invalid',
                        ruleCode: 'SEC_APP_KEY_INVALID',
                        summary: 'API request rejected: invalid or disabled application client key',
                        severity: 'medium',
                        outcome: 'blocked',
                        confidence: 'confirmed',
                        request: $request,
                        metadata: ['key_prefix' => substr($key, 0, 8)],
                        statusCode: 401
                    );
                }
            } catch (\Throwable) {
                // Safeguard to prevent logging issues from blocking response
            }

            return response()->json([
                'code' => 'INVALID_APP_KEY',
                'message' => 'Application key is invalid or disabled.',
            ], 401);
        }

        $request->attributes->set('api_client_id', (int) $client->id);
        $request->attributes->set('api_client_uuid', $client->uuid);
        $request->attributes->set('api_client', $client);

        return $next($request);
    }

    /**
     * Determine if the request should skip X-App-Key enforcement.
     * Compatible policy for browser verification links, payment webhooks, and public probes.
     */
    protected function shouldSkip(Request $request): bool
    {
        // Browser-opened email verification links
        if ($request->is('api/v1/auth/email/verify/*') || $request->routeIs('verification.verify')) {
            return true;
        }

        // Payment webhooks and callbacks
        if ($request->is('api/v1/payment-callbacks*') ||
            $request->is('api/v1/payments/webhook*') ||
            $request->is('api/v1/payments/callback*') ||
            $request->is('api/v1/reconciliation*')) {
            return true;
        }

        // System health probes, public status & internal service-to-service endpoints (protected by InternalServiceAuthMiddleware)
        if ($request->is('health') || $request->is('api/v1/health') || $request->is('api/v1/public/status') || $request->is('api/v1/maintenance/status') || $request->is('api/v1/internal/*') || $request->is('up')) {
            return true;
        }

        // OpenAPI documentation & CSRF cookie
        if ($request->is('docs*') || $request->is('sanctum/csrf-cookie')) {
            return true;
        }

        return false;
    }
}
