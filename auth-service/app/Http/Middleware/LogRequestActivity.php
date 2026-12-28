<?php

namespace App\Http\Middleware;

use App\Models\Auth\User;
use App\Models\Security\ApiRequestLog;
use App\Models\Security\AuditLog;
use App\Models\Security\SecurityEvent;
use App\Support\LogContext;
use App\Support\LogRedactor;
use App\Support\SchemaGuard;
use App\Support\TelemetryEmitter;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * [BD-0084] HTTP Request Activity & Forensic Audit Logger Middleware
 *
 * Process Capabilities:
 * 1. Measures full request lifecycle latency (duration_ms).
 * 2. Assigns/propagates X-Request-ID and X-Trace-ID correlation headers.
 * 3. Recursively sanitizes credentials, PINs, and token secrets.
 * 4. Logs all HTTP transactions into `api_request_logs` table.
 * 5. Automatically records business mutations (POST, PUT, PATCH, DELETE) into `audit_logs` table.
 * 6. Streamlines telemetry into standard Laravel log channels.
 */
class LogRequestActivity
{
    /**
     * Sensitive parameters to redact from logged payloads.
     */
    protected array $sensitiveKeys = [
        'code',
        'hash',
        'signature',
        'challenge_token',
        'bot_token',
        'recovery_code',
        'password',
        'password_confirmation',
        'current_password',
        'new_password',
        'pin_code',
        'pin',
        'secret',
        'token',
        'access_token',
        'refresh_token',
        'two_factor_secret',
        'credit_card',
        'card_number',
        'cvv',
        'authorization',
        'credentials',
        'credential',
        'api_key',
        'webhook_url',
        'private_key',
    ];

