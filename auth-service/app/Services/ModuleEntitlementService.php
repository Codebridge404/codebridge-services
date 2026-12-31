<?php

namespace App\Services;

use App\Models\Auth\User;
use App\Support\SchemaGuard;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Cross-Service Module Entitlement & Global Kill-Switch Service.
 *
 * Evaluates platform-wide module kill-switches (platform_modules.is_active) and
 * per-tenant subscriptions (tenant_modules / tenants.enabled_modules), backed
 * by Redis cache with automatic database fallback.
 */
class ModuleEntitlementService
{
    public const GLOBAL_CACHE_KEY = 'platform:modules:global';

    public const TENANT_CACHE_PREFIX = 'platform:modules:tenant:';

    private const LOCAL_TENANT_CACHE_PREFIX = 'auth:platform:modules:tenant:';

    public const CACHE_TTL_SECONDS = 300;

    /**
     * Evaluate whether a user/tenant may access the given module.
     *
     * @return array{allowed: bool, status?: int, code?: string, message?: string}
     */
    public function checkAccess(string $moduleId, ?int $tenantId, ?User $user = null): array
    {
        $normalized = strtolower(trim($moduleId));
        $globalModules = $this->getGlobalModules();
        $module = $globalModules[$normalized] ?? null;

        // 1. Global kill-switch: if registered and is_active=false, return 503 for everyone
        if ($module !== null && ! $module['is_active']) {
            return [
                'allowed' => false,
                'status' => 503,
                'code' => 'MODULE_DISABLED',
                'message' => "Module '{$normalized}' is temporarily unavailable due to a platform kill-switch.",
            ];
        }

        // 2. Verified platform super_admin bypasses per-tenant subscription requirement
        if ($user && UserAuthorizationService::hasPlatformSuperAdminRole($user)) {
            return ['allowed' => true];
        }

        // 3. Core platform modules are always entitled when globally active
        if ($module !== null && $module['is_core']) {
            return ['allowed' => true];
        }

        // 4. Tenant-scoped subscription check
        if (! $tenantId) {
            return [
                'allowed' => false,
                'status' => 403,
                'code' => 'MODULE_NOT_SUBSCRIBED',
                'message' => "Organization context is required to access module '{$normalized}'.",
            ];
        }

        $enabledForTenant = $this->getEnabledModulesForTenant($tenantId);
        if (! in_array($normalized, $enabledForTenant, true)) {
            return [
                'allowed' => false,
                'status' => 403,
                'code' => 'MODULE_NOT_SUBSCRIBED',
                'message' => "Your organization is not subscribed to module '{$normalized}'.",
            ];
        }

        return ['allowed' => true];
    }

    /**
     * Return active module IDs for a tenant (from Redis cache or DB).
     *
     * @return array<int, string>
     */
    public function getEnabledModulesForTenant(?int $tenantId): array
    {
        if (! $tenantId) {
            return [];
        }

        $localKey = self::LOCAL_TENANT_CACHE_PREFIX.$tenantId;
        $nowTs = now()->utc()->getTimestamp();

        try {
            $cached = Cache::get($localKey);
            if (is_array($cached['modules'] ?? null) && array_key_exists('valid_until', $cached)
                && ($cached['valid_until'] === null || $nowTs < (int) $cached['valid_until'])) {
                return $cached['modules'];
            }
        } catch (\Throwable) {
            // Fall through to DB
        }

        [$modules, $validUntil] = $this->resolveTenantEntitlementsFromDb($tenantId);

        $ttl = self::CACHE_TTL_SECONDS;
        if ($validUntil !== null) {
            $secondsLeft = $validUntil - now()->getTimestamp();
            if ($secondsLeft <= 0) {
                return $modules;
            }
            $ttl = max(1, min($ttl, $secondsLeft));
        }

        $payload = [
            'modules' => $modules,
            'valid_until' => $validUntil,
        ];

        try {
            Cache::put($localKey, $payload, $ttl);
        } catch (\Throwable) {
            // A local cache failure must not prevent publication to Operations.
        }
        try {
            // Operations accepts only a list of module IDs on the shared key.
            $this->sharedStore()?->put(self::TENANT_CACHE_PREFIX.$tenantId, $modules, $ttl);
        } catch (\Throwable) {
            // Safe fall-through
        }

        return $modules;
    }

