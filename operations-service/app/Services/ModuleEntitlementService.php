<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-27
 * Task: Platform Operator Control Plane & Internal Staff RBAC
 */

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Cross-Service Module Entitlement & Global Kill-Switch Service (Operations Service).
 *
 * Evaluates platform-wide module kill-switches and per-tenant subscriptions using:
 * 1. The Auth-owned GET /api/v1/auth/authorize-context payload (enabled_modules / disabled_modules).
 * 2. The shared Redis cache (platform:modules:global & platform:modules:tenant:{id}).
 */
class ModuleEntitlementService
{
    public const GLOBAL_CACHE_KEY = 'platform:modules:global';

    public const TENANT_CACHE_PREFIX = 'platform:modules:tenant:';

    /**
     * Canonical aliases between short route module names and platform_modules IDs.
     *
     * @var array<string, array<int, string>>
     */
    protected const ALIASES = [
        'pos' => ['pos', 'pos-management'],
        'pos-management' => ['pos', 'pos-management'],
        'inventory' => ['inventory', 'inventory-suite'],
        'inventory-suite' => ['inventory', 'inventory-suite'],
        'finance' => ['finance', 'financial-management'],
        'financial-management' => ['finance', 'financial-management'],
        'crm' => ['crm', 'crm-loyalty'],
        'crm-loyalty' => ['crm', 'crm-loyalty'],
        'hrm' => ['hrm', 'staff-hrm'],
        'staff-hrm' => ['hrm', 'staff-hrm'],
        'meetings' => ['meetings', 'meeting-management'],
        'meeting-management' => ['meetings', 'meeting-management'],
        'shop' => ['shop', 'shop-storefront'],
        'shop-storefront' => ['shop', 'shop-storefront'],
    ];

    /**
     * Evaluate whether the current request/tenant may access the given module.
     *
     * @return array{allowed: bool, status?: int, code?: string, message?: string}
     */
    public function checkAccess(string $moduleId, Request $request, ?User $user = null): array
    {
        $normalized = strtolower(trim($moduleId));
        $candidates = self::ALIASES[$normalized] ?? [$normalized];
        $authContext = $request->attributes->get('auth_context');
        $authContext = is_array($authContext) ? $authContext : [];

        $globalModules = $this->getGlobalModules();
        $tenantId = $authContext['tenant_id'] ?? $user?->tenant_id ?? $request->attributes->get('auth_tenant_id');
        $tenantId = is_numeric($tenantId) ? (int) $tenantId : null;
        $enabledModules = $this->moduleIds($authContext['enabled_modules'] ?? null)
            ?? ($tenantId ? $this->getCachedTenantModules($tenantId) : null);
        $disabledModules = $this->moduleIds($authContext['disabled_modules'] ?? null);
        $platformAdmin = ($authContext['is_platform_super_admin'] ?? $user?->isPlatformSuperAdmin) === true
            || ($authContext['is_platform_operator'] ?? false) === true;

        $isolatedTest = app()->environment('testing') && config('services.auth.allow_unconfigured_entitlements', false)
            && ! $this->usesSharedStore() && ! config('services.auth.verify_via_http', false);

        if (! $isolatedTest && (($globalModules === null && $disabledModules === null) || ($tenantId && $enabledModules === null))) {
            $remote = $this->fetchAuthorizationContext($request, $user, $tenantId);
            $enabledModules = $this->moduleIds($remote['enabled_modules'] ?? null) ?? $enabledModules;
            $disabledModules = $this->moduleIds($remote['disabled_modules'] ?? null) ?? $disabledModules;
            $platformAdmin = ($remote['is_platform_super_admin'] ?? false) === true
                || ($remote['is_platform_operator'] ?? false) === true
                || $platformAdmin;
        }

        // 1. Global kill-switch via Auth authorize-context or shared Redis cache -> 503 MODULE_DISABLED
        foreach ($candidates as $candidate) {
            if (in_array($candidate, $disabledModules ?? [], true)) {
                return [
                    'allowed' => false,
                    'status' => 503,
                    'code' => 'MODULE_DISABLED',
                    'message' => "Module '{$normalized}' is temporarily unavailable due to a platform kill-switch.",
                ];
            }

            if (is_array($globalModules) && isset($globalModules[$candidate]) && ! ($globalModules[$candidate]['is_active'] ?? true)) {
                return [
                    'allowed' => false,
                    'status' => 503,
                    'code' => 'MODULE_DISABLED',
                    'message' => "Module '{$normalized}' is temporarily unavailable due to a platform kill-switch.",
                ];
            }
        }

        if ($isolatedTest && $globalModules === null && $enabledModules === null && $disabledModules === null) {
            return ['allowed' => true];
        }

        if ($globalModules === null && $disabledModules === null) {
            return $this->unavailable();
        }

        // 2. Verified platform super_admin bypasses per-tenant subscription requirement
        if ($platformAdmin) {
            return ['allowed' => true];
        }

        // 3. Core platform modules are always entitled when globally active
        if (is_array($globalModules)) {
            foreach ($candidates as $candidate) {
                if (! empty($globalModules[$candidate]['is_core'])) {
                    return ['allowed' => true];
                }
            }
        }

        // 4. Tenant-scoped subscription check via authorize-context or shared Redis cache
        if (! $tenantId) {
            return [
                'allowed' => false,
                'status' => 403,
                'code' => 'MODULE_NOT_SUBSCRIBED',
                'message' => "Organization context is required to access module '{$normalized}'.",
            ];
        }

        if ($enabledModules === null) {
            return $this->unavailable();
        }

        foreach ($candidates as $candidate) {
            if (in_array($candidate, $enabledModules, true)) {
                return ['allowed' => true];
            }
        }

        return [
            'allowed' => false,
            'status' => 403,
            'code' => 'MODULE_NOT_SUBSCRIBED',
            'message' => "Your organization is not subscribed to module '{$normalized}'.",
        ];
    }