    /**
     * Handle an incoming request and record activity logs.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $startTime = microtime(true);

        // Assign correlation request ID and trace ID if absent
        $requestId = substr(trim((string) $request->header('X-Request-ID')), 0, 64) ?: (string) Str::uuid();
        $traceId = substr(trim((string) $request->header('X-Trace-ID')), 0, 32) ?: substr(md5($requestId), 0, 32);
        $request->headers->set('X-Request-ID', $requestId);
        $request->headers->set('X-Trace-ID', $traceId);

        TelemetryEmitter::beginRequest($requestId, $traceId);

        $response = $next($request);

        $response->headers->set('X-Request-ID', $requestId);
        $response->headers->set('X-Trace-ID', $traceId);

        $elapsedMs = round((microtime(true) - $startTime) * 1000, 2);
        $durationMs = (int) max(1, round($elapsedMs));

        // Sanitize input payload (redact search queries on omni-search to keep PII out of request logs)
        $sanitizedInput = $request->is('api/v1/super-admin/smoke-tests/*') ? [] : $this->sanitizeInput($request->all());
        if ($request->is('api/v1/super-admin/search') && array_key_exists('q', $sanitizedInput)) {
            $sanitizedInput['q'] = '[REDACTED_SEARCH_QUERY]';
        }

        // Extract user and tenant context
        $user = $request->user() ?? Auth::user();
        $context = LogContext::fromRequest($request);
        $userId = $context['user_id'];
        $tenantId = $context['tenant_id'];

        // Extract response status code, error code, error message, and dynamic user context
        $statusCode = $response->getStatusCode();
        $errorCode = null;
        $errorMessage = null;

        if (method_exists($response, 'getData')) {
            try {
                $data = $response->getData(true);
                if (is_array($data)) {
                    if ($statusCode >= 400) {
                        $errorCode = $data['code'] ?? null;
                        $errorMessage = $data['message'] ?? null;
                    } else {
                        // Extract user_id and tenant_id from successful auth response payloads (e.g., login, register, quickSwitch)
                        if (! $userId) {
                            $userPayload = $data['data']['user'] ?? $data['user'] ?? null;
                            if (is_array($userPayload) && isset($userPayload['id'])) {
                                $userId = (int) $userPayload['id'];
                                $tenantId = $tenantId ?? ($userPayload['tenant_id'] ?? null);
                            } elseif (isset($data['data']['id']) && is_numeric($data['data']['id'])) {
                                $userId = (int) $data['data']['id'];
                            }
                        }
                    }
                }
            } catch (\Throwable) {
                // Ignore non-json responses
            }
        }

        // Fallback: Check route parameters only for explicit user/email verification routes
        if (! $userId && str_contains($request->path(), 'email/verify') && $request->route('id') && is_numeric($request->route('id'))) {
            $candidateId = (int) $request->route('id');
            if (User::where('id', $candidateId)->exists()) {
                $userId = $candidateId;
            }
        }

        // Verify that userId exists in users table before logging to prevent foreign key violations
        if ($userId && ! $user) {
            $user = User::find($userId);
            if (! $user) {
                $userId = null;
            } elseif (! $tenantId) {
                $tenantId = $user->tenant_id;
            }
        }

        // 1. Write to api_request_logs table
        $this->logApiRequest(
            request: $request,
            statusCode: $statusCode,
            durationMs: $durationMs,
            userId: $userId,
            tenantId: $tenantId,
            requestId: $requestId,
            traceId: $traceId,
            requestData: $sanitizedInput,
            errorCode: $errorCode,
            errorMessage: $errorMessage
        );

        // 2. Automatically record audit log for successful mutations if not already explicitly logged
        $method = strtoupper($request->method());
        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) && $statusCode < 400) {
            if (! $request->attributes->get('_audit_logged', false)) {
                $this->logAuditMutation(
                    request: $request,
                    user: $user,
                    userId: $userId,
                    tenantId: $tenantId,
                    requestId: $requestId,
                    traceId: $traceId,
                    payload: $sanitizedInput
                );
            }
        }

        // 3. Central Security Event Enforcement: Ensure all 401, 403, and 429 access/security errors record a SecurityEvent
        if ($statusCode === 401 || $statusCode === 403 || $statusCode === 429) {
            $this->ensureSecurityEventRecorded(
                request: $request,
                statusCode: $statusCode,
                userId: $userId,
                tenantId: $tenantId,
                errorCode: $errorCode,
                errorMessage: $errorMessage
            );
        }

        // 4. Log activity stream (with redacted path/query & correlation IDs)
        $userInfo = $user ? "User #{$user->id} [{$user->role}]" : 'Guest';
        $redactedTarget = $request->is('api/v1/super-admin/smoke-tests/*') ? '/'.$request->path() : LogRedactor::sanitizePathAndQuery($request);
        Log::info("HTTP ACTIVITY | {$method} {$redactedTarget} | Status: {$statusCode} | {$durationMs}ms | {$userInfo} | IP: {$request->ip()}", [
            'request_id' => $requestId,
            'trace_id' => $traceId,
        ]);

        // 5. Emit structured telemetry to stderr for slow or failing requests (independent of LOG_LEVEL=error)
        TelemetryEmitter::recordHttpRequest(
            method: $method,
            path: $redactedTarget,
            statusCode: $statusCode,
            durationMs: $elapsedMs,
            tenantId: $tenantId,
            requestId: $requestId,
            traceId: $traceId
        );

        return $response;
    }

    /**
     * Recursively redact sensitive keys from payloads.
     */
    protected function sanitizeInput(array $data): array
    {
        return LogRedactor::sanitizeArray($data);
    }

    /**
     * Record detailed HTTP request metrics to api_request_logs table.
     */
    protected function logApiRequest(
        Request $request,
        int $statusCode,
        int $durationMs,
        ?int $userId,
        ?int $tenantId,
        string $requestId,
        string $traceId,
        array $requestData,
        ?string $errorCode,
        ?string $errorMessage
    ): void {
        try {
            if (! SchemaGuard::hasTable('api_request_logs')) {
                return;
            }

            $route = $request->route();
            $routeUri = $route?->uri();
            $sanitizedPath = (is_string($routeUri) && $routeUri !== '')
                ? ltrim($routeUri, '/')
                : ltrim((string) preg_replace('#(email/verify/[^/]+/)[^/]+#', '$1[redacted]', $request->path()), '/');
            $routeName = $route?->getName();

            ApiRequestLog::create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'request_id' => $requestId,
                'cf_ray' => $request->header('CF-Ray'),
                'trace_id' => $traceId,
                'span_id' => substr(md5(microtime()), 0, 16),
                'service_name' => config('app.name', 'auth-service'),
                'environment' => config('app.env', 'production'),
                'instance_name' => gethostname() ?: 'auth-node-1',
                'method' => strtoupper($request->method()),
                'path' => substr($sanitizedPath, 0, 500),
                'route_name' => (is_string($routeName) && ! str_starts_with($routeName, 'scramble.')) ? $routeName : null,
                'route_params' => $this->sanitizeInput($route?->parameters() ?? []),
                'query_params' => $request->is('api/v1/super-admin/smoke-tests/*') ? [] : $this->sanitizeInput($request->query()),
                'request_data' => count($requestData) > 0 ? $requestData : null,
                'status_code' => $statusCode,
                'error_code' => $errorCode,
                'error_message' => $errorMessage ? substr($errorMessage, 0, 500) : null,
                'duration_ms' => $durationMs,
                'ip_address' => $request->ip(),
                'user_agent' => substr($request->userAgent() ?? '', 0, 500),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to record api_request_log', ['exception_class' => get_class($e), 'request_id' => $requestId]);
        }
    }