    /**
     * Check whether a subscription row currently grants paid or grace-period access.
     */
    public static function isPaidSubscriptionEligible(object $sub, Carbon $now): bool
    {
        $status = strtolower((string) ($sub->status ?? ''));
        if (! in_array($status, ['active', 'past_due'], true)) {
            return false;
        }

        if (! empty($sub->starts_at) && Carbon::parse($sub->starts_at)->utc()->gt($now)) {
            return false;
        }

        if (empty($sub->expires_at)) {
            return false;
        }

        $expiresAt = Carbon::parse($sub->expires_at)->utc();
        if ($status === 'active' && $now->lt($expiresAt)) {
            return true;
        }

        // Voluntary end-of-period cancellations never receive a grace period.
        if ((bool) ($sub->cancel_at_period_end ?? false)) {
            return false;
        }

        if (empty($sub->grace_period_ends_at)) {
            return false;
        }

        $graceEndsAt = Carbon::parse($sub->grace_period_ends_at)->utc();

        return $now->lt($graceEndsAt);
    }

    /**
     * Resolve effective enabled paid module IDs and the nearest future cutoff timestamp for a tenant.
     *
     * @return array{0: array<int, string>, 1: ?int}
     */
    public function resolveTenantEntitlementsFromDb(int $tenantId, ?Carbon $asOf = null): array
    {
        $now = ($asOf ?? now())->copy()->utc();
        $nowTs = $now->getTimestamp();
        $nearestCutoff = null;

        $trackCutoff = function (?string $timestamp) use ($nowTs, &$nearestCutoff): void {
            if (! $timestamp) {
                return;
            }
            $ts = Carbon::parse($timestamp)->utc()->getTimestamp();
            if ($ts > $nowTs && ($nearestCutoff === null || $ts < $nearestCutoff)) {
                $nearestCutoff = $ts;
            }
        };

        if (SchemaGuard::hasTable('tenants') && SchemaGuard::hasColumn('tenants', 'trial_ends_at')) {
            $trialEnd = DB::table('tenants')->where('id', $tenantId)->where('status', 'trial')->value('trial_ends_at');
            if ($trialEnd !== null) {
                $trialTs = Carbon::parse($trialEnd)->utc()->getTimestamp();
                if ($trialTs <= $nowTs) {
                    return [[], null];
                }
                $trackCutoff($trialEnd);
            }
        }

        if (
            SchemaGuard::hasTable('tenant_subscriptions')
            && SchemaGuard::hasColumn('tenant_subscriptions', 'plan_type')
        ) {
            $selectColumns = ['id', 'plan_type', 'status', 'agreed_price', 'starts_at', 'expires_at', 'grace_period_ends_at'];
            if (SchemaGuard::hasColumn('tenant_subscriptions', 'cancel_at_period_end')) {
                $selectColumns[] = 'cancel_at_period_end';
            }

            $typedSubs = DB::table('tenant_subscriptions')
                ->where('tenant_id', $tenantId)
                ->whereIn('plan_type', ['module', 'family'])
                ->get($selectColumns);

            if ($typedSubs->isNotEmpty()) {
                $granted = [];
                $hasEligibleFamily = false;
                $eligibleModuleSubIds = [];

                // Batch-load payment verification state for all typed subscriptions (zero N+1)
                $verifiedSubIds = [];
                $subsWithAnyPayment = [];
                if (SchemaGuard::hasTable('subscription_payments')) {
                    $subIds = $typedSubs->pluck('id')->all();
                    $paymentRows = DB::table('subscription_payments')
                        ->whereIn('tenant_subscription_id', $subIds)
                        ->get(['tenant_subscription_id', 'status', 'paid_at', 'verified_at', 'applied_at']);

                    foreach ($paymentRows as $pRow) {
                        $sid = (int) $pRow->tenant_subscription_id;
                        $subsWithAnyPayment[$sid] = true;
                        if (
                            strtolower((string) $pRow->status) === 'paid'
                            && $pRow->paid_at !== null
                            && $pRow->verified_at !== null
                            && $pRow->applied_at !== null
                        ) {
                            $verifiedSubIds[$sid] = true;
                        }
                    }
                }

                foreach ($typedSubs as $sub) {
                    $trackCutoff($sub->starts_at);
                    $trackCutoff($sub->expires_at);
                    if (! (bool) ($sub->cancel_at_period_end ?? false)) {
                        $trackCutoff($sub->grace_period_ends_at);
                    }

                    if (! self::isPaidSubscriptionEligible($sub, $now)) {
                        continue;
                    }

                    $sid = (int) $sub->id;
                    $agreedPrice = (float) ($sub->agreed_price ?? 0);
                    $hasVerifiedPayment = isset($verifiedSubIds[$sid]);
                    $hasAnyPayment = isset($subsWithAnyPayment[$sid]);

                    // Direct payment verification: paid contracts require a verified, applied 'paid' payment.
                    // A pending renewal preserves access because the earlier verified 'paid' payment remains in $verifiedSubIds.
                    if ($hasAnyPayment && ! $hasVerifiedPayment) {
                        continue;
                    }
                    if (! $hasAnyPayment && $agreedPrice > 0) {
                        continue;
                    }

                    if ($sub->plan_type === 'family') {
                        $hasEligibleFamily = true;
                    } elseif ($sub->plan_type === 'module') {
                        $eligibleModuleSubIds[] = $sid;
                    }
                }

                if ($hasEligibleFamily) {
                    foreach ($this->getGlobalModules() as $moduleId => $meta) {
                        if ($meta['is_active'] && ! $meta['is_core']) {
                            $granted[] = $moduleId;
                        }
                    }
                }

                if (! empty($eligibleModuleSubIds) && SchemaGuard::hasTable('subscription_entitlements')) {
                    $entitledModules = DB::table('subscription_entitlements')
                        ->whereIn('tenant_subscription_id', $eligibleModuleSubIds)
                        ->pluck('module_id')
                        ->map(fn ($id) => strtolower((string) $id))
                        ->all();

                    $global = $this->getGlobalModules();
                    foreach ($entitledModules as $moduleId) {
                        if (! isset($global[$moduleId]) || $global[$moduleId]['is_active']) {
                            $granted[] = $moduleId;
                        }
                    }
                }

                // Include any active legacy/trial subscriptions alongside typed subscriptions if present
                $legacySubs = DB::table('tenant_subscriptions')
                    ->where('tenant_id', $tenantId)
                    ->whereNull('plan_type')
                    ->whereIn('status', ['active', 'trial', 'past_due'])
                    ->get(['status', 'expires_at', 'trial_ends_at', 'grace_period_ends_at', 'entitlements_json']);

                foreach ($legacySubs as $legacy) {
                    $trackCutoff($legacy->trial_ends_at);
                    $trackCutoff($legacy->expires_at);
                    $trackCutoff($legacy->grace_period_ends_at);
                    $isEligibleLegacy = match ($legacy->status) {
                        'trial' => empty($legacy->trial_ends_at) || Carbon::parse($legacy->trial_ends_at)->utc()->gt($now),
                        'active' => empty($legacy->expires_at) || Carbon::parse($legacy->expires_at)->utc()->gt($now)
                            || (! empty($legacy->grace_period_ends_at) && Carbon::parse($legacy->grace_period_ends_at)->utc()->gt($now)),
                        'past_due' => empty($legacy->grace_period_ends_at) || Carbon::parse($legacy->grace_period_ends_at)->utc()->gt($now),
                        default => false,
                    };
                    if (! $isEligibleLegacy) {
                        continue;
                    }
                    $decoded = is_string($legacy->entitlements_json) ? json_decode($legacy->entitlements_json, true) : [];
                    if (is_array($decoded)) {
                        foreach ($decoded as $mod) {
                            $granted[] = strtolower((string) $mod);
                        }
                    }
                }

                return [array_values(array_unique($granted)), $nearestCutoff];
            }
        }

        return [$this->loadTenantModulesFromDb($tenantId), $nearestCutoff];
    }

