<?php

namespace App\Services;

use App\Support\SchemaGuard;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/**
 * Authoritative security state publisher, outbox dispatcher, and Redis reader.
 *
 * Key schema (environment-isolated):
 *  - security:{env}:tenant:{id}    => {status, version, updated_at}
 *  - security:{env}:user:{id}      => {token_version, updated_at}
 *  - security:{env}:session:{sid}  => {revoked, reason, updated_at}
 *  - security:{env}:maintenance    => {enabled, block_mutations, message, starts_at, ends_at, version, updated_at}
 *  - Pub/Sub invalidation channel  => security:{env}:invalidation (best-effort fast signal only)
 */
class SharedSecurityStateService
{
    public const TENANT_STATUS_PREFIX = 'tenant_status:';

    public const TENANT_STATUS_VERSION_PREFIX = 'tenant_status_version:';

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

    public static function invalidationChannel(): string
    {
        return 'security:'.self::envPrefix().':invalidation';
    }

    public static function publishTenantStatus(int $tenantId, string $status, ?int $version = null): void
    {
        $normalized = strtolower(trim($status));
        $resolvedVersion = $version;

        if ($resolvedVersion === null && SchemaGuard::hasTable('tenants') && SchemaGuard::hasColumn('tenants', 'status_version')) {
            $row = DB::table('tenants')->where('id', $tenantId)->select('status_version')->first();
            $resolvedVersion = (int) ($row->status_version ?? 1);
        }
        $resolvedVersion = max(1, (int) ($resolvedVersion ?? 1));

        $payload = [
            'status' => $normalized,
            'version' => $resolvedVersion,
            'updated_at' => now()->toIso8601String(),
        ];

        self::recordAndDispatch('tenant', (string) $tenantId, $resolvedVersion, $payload);

        // Backward-compatible legacy keys
        self::writeLegacyKey(self::TENANT_STATUS_PREFIX.$tenantId, $normalized);
        $nextLegacyVer = ((int) (self::readFromStores(self::TENANT_STATUS_VERSION_PREFIX.$tenantId) ?? 0)) + 1;
        self::writeLegacyKey(self::TENANT_STATUS_VERSION_PREFIX.$tenantId, $nextLegacyVer);
    }

    public static function publishUserTokenVersion(int $userId, int $tokenVersion): void
    {
        $payload = [
            'token_version' => max(1, $tokenVersion),
            'version' => max(1, $tokenVersion),
            'updated_at' => now()->toIso8601String(),
        ];

        self::recordAndDispatch('user', (string) $userId, max(1, $tokenVersion), $payload);

        // Legacy session cutoff compatibility for older operations-service readers
        self::writeLegacyKey("revoked_user_sessions:{$userId}", time());
    }

