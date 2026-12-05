<?php

namespace App\Services;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Reads environment-namespaced shared Redis security state in Operations Service,
 * with authenticated HTTP authority fallback to auth-service and fail-closed outage handling.
 */
class SharedSecurityStateReader
{
    public const TTL_SECONDS = 86400;

    public static function envPrefix(): string
    {
        $env = strtolower((string) config('app.env', 'local'));
        $clean = preg_replace('/[^a-z0-9_-]/', '', $env);

        return $clean !== '' ? $clean : 'local';
    }

    public static function tenantKey(int|string $tenantId): string
    {
        return 'security:'.self::envPrefix().':tenant:'.$tenantId;
    }

    public static function userKey(int|string $userId): string
    {
        return 'security:'.self::envPrefix().':user:'.$userId;
    }

    public static function sessionKey(string $sid): string
    {
        return 'security:'.self::envPrefix().':session:'.$sid;
    }

    public static function maintenanceKey(): string
    {
        return 'security:'.self::envPrefix().':maintenance';
    }

    public static function sharedStore(): ?Repository
    {
        if (! config('cache.stores.revocation.enabled', false) && config('cache.default') !== 'redis') {
            return null;
        }

        try {
            return Cache::store('revocation');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Read security state from shared/local cache, or recover from auth-service internal API.
     *
     * @return array{found: bool, unavailable: bool, data: array<string, mixed>|null}
     */
    public static function readState(string $entityType, string $entityId, ?string $legacyKey = null): array
    {
        $key = match ($entityType) {
            'tenant' => self::tenantKey($entityId),
            'user' => self::userKey($entityId),
            'session' => self::sessionKey($entityId),
            'maintenance' => self::maintenanceKey(),
            default => null,
        };

        $storeFailed = false;
        $shared = self::sharedStore();
        if (! $shared && (bool) config('cache.stores.revocation.enabled', false)) {
            $storeFailed = true;
        }

        if ($shared && $key) {
            try {
                $val = $shared->get($key);
                if (is_array($val)) {
                    return ['found' => true, 'unavailable' => false, 'data' => $val];
                }
            } catch (\Throwable) {
                $storeFailed = true;
            }
        }

        if ($key) {
            try {
                $local = Cache::get($key);
                if (is_array($local)) {
                    return ['found' => true, 'unavailable' => false, 'data' => $local];
                }
            } catch (\Throwable) {
                $storeFailed = true;
            }
        }

        if ($legacyKey !== null) {
            $legacy = self::readRawKey($legacyKey);
            if ($legacy !== null) {
                return ['found' => true, 'unavailable' => false, 'data' => is_array($legacy) ? $legacy : ['legacy' => $legacy]];
            }
        }

        // Attempt authenticated recovery from auth-service when configured
        if ($storeFailed || config('services.auth.verify_via_http', false)) {
            $recovered = self::fetchFromAuthority($entityType, $entityId);
            if (is_array($recovered)) {
                if ($key) {
                    self::cacheRecovered($key, $recovered);
                }

                return ['found' => true, 'unavailable' => false, 'data' => $recovered];
            }
        }

        // Fail closed when shared revocation store was explicitly enabled but is unreachable and authority failed
        $requiresFailClosed = $storeFailed && (bool) config('cache.stores.revocation.enabled', false);

        return ['found' => false, 'unavailable' => $requiresFailClosed, 'data' => null];
    }

    public static function readRawKey(string $key): mixed
    {
        $shared = self::sharedStore();
        if ($shared) {
            try {
                $val = $shared->get($key);
                if ($val !== null) {
                    return $val;
                }
            } catch (\Throwable) {
            }
        }

        try {
            return Cache::get($key);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    protected static function fetchFromAuthority(string $entityType, string $entityId): ?array
    {
        $baseUrl = rtrim((string) config('services.auth.url', ''), '/');
        $internalToken = (string) config('services.auth.internal_token', '');
        if ($baseUrl === '' || $internalToken === '') {
            return null;
        }

        try {
            $res = Http::timeout(1)
                ->withHeaders(['X-Internal-Service-Token' => $internalToken])
                ->get("{$baseUrl}/internal/security-state/{$entityType}/{$entityId}");

            if ($res->successful()) {
                $data = $res->json('data');

                return is_array($data) ? $data : null;
            }
        } catch (\Throwable) {
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function cacheRecovered(string $key, array $data): void
    {
        try {
            Cache::put($key, $data, self::TTL_SECONDS);
        } catch (\Throwable) {
        }

        $shared = self::sharedStore();
        if ($shared) {
            try {
                $shared->put($key, $data, self::TTL_SECONDS);
            } catch (\Throwable) {
            }
        }
    }
}