    /**
     * Return globally disabled module IDs (kill-switched).
     *
     * @return array<int, string>
     */
    public function getGloballyDisabledModules(): array
    {
        $disabled = [];
        foreach ($this->getGlobalModules() as $id => $meta) {
            if (! $meta['is_active']) {
                $disabled[] = $id;
            }
        }

        return $disabled;
    }

    public function getAuthorizedModules(?int $tenantId): array
    {
        $coreModules = array_keys(array_filter($this->getGlobalModules(), fn ($module) => $module['is_active'] && $module['is_core']));

        return array_values(array_unique(array_merge($coreModules, $this->getEnabledModulesForTenant($tenantId))));
    }

    public function invalidateGlobalCache(): void
    {
        try {
            Cache::forget(self::GLOBAL_CACHE_KEY);
        } catch (\Throwable) {
        }
        try {
            $this->sharedStore()?->forget(self::GLOBAL_CACHE_KEY);
        } catch (\Throwable) {
        }
    }

    public function invalidateTenantCache(int $tenantId): void
    {
        try {
            Cache::forget(self::LOCAL_TENANT_CACHE_PREFIX.$tenantId);
        } catch (\Throwable) {
        }
        try {
            $this->sharedStore()?->forget(self::TENANT_CACHE_PREFIX.$tenantId);
        } catch (\Throwable) {
        }
    }

