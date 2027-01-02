<?php

namespace App\Http\Middleware;

use App\Services\OperationsAuditService;
use App\Support\LogRedactor;
use App\Support\TelemetryEmitter;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * [BD-0112] Operations HTTP Audit & Request Activity Logging Middleware
 *
 * Process Capabilities:
 * 1. Assigns and propagates X-Request-ID and X-Trace-ID correlation headers across request & response.
 * 2. Recursively redacts passwords, PINs, tokens, CVVs, cards, and secrets in body, nested payloads, and URL queries.
 * 3. Measures execution duration and records structured telemetry independently of LOG_LEVEL=error.
 */
class LogRequestActivity
{
    /**
     * Handle an incoming request and log activity in real-time.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $startTime = microtime(true);

        if (! $request->headers->has('X-Request-ID')) {
            $request->headers->set('X-Request-ID', (string) Str::uuid());
        }
        $requestId = (string) $request->header('X-Request-ID');

        if (! $request->headers->has('X-Trace-ID')) {
            $request->headers->set('X-Trace-ID', substr(md5($requestId), 0, 32));
        }
        $traceId = (string) $request->header('X-Trace-ID');

        TelemetryEmitter::beginRequest($requestId, $traceId);

        $response = $next($request);

        $response->headers->set('X-Request-ID', $requestId);
        $response->headers->set('X-Trace-ID', $traceId);

        $duration = round((microtime(true) - $startTime) * 1000, 2);
        $statusCode = $response->getStatusCode();

        $sanitizedInput = LogRedactor::sanitizeArray($request->all());
        $redactedTarget = LogRedactor::sanitizePathAndQuery($request);

        $user = $request->user();
        $userInfo = $user ? "User #{$user->id} [{$user->role}]" : 'Guest';
        $tenantId = $request->attributes->get('auth_tenant_id')
            ?? $user?->tenant_id
            ?? ($request->header('X-Tenant-ID') ?: null);

        Log::info("HTTP ACTIVITY | {$request->method()} {$redactedTarget} | Status: {$statusCode} | {$duration}ms | {$userInfo} | IP: {$request->ip()}", [
            'request_id' => $requestId,
            'trace_id' => $traceId,
            'input' => count($sanitizedInput) > 0 ? $sanitizedInput : null,
        ]);

        TelemetryEmitter::recordHttpRequest(
            method: $request->method(),
            path: $redactedTarget,
            statusCode: $statusCode,
            durationMs: $duration,
            tenantId: $tenantId,
            requestId: $requestId,
            traceId: $traceId
        );

        if (
            in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            && $statusCode >= 200
            && $statusCode < 400
            && ! $request->is('api/v1/internal/*')
            && ! $request->attributes->get('_ops_audit_recorded')
        ) {
            $path = ltrim($request->path(), '/');
            $module = self::resolveModule($path);
            OperationsAuditService::record(
                request: $request,
                action: strtolower($request->method()).' '.$path,
                module: $module,
                auditableType: $module,
                auditableId: null,
                oldValues: null,
                newValues: [
                    'status_code' => $statusCode,
                    'input' => count($sanitizedInput) > 0 ? $sanitizedInput : null,
                ],
                tenantId: is_numeric($tenantId) ? (int) $tenantId : null
            );
        }

        return $response;
    }

    private static function resolveModule(string $path): string
    {
        $normalized = strtolower($path);

        if (str_contains($normalized, '/catalog')
            || str_contains($normalized, '/products')
            || str_contains($normalized, '/categories')
            || str_contains($normalized, '/brands')
            || str_contains($normalized, '/barcodes')
            || str_contains($normalized, '/coupons')
            || str_contains($normalized, '/discounts')) {
            return 'catalog';
        }

        if (str_contains($normalized, '/inventory')
            || str_contains($normalized, '/purchases')
            || str_contains($normalized, '/purchase-orders')
            || str_contains($normalized, '/suppliers')
            || str_contains($normalized, '/warehouses')
            || str_contains($normalized, '/stock')) {
            return 'inventory';
        }

        if (str_contains($normalized, '/shifts')
            || str_contains($normalized, '/registers')
            || str_contains($normalized, '/cash-drawer')) {
            return 'shifts';
        }

        if (str_contains($normalized, '/sales')
            || str_contains($normalized, '/orders')
            || str_contains($normalized, '/pos')
            || str_contains($normalized, '/payments')
            || str_contains($normalized, '/refunds')
            || str_contains($normalized, '/cart')) {
            return 'sales';
        }

        if (str_contains($normalized, '/finance')
            || str_contains($normalized, '/accounting')
            || str_contains($normalized, '/expenses')
            || str_contains($normalized, '/reconciliation')) {
            return 'finance';
        }

        return 'operations';
    }
}