    public static function publishSessionRevocation(string $sid, string $reason = 'revoked'): void
    {
        $payload = [
            'revoked' => true,
            'reason' => $reason,
            'version' => 1,
            'updated_at' => now()->toIso8601String(),
        ];

        self::recordAndDispatch('session', $sid, 1, $payload);
        self::writeLegacyKey("revoked_sid:{$sid}", 1);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function publishMaintenanceConfig(array $config): void
    {
        $version = max(1, (int) ($config['version'] ?? 1));
        $payload = array_merge($config, [
            'version' => $version,
            'updated_at' => now()->toIso8601String(),
        ]);

        self::recordAndDispatch('maintenance', 'global', $version, $payload);
        self::writeLegacyKey(MaintenanceModeService::CACHE_KEY, $payload);
    }

    /**
     * Record a transactional outbox event and attempt immediate monotonic Redis dispatch.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function recordAndDispatch(string $entityType, string $entityId, int $version, array $payload): bool
    {
        $outboxId = null;
        if (SchemaGuard::hasTable('security_state_outbox')) {
            $outboxId = DB::table('security_state_outbox')->insertGetId([
                'event_uuid' => (string) Str::uuid(),
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'version' => $version,
                'payload' => json_encode($payload),
                'attempts' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $dispatched = self::dispatchPayloadToStores($entityType, $entityId, $version, $payload);

        if ($outboxId !== null) {
            if ($dispatched) {
                DB::table('security_state_outbox')
                    ->where('id', $outboxId)
                    ->update(['dispatched_at' => now(), 'updated_at' => now()]);
            } else {
                DB::table('security_state_outbox')
                    ->where('id', $outboxId)
                    ->update([
                        'attempts' => 1,
                        'last_error' => 'Initial Redis dispatch failed; queued for retry.',
                        'next_retry_at' => now()->addSeconds(5),
                        'updated_at' => now(),
                    ]);
            }
        }

        return $dispatched;
    }

    /**
     * Write payload to Redis only if the incoming version is >= the currently stored version.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function dispatchPayloadToStores(string $entityType, string $entityId, int $version, array $payload): bool
    {
        $key = self::keyForEntity($entityType, $entityId);
        if (! $key) {
            return false;
        }

        $localOk = self::writeToStore(Cache::store(), $key, $version, $payload, $entityType, $entityId);

        $sharedRequired = (bool) config('cache.stores.revocation.enabled', false) || config('cache.default') === 'redis';
        if ($sharedRequired) {
            $sharedStore = self::sharedStore();
            if (! $sharedStore) {
                return false;
            }

            $sharedOk = self::writeToStore($sharedStore, $key, $version, $payload, $entityType, $entityId);
            if (! $sharedOk) {
                return false;
            }

            self::publishInvalidationSignal($entityType, $entityId, $version);

            return true;
        }

        if ($localOk) {
            self::publishInvalidationSignal($entityType, $entityId, $version);
        }

        return $localOk;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function writeToStore(Repository $store, string $key, int $version, array $payload, string $entityType, string $entityId): bool
    {
        try {
            $existing = $store->get($key);
            if (is_array($existing) && isset($existing['version']) && (int) $existing['version'] > $version) {
                // Reject stale out-of-order event
                return true;
            }
            $store->put($key, $payload, self::TTL_SECONDS);

            return true;
        } catch (\Throwable $e) {
            Log::warning('Security state Redis write failed.', [
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public static function reconcilePendingOutbox(int $limit = 100): array
    {
        if (! SchemaGuard::hasTable('security_state_outbox')) {
            return ['processed' => 0, 'dispatched' => 0, 'failed' => 0];
        }

        $pending = DB::table('security_state_outbox')
            ->whereNull('dispatched_at')
            ->where(function ($q) {
                $q->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now());
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $dispatched = 0;
        $failed = 0;

        foreach ($pending as $row) {
            $payload = json_decode((string) $row->payload, true);
            if (! is_array($payload)) {
                continue;
            }

            $ok = self::dispatchPayloadToStores($row->entity_type, $row->entity_id, (int) $row->version, $payload);
            if ($ok) {
                DB::table('security_state_outbox')->where('id', $row->id)->update([
                    'dispatched_at' => now(),
                    'last_error' => null,
                    'updated_at' => now(),
                ]);
                $dispatched++;
            } else {
                $attempts = ((int) $row->attempts) + 1;
                $backoff = min(300, 5 * (2 ** min($attempts, 6)));
                DB::table('security_state_outbox')->where('id', $row->id)->update([
                    'attempts' => $attempts,
                    'last_error' => 'Redis store unavailable during outbox reconciliation.',
                    'next_retry_at' => now()->addSeconds($backoff),
                    'updated_at' => now(),
                ]);
                $failed++;
            }
        }

        return ['processed' => $pending->count(), 'dispatched' => $dispatched, 'failed' => $failed];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getTenantState(int $tenantId): ?array
    {
        $key = self::tenantKey($tenantId);
        $cached = self::readFromStores($key);
        if (is_array($cached) && isset($cached['status'])) {
            return $cached;
        }

        // Missing or expired key: reload authoritatively from auth DB
        if (SchemaGuard::hasTable('tenants')) {
            $cols = ['status'];
            if (SchemaGuard::hasColumn('tenants', 'status_version')) {
                $cols[] = 'status_version';
            }
            $row = DB::table('tenants')->where('id', $tenantId)->select($cols)->first();
            if ($row) {
                $state = [
                    'status' => strtolower((string) $row->status),
                    'version' => max(1, (int) ($row->status_version ?? 1)),
                    'updated_at' => now()->toIso8601String(),
                ];
                self::dispatchPayloadToStores('tenant', (string) $tenantId, $state['version'], $state);

                return $state;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getUserState(int $userId): ?array
    {
        $key = self::userKey($userId);
        $cached = self::readFromStores($key);
        if (is_array($cached) && isset($cached['token_version'])) {
            return $cached;
        }

        if (SchemaGuard::hasTable('users') && SchemaGuard::hasColumn('users', 'token_version')) {
            $row = DB::table('users')->where('id', $userId)->select('token_version')->first();
            if ($row) {
                $ver = max(1, (int) ($row->token_version ?? 1));
                $state = [
                    'token_version' => $ver,
                    'version' => $ver,
                    'updated_at' => now()->toIso8601String(),
                ];
                self::dispatchPayloadToStores('user', (string) $userId, $ver, $state);

                return $state;
            }
        }

        return null;
    }

    public static function isSessionRevoked(string $sid): bool
    {
        $cached = self::readFromStores(self::sessionKey($sid));
        if (is_array($cached) && ! empty($cached['revoked'])) {
            return true;
        }

        if (Str::isUuid($sid) && SchemaGuard::hasTable('user_sessions')) {
            $row = DB::table('user_sessions')->where('uuid', $sid)->select('revoked_at', 'expires_at')->first();
            if (! $row || $row->revoked_at !== null || ($row->expires_at !== null && strtotime((string) $row->expires_at) <= time())) {
                self::dispatchPayloadToStores('session', $sid, 1, [
                    'revoked' => true,
                    'reason' => 'db_revoked_or_expired',
                    'version' => 1,
                    'updated_at' => now()->toIso8601String(),
                ]);

                return true;
            }
        }

        return false;
    }

    public static function getTenantStatus(int $tenantId): ?string
    {
        $state = self::getTenantState($tenantId);
        if (is_array($state) && isset($state['status']) && is_string($state['status'])) {
            return strtolower($state['status']);
        }

        $legacy = self::readFromStores(self::TENANT_STATUS_PREFIX.$tenantId);

        return is_string($legacy) && $legacy !== '' ? strtolower($legacy) : null;
    }

    public static function isTenantSuspended(?int $tenantId): bool
    {
        if (! $tenantId) {
            return false;
        }

        return in_array(strtolower((string) self::getTenantStatus($tenantId)), ['suspended', 'disabled', 'deleted'], true);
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

    private static function keyForEntity(string $entityType, string $entityId): ?string
    {
        return match ($entityType) {
            'tenant' => self::tenantKey($entityId),
            'user' => self::userKey($entityId),
            'session' => self::sessionKey($entityId),
            'maintenance' => self::maintenanceKey(),
            default => null,
        };
    }

    private static function readFromStores(string $key): mixed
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

    private static function writeLegacyKey(string $key, mixed $value): void
    {
        try {
            Cache::put($key, $value, self::TTL_SECONDS);
        } catch (\Throwable) {
        }

        $shared = self::sharedStore();
        if ($shared) {
            try {
                $shared->put($key, $value, self::TTL_SECONDS);
            } catch (\Throwable) {
            }
        }
    }

    private static function publishInvalidationSignal(string $entityType, string $entityId, int $version): void
    {
        if (config('cache.default') !== 'redis' && ! config('cache.stores.revocation.enabled', false)) {
            return;
        }

        try {
            $connection = config('cache.stores.revocation.connection', 'default');
            Redis::connection($connection)->publish(
                self::invalidationChannel(),
                json_encode([
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                    'version' => $version,
                    'emitted_at' => now()->toIso8601String(),
                ])
            );
        } catch (\Throwable) {
            // Pub/Sub is best-effort fast invalidation; shared Redis state + outbox remain authoritative.
        }
    }
}