    /**
     * @return array<string, array{is_active: bool, is_core: bool}>
     */
    protected function getGlobalModules(): array
    {
        try {
            $cached = Cache::get(self::GLOBAL_CACHE_KEY);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (\Throwable) {
            // Fall through to DB
        }

        $modules = [];
        if (SchemaGuard::hasTable('platform_modules')) {
            $rows = DB::table('platform_modules')->get(['id', 'is_active', 'is_core']);
            foreach ($rows as $row) {
                $modules[strtolower((string) $row->id)] = [
                    'is_active' => (bool) $row->is_active,
                    'is_core' => (bool) $row->is_core,
                ];
            }
        }

        try {
            Cache::put(self::GLOBAL_CACHE_KEY, $modules, self::CACHE_TTL_SECONDS);
            $this->sharedStore()?->put(self::GLOBAL_CACHE_KEY, $modules, self::CACHE_TTL_SECONDS);
        } catch (\Throwable) {
        }

        return $modules;
    }

    protected function sharedStore(): ?Repository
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
     * @return array<int, string>
     */
    protected function loadTenantModulesFromDb(int $tenantId): array
    {
        if (SchemaGuard::hasTable('tenant_modules')) {
            $rows = DB::table('tenant_modules')
                ->where('tenant_id', $tenantId)
                ->get(['module_id', 'is_active']);

            if ($rows->isNotEmpty()) {
                return $rows
                    ->filter(fn ($r) => (bool) $r->is_active)
                    ->pluck('module_id')
                    ->map(fn ($id) => strtolower((string) $id))
                    ->values()
                    ->all();
            }
        }

        if (SchemaGuard::hasTable('tenants')) {
            $raw = DB::table('tenants')->where('id', $tenantId)->value('enabled_modules');
            $decoded = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : []);
            if (is_array($decoded)) {
                return array_values(array_map(fn ($id) => strtolower((string) $id), $decoded));
            }
        }

        return [];
    }
}