    private function moduleIds(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }

        foreach ($value as $moduleId) {
            if (! is_string($moduleId) || trim($moduleId) === '') {
                return null;
            }
        }

        return array_map('strtolower', $value);
    }

    private function fetchAuthorizationContext(Request $request, ?User $user, ?int $tenantId): array
    {
        if (! $user || ! $request->bearerToken()) {
            return [];
        }

        try {
            $contract = app(AuthServiceClient::class)->authorizeContext(
                $request->bearerToken(),
                $tenantId ? (string) $tenantId : null,
                $request->header('X-App-Key'),
            );
        } catch (\Throwable) {
            return [];
        }

        $data = $contract['data'] ?? [];

        return ! empty($contract['authorized']) && (int) ($data['user_id'] ?? 0) === (int) $user->id
            && ($tenantId === null || (int) ($data['tenant_id'] ?? 0) === $tenantId) ? $data : [];
    }

    private function unavailable(): array
    {
        return [
            'allowed' => false,
            'status' => 503,
            'code' => 'ENTITLEMENTS_UNAVAILABLE',
            'message' => 'Module access could not be verified. Please try again later.',
        ];
    }

    /**
     * @return array<string, array{is_active: bool, is_core: bool}>|null
     */
    protected function getGlobalModules(): ?array
    {
        return $this->readFromCaches(self::GLOBAL_CACHE_KEY);
    }

    /**
     * @return array<int, string>|null
     */
    protected function getCachedTenantModules(int $tenantId): ?array
    {
        return $this->moduleIds($this->readFromCaches(self::TENANT_CACHE_PREFIX.$tenantId));
    }

    protected function readFromCaches(string $key): ?array
    {
        try {
            $value = $this->usesSharedStore() ? $this->sharedStore()?->get($key) : Cache::get($key);

            return is_array($value) ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function usesSharedStore(): bool
    {
        return (bool) config('cache.stores.revocation.enabled', false) || config('cache.default') === 'redis';
    }

    protected function sharedStore(): ?Repository
    {
        return SharedSecurityStateReader::sharedStore();
    }
}