    /**
     * Automatically record a business audit log for state-mutating HTTP requests.
     */
    protected function logAuditMutation(
        Request $request,
        $user,
        ?int $userId,
        ?int $tenantId,
        string $requestId,
        string $traceId,
        array $payload
    ): void {
        try {
            if (! SchemaGuard::hasTable('audit_logs')) {
                return;
            }

            $path = trim($request->path(), '/');
            $action = strtolower($request->method()).' '.$path;
            $module = 'system';

            $segments = explode('/', $path);
            if (isset($segments[2])) { // e.g. api/v1/users -> users
                $module = $segments[2];
            }

            $auditData = [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'action' => $action,
                'module' => $module,
                'request_id' => $requestId,
                'trace_id' => $traceId,
                'entity_type' => $module,
                'entity_id' => (string) ($request->route('id') ?? $request->route('user') ?? ''),
                'payload' => count($payload) > 0 ? $payload : null,
                'ip_address' => $request->ip(),
                'user_agent' => substr($request->userAgent() ?? '', 0, 500),
                'details' => "HTTP {$request->method()} mutation on /{$path}",
                'created_at' => now(),
                'updated_at' => now(),
            ];

            if (SchemaGuard::hasColumn('audit_logs', 'user_name')) {
                $auditData['user_name'] = $user?->name ?? 'System';
            }

            AuditLog::create($auditData);
        } catch (\Throwable $e) {
            Log::warning('Failed to record auto audit_log', ['exception_class' => get_class($e), 'request_id' => $requestId]);
        }
    }

    /**
     * Ensure a SecurityEvent is recorded for every 401, 403, and 429 access error or security failure.
     */
    protected function ensureSecurityEventRecorded(
        Request $request,
        int $statusCode,
        ?int $userId,
        ?int $tenantId,
        ?string $errorCode,
        ?string $errorMessage
    ): void {
        try {
            // If a specific security event was already recorded for this request, skip to avoid duplicates
            if ($request->attributes->get('_security_event_recorded', false)) {
                return;
            }

            if (! SchemaGuard::hasTable('security_events')) {
                return;
            }

            $eventType = match ($statusCode) {
                401 => 'access_unauthorized',
                403 => 'access_forbidden',
                429 => 'rate_limit_exceeded',
                default => 'security_violation',
            };

            $ruleCode = match ($statusCode) {
                401 => $errorCode ?: 'SEC_UNAUTHORIZED',
                403 => $errorCode ?: 'SEC_FORBIDDEN',
                429 => $errorCode ?: 'SEC_RATE_LIMITED',
                default => 'SEC_SECURITY_VIOLATION',
            };

            $summary = $errorMessage
                ?? match ($statusCode) {
                    401 => 'Unauthorized API access denied',
                    403 => 'Forbidden API access denied',
                    429 => 'Rate limit exceeded on API endpoint',
                    default => "Access error encountered (HTTP {$statusCode})",
                };

            SecurityEvent::record(
                eventType: $eventType,
                ruleCode: $ruleCode,
                summary: substr((string) $summary, 0, 255),
                severity: $statusCode === 429 ? 'high' : ($statusCode === 403 ? 'medium' : 'low'),
                outcome: 'blocked',
                confidence: 'observed',
                userId: $userId,
                tenantId: $tenantId,
                request: $request,
                metadata: array_filter([
                    'status_code' => $statusCode,
                    'error_code' => $errorCode,
                    'path' => $request->path(),
                ]),
                statusCode: $statusCode
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to record security_event in LogRequestActivity', ['exception_class' => get_class($e), 'request_id' => $request->header('X-Request-ID')]);
        }
    }
}
