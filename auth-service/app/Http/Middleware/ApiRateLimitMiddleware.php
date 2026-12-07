<?php

namespace App\Http\Middleware;

use App\Services\UserAuthorizationService;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Configurable Per-User, Plan-Based Per-Tenant, and Expensive-Endpoint Rate Limiter.
 *
 * Uses the shared cache/Redis store across application instances and fails open
 * (logging a warning) if the cache backend is temporarily unavailable.
 */
class ApiRateLimitMiddleware
{
    public function handle(Request $request, Closure $next, string $tier = 'standard'): Response
    {
        if (! config('rate_limiting.enabled', true)) {
            return $next($request);
        }

        $decaySeconds = max(1, (int) config('rate_limiting.decay_seconds', 60));
        $limiter = $this->resolveLimiter();
        if (! $limiter) {
            return $next($request);
        }
        $user = $request->user();

        if (! $user) {
            $ipLimit = max(1, (int) config('rate_limiting.per_guest_ip_per_minute', 60));
            $ipKey = 'api_rl:ip:'.sha1((string) $request->ip());

            if ($blocked = $this->attemptLimit($limiter, $ipKey, $ipLimit, $decaySeconds, 'ip', $request)) {
                return $blocked;
            }

            return $next($request);
        }

        // 1. Expensive / Export / Heavy Endpoints (per-user tighter limit)
        if ($tier === 'expensive') {
            $expLimit = max(1, (int) config('rate_limiting.expensive_per_minute', 15));
            $expKey = 'api_rl:expensive:user:'.$user->getAuthIdentifier();

            if ($blocked = $this->attemptLimit($limiter, $expKey, $expLimit, $decaySeconds, 'expensive', $request)) {
                return $blocked;
            }

            return $next($request);
        }

        // 2. Per-User Limit
        $userLimit = max(1, (int) config('rate_limiting.per_user_per_minute', 120));
        $userKey = 'api_rl:user:'.$user->getAuthIdentifier();
        if ($blocked = $this->attemptLimit($limiter, $userKey, $userLimit, $decaySeconds, 'user', $request)) {
            return $blocked;
        }

        // 3. Validated Per-Tenant Plan-Based Limit (never trust X-Tenant-Id for non-super-admins)
        $tenantId = $this->resolveValidatedTenantId($request, $user);
        if ($tenantId !== null) {
            $tenantLimit = $this->resolveTenantLimit($tenantId);
            $tenantKey = 'api_rl:tenant:'.$tenantId;
            if ($blocked = $this->attemptLimit($limiter, $tenantKey, $tenantLimit, $decaySeconds, 'tenant', $request)) {
                return $blocked;
            }
        }

        return $next($request);
    }

    private function resolveLimiter(): ?RateLimiter
    {
        try {
            $storeName = config('rate_limiting.cache_store');
            $cacheRepo = $storeName ? Cache::store((string) $storeName) : Cache::store();

            return new RateLimiter($cacheRepo);
        } catch (\Throwable $e) {
            if (config('rate_limiting.fail_open_on_cache_error', true)) {
                Log::warning('API rate limiter store initialization failed; failing open.', [
                    'error' => $e->getMessage(),
                ]);

                return null;
            }

            throw $e;
        }
    }

    private function attemptLimit(
        RateLimiter $limiter,
        string $key,
        int $maxAttempts,
        int $decaySeconds,
        string $scope,
        Request $request
    ): ?JsonResponse {
        try {
            if ($limiter->tooManyAttempts($key, $maxAttempts)) {
                $retryAfter = max(1, $limiter->availableIn($key));

                return $this->tooManyRequestsResponse($request, $scope, $maxAttempts, $retryAfter);
            }

            $limiter->hit($key, $decaySeconds);

            return null;
        } catch (\Throwable $e) {
            if (config('rate_limiting.fail_open_on_cache_error', true)) {
                Log::warning('API rate limiter cache unavailable; failing open.', [
                    'scope' => $scope,
                    'error' => $e->getMessage(),
                ]);

                return null;
            }

            throw $e;
        }
    }

    private function resolveValidatedTenantId(Request $request, object $user): ?int
    {
        if (UserAuthorizationService::hasPlatformSuperAdminRole($user)) {
            $headerTenant = $request->header('X-Tenant-Id');
            if (is_numeric($headerTenant) && (int) $headerTenant > 0) {
                return (int) $headerTenant;
            }
        }

        return ! empty($user->tenant_id) ? (int) $user->tenant_id : null;
    }

    private function resolveTenantLimit(int $tenantId): int
    {
        $tiers = config('rate_limiting.tenant_tiers', []);
        $defaultLimit = max(1, (int) ($tiers['default'] ?? 240));

        try {
            $clientTier = DB::table('tenants')->where('id', $tenantId)->value('client_tier');
            if (is_string($clientTier) && isset($tiers[$clientTier])) {
                return max(1, (int) $tiers[$clientTier]);
            }
        } catch (\Throwable) {
            // Fall back to default tenant limit if DB lookup fails
        }

        return $defaultLimit;
    }

    private function tooManyRequestsResponse(Request $request, string $scope, int $limit, int $retryAfter): JsonResponse
    {
        $requestId = $request->header('X-Request-ID')
            ?: $request->attributes->get('request_id')
            ?: (string) Str::uuid();

        return response()->json([
            'status' => 'error',
            'code' => 'RATE_LIMIT_EXCEEDED',
            'message' => 'Too many requests. Please slow down and try again.',
            'scope' => $scope,
            'retry_after_seconds' => $retryAfter,
            'request_id' => $requestId,
        ], 429, [
            'Retry-After' => (string) $retryAfter,
            'X-RateLimit-Limit' => (string) $limit,
            'X-RateLimit-Remaining' => '0',
            'Cache-Control' => 'no-store',
        ]);
    }
}
