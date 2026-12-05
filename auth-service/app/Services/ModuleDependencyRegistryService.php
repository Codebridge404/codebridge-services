<?php

namespace App\Services;

use App\Support\SchemaGuard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Module Dependency Registry & Cross-Service Diagnostics Aggregator.
 */
class ModuleDependencyRegistryService
{
    public const DIAGNOSTICS_CACHE_TTL_SECONDS = 30;

    public const VALID_SERVICES = ['auth-service', 'operations-service'];

    /**
     * Default module-to-service & route-prefix mappings when not overridden on platform_modules.
     *
     * @var array<string, array{services: array<int, string>, auth_prefixes: array<int, string>, operations_prefixes: array<int, string>}>
     */
    protected const DEFAULT_MODULE_MAP = [
        'pos' => [
            'services' => ['auth-service', 'operations-service'],
            'auth_prefixes' => ['/api/v1/auth/quick-switch', '/api/v1/outlets'],
            'operations_prefixes' => ['/api/v1/pos', '/api/v1/pos-bff', '/api/v1/sales', '/api/v1/carts', '/api/v1/payments', '/api/v1/shifts'],
        ],
        'inventory' => [
            'services' => ['auth-service', 'operations-service'],
            'auth_prefixes' => ['/api/v1/suppliers'],
            'operations_prefixes' => ['/api/v1/inventory', '/api/v1/products', '/api/v1/categories', '/api/v1/brands', '/api/v1/purchase-orders'],
        ],
        'kds' => [
            'services' => ['operations-service'],
            'auth_prefixes' => [],
            'operations_prefixes' => ['/api/v1/kds'],
        ],
        'tables' => [
            'services' => ['operations-service'],
            'auth_prefixes' => [],
            'operations_prefixes' => ['/api/v1/tables'],
        ],
        'meetings' => [
            'services' => ['auth-service'],
            'auth_prefixes' => ['/api/v1/meetings', '/api/v1/meeting-rooms'],
            'operations_prefixes' => [],
        ],
        'crm' => [
            'services' => ['auth-service'],
            'auth_prefixes' => ['/api/v1/crm', '/api/v1/customers', '/api/v1/gift-cards'],
            'operations_prefixes' => [],
        ],
        'hrm' => [
            'services' => ['auth-service'],
            'auth_prefixes' => ['/api/v1/employees', '/api/v1/departments', '/api/v1/attendance'],
            'operations_prefixes' => [],
        ],
        'security' => [
            'services' => ['auth-service'],
            'auth_prefixes' => ['/api/v1/auth', '/api/v1/security-events', '/api/v1/audit-logs', '/api/v1/super-admin/security'],
            'operations_prefixes' => [],
        ],
    ];

    /**
     * Validate required_services and prerequisites against platform_modules (rejecting unknown refs, self-deps, and cycles).
     *
     * @param  array<int, string>  $requiredServices
     * @param  array<int, string>  $prerequisites
     * @return array<int, string> Validation error messages (empty if valid)
     */
    public function validateDependencies(string $slug, array $requiredServices, array $prerequisites): array
    {
        $errors = [];
        $normalizedSlug = strtolower(trim($slug));

        foreach ($requiredServices as $svc) {
            $s = strtolower(trim((string) $svc));
            if (! in_array($s, self::VALID_SERVICES, true)) {
                $errors[] = "Unknown required service '{$svc}'. Allowed: " . implode(', ', self::VALID_SERVICES) . '.';
            }
        }

        $normalizedPrereqs = [];
        foreach ($prerequisites as $dep) {
            $depSlug = strtolower(trim((string) $dep));
            if ($depSlug === '') {
                continue;
            }
            if ($depSlug === $normalizedSlug) {
                $errors[] = "Module '{$normalizedSlug}' cannot depend on itself.";
                continue;
            }
            $normalizedPrereqs[] = $depSlug;
        }

        if ($normalizedPrereqs === []) {
            return $errors;
        }

        $allModules = DB::table('platform_modules')->get(['id', 'prerequisites']);
        $graph = [];
        foreach ($allModules as $mod) {
            $id = strtolower((string) $mod->id);
            $raw = $mod->prerequisites ?? null;
            $decoded = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : []);
            $graph[$id] = is_array($decoded)
                ? array_values(array_map(fn ($x) => strtolower(trim((string) $x)), $decoded))
                : [];
        }

        foreach ($normalizedPrereqs as $depSlug) {
            if (! array_key_exists($depSlug, $graph)) {
                $errors[] = "Unknown prerequisite module '{$depSlug}'.";
            }
        }

        if ($errors !== []) {
            return $errors;
        }

        // Apply candidate edges and run DFS cycle detection from $normalizedSlug
        $graph[$normalizedSlug] = array_values(array_unique($normalizedPrereqs));
        if ($this->hasCycleFrom($normalizedSlug, $graph)) {
            $errors[] = "Circular dependency detected involving module '{$normalizedSlug}'.";
        }

        return $errors;
    }

    /**
     * Collect aggregated cross-service diagnostics for a module slug.
     *
     * @return array<string, mixed>|null
     */
    public function collectDiagnostics(string $slug, bool $bypassCache = false): ?array
    {
        $normalizedSlug = strtolower(trim($slug));
        $module = DB::table('platform_modules')->where('id', $normalizedSlug)->first();
        if (! $module) {
            return null;
        }

        $cacheKey = "diagnostics:module:{$normalizedSlug}";
        if (! $bypassCache) {
            try {
                $cached = Cache::get($cacheKey);
                if (is_array($cached)) {
                    return $cached;
                }
            } catch (\Throwable) {
            }
        }

        $mapping = $this->resolveModuleMapping($normalizedSlug, $module);
        $requiredServices = $mapping['services'];

        $services = [];
        $partial = false;

        $authMetrics = null;
        if (in_array('auth-service', $requiredServices, true)) {
            $authMetrics = $this->collectAuthServiceDiagnostics($mapping['auth_prefixes']);
            $services[] = $authMetrics['service'];
            if ($authMetrics['service']['status'] !== 'healthy') {
                $partial = true;
            }
        }

        $opsMetrics = null;
        if (in_array('operations-service', $requiredServices, true)) {
            $opsMetrics = $this->fetchOperationsDiagnostics($mapping['operations_prefixes']);
            $services[] = $opsMetrics['service'];
            if ($opsMetrics['service']['status'] === 'unknown') {
                $partial = true;
            }
        }

        $requests24h = $this->mergeRequestMetrics($authMetrics, $opsMetrics);
        if ($requests24h['status'] !== 'complete') {
            $partial = true;
        }

        $activeTenants = $this->countDistinctActiveTenants($normalizedSlug);
        $prerequisites = $this->resolvePrerequisites($module);

        $result = [
            'module' => [
                'slug' => $normalizedSlug,
                'name' => $module->name,
                'enabled' => (bool) $module->is_active,
                'is_core' => (bool) ($module->is_core ?? false),
            ],
            'services' => $services,
            'requests_24h' => $requests24h,
            'active_tenants' => $activeTenants,
            'prerequisites' => $prerequisites,
            'partial' => $partial,
            'cached_at' => now()->toIso8601String(),
            'cache_ttl_seconds' => self::DIAGNOSTICS_CACHE_TTL_SECONDS,
        ];

        try {
            Cache::put($cacheKey, $result, self::DIAGNOSTICS_CACHE_TTL_SECONDS);
        } catch (\Throwable) {
        }

        return $result;
    }

    /**
     * @param  array<string, array<int, string>>  $graph
     */
    protected function hasCycleFrom(string $start, array $graph): bool
    {
        $visited = [];
        $inStack = [];

        $dfs = function (string $node) use (&$dfs, &$visited, &$inStack, $graph): bool {
            $inStack[$node] = true;
            $visited[$node] = true;

            foreach ($graph[$node] ?? [] as $neighbor) {
                if (! empty($inStack[$neighbor])) {
                    return true;
                }
                if (empty($visited[$neighbor]) && $dfs($neighbor)) {
                    return true;
                }
            }

            $inStack[$node] = false;

            return false;
        };

        return $dfs($start);
    }

    /**
     * @return array{services: array<int, string>, auth_prefixes: array<int, string>, operations_prefixes: array<int, string>}
     */
    protected function resolveModuleMapping(string $slug, object $module): array
    {
        $default = self::DEFAULT_MODULE_MAP[$slug] ?? [
            'services' => ['auth-service'],
            'auth_prefixes' => ["/api/v1/{$slug}"],
            'operations_prefixes' => ["/api/v1/{$slug}"],
        ];

        $rawServices = $module->required_services ?? null;
        $decodedServices = is_string($rawServices) ? json_decode($rawServices, true) : (is_array($rawServices) ? $rawServices : null);
        if (is_array($decodedServices) && $decodedServices !== []) {
            $default['services'] = array_values(array_unique(array_map(fn ($s) => strtolower(trim((string) $s)), $decodedServices)));
        }

        return $default;
    }

    /**
     * @param  array<int, string>  $prefixes
     * @return array<string, mixed>
     */
    protected function collectAuthServiceDiagnostics(array $prefixes): array
    {
        $checkedAt = now()->toIso8601String();
        $dbOk = false;
        $cacheOk = false;

        try {
            DB::select('SELECT 1');
            $dbOk = true;
        } catch (\Throwable) {
        }

        try {
            $probe = 'diag_auth_probe:'.uniqid('', true);
            Cache::put($probe, '1', 5);
            $cacheOk = Cache::get($probe) === '1';
        } catch (\Throwable) {
        }

        $status = $dbOk && $cacheOk ? 'healthy' : ($dbOk ? 'degraded' : 'unhealthy');
        $windowEnd = now();
        $windowStart = $windowEnd->copy()->subHours(24);

        if (! SchemaGuard::hasTable('api_request_logs')) {
            return [
                'service' => ['name' => 'auth-service', 'status' => $status, 'checked_at' => $checkedAt],
                'requests_24h' => [
                    'total' => 0,
                    'server_errors' => 0,
                    'status' => 'unavailable',
                    'window_start' => $windowStart->toIso8601String(),
                    'window_end' => $windowEnd->toIso8601String(),
                    'source' => 'auth-service.api_request_logs',
                ],
            ];
        }

        if ($prefixes === []) {
            return [
                'service' => ['name' => 'auth-service', 'status' => $status, 'checked_at' => $checkedAt],
                'requests_24h' => [
                    'total' => 0,
                    'server_errors' => 0,
                    'status' => 'complete',
                    'window_start' => $windowStart->toIso8601String(),
                    'window_end' => $windowEnd->toIso8601String(),
                    'source' => 'auth-service.api_request_logs',
                ],
            ];
        }

        $query = DB::table('api_request_logs')
            ->where('created_at', '>=', $windowStart)
            ->where('created_at', '<=', $windowEnd)
            ->where(function ($q) use ($prefixes) {
                foreach ($prefixes as $prefix) {
                    $normalized = ltrim($prefix, '/');
                    $escaped = SchemaGuard::escapeLike($normalized);
                    $q->orWhere('path', 'like', $escaped.'%')
                        ->orWhere('path', 'like', '/'.$escaped.'%');
                }
            });

        $row = $query->selectRaw(
            'COUNT(*) as total_count, SUM(CASE WHEN status_code >= 500 THEN 1 ELSE 0 END) as server_error_count'
        )->first();

        return [
            'service' => ['name' => 'auth-service', 'status' => $status, 'checked_at' => $checkedAt],
            'requests_24h' => [
                'total' => (int) ($row->total_count ?? 0),
                'server_errors' => (int) ($row->server_error_count ?? 0),
                'status' => 'complete',
                'window_start' => $windowStart->toIso8601String(),
                'window_end' => $windowEnd->toIso8601String(),
                'source' => 'auth-service.api_request_logs',
            ],
        ];
    }

    /**
     * @param  array<int, string>  $prefixes
     * @return array<string, mixed>
     */
    protected function fetchOperationsDiagnostics(array $prefixes): array
    {
        $checkedAt = now()->toIso8601String();
        $baseUrl = rtrim((string) config('services.internal.operations_url', ''), '/');
        $token = (string) config('services.internal.token', '');
        $timeoutSeconds = max(0.2, ((int) config('services.internal.timeout_ms', 1500)) / 1000);
        $windowEnd = now();
        $windowStart = $windowEnd->copy()->subHours(24);

        if ($baseUrl !== '' && $token !== '') {
            try {
                $response = Http::timeout($timeoutSeconds)
                    ->withHeaders(['X-Internal-Service-Token' => $token])
                    ->get("{$baseUrl}/internal/diagnostics/metrics", [
                        'prefixes' => implode(',', $prefixes),
                    ]);

                if ($response->successful()) {
                    $data = $response->json('data');
                    if (is_array($data) && isset($data['service'], $data['requests_24h'])) {
                        return $data;
                    }
                }
            } catch (\Throwable) {
            }
        }

        // Unreachable or timed out: report unknown and partial, never silently healthy
        return [
            'service' => ['name' => 'operations-service', 'status' => 'unknown', 'checked_at' => $checkedAt],
            'requests_24h' => [
                'total' => 0,
                'server_errors' => 0,
                'status' => 'unavailable',
                'window_start' => $windowStart->toIso8601String(),
                'window_end' => $windowEnd->toIso8601String(),
                'source' => 'operations-service.internal.diagnostics',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $authMetrics
     * @param  array<string, mixed>|null  $opsMetrics
     * @return array<string, mixed>
     */
    protected function mergeRequestMetrics(?array $authMetrics, ?array $opsMetrics): array
    {
        $parts = array_values(array_filter([$authMetrics['requests_24h'] ?? null, $opsMetrics['requests_24h'] ?? null]));
        $total = 0;
        $serverErrors = 0;
        $statuses = [];
        $sources = [];
        $windowStart = now()->subHours(24)->toIso8601String();
        $windowEnd = now()->toIso8601String();

        foreach ($parts as $p) {
            $total += (int) ($p['total'] ?? 0);
            $serverErrors += (int) ($p['server_errors'] ?? 0);
            $statuses[] = (string) ($p['status'] ?? 'unavailable');
            if (! empty($p['source'])) {
                $sources[] = $p['source'];
            }
            if (! empty($p['window_start'])) {
                $windowStart = $p['window_start'];
            }
            if (! empty($p['window_end'])) {
                $windowEnd = $p['window_end'];
            }
        }

        $overallStatus = 'complete';
        if (in_array('unavailable', $statuses, true)) {
            $overallStatus = in_array('complete', $statuses, true) ? 'partial' : 'unavailable';
        } elseif (in_array('partial', $statuses, true)) {
            $overallStatus = 'partial';
        }

        return [
            'total' => $total,
            'server_errors' => $serverErrors,
            'server_error_rate_percent' => $total > 0 ? round(($serverErrors / $total) * 100, 2) : null,
            'status' => $overallStatus,
            'window_start' => $windowStart,
            'window_end' => $windowEnd,
            'sources' => $sources,
        ];
    }

    /**
     * Count distinct active tenants (`status = 'active'`) with an enabled entitlement for $slug.
     *
     * @return array{count: int, as_of: string, source: string}
     */
    protected function countDistinctActiveTenants(string $slug): array
    {
        $activeTenantIds = [];

        if (SchemaGuard::hasTable('tenant_modules')) {
            $fromPivot = DB::table('tenant_modules')
                ->join('tenants', 'tenant_modules.tenant_id', '=', 'tenants.id')
                ->where('tenants.status', 'active')
                ->where('tenant_modules.module_id', $slug)
                ->where('tenant_modules.is_active', true)
                ->distinct()
                ->pluck('tenants.id');

            foreach ($fromPivot as $tid) {
                $activeTenantIds[(int) $tid] = true;
            }
        }

        if (SchemaGuard::hasTable('tenants') && SchemaGuard::hasColumn('tenants', 'enabled_modules')) {
            $tenants = DB::table('tenants')
                ->where('status', 'active')
                ->whereNotNull('enabled_modules')
                ->get(['id', 'enabled_modules']);

            foreach ($tenants as $tenant) {
                $decoded = is_string($tenant->enabled_modules)
                    ? json_decode($tenant->enabled_modules, true)
                    : (is_array($tenant->enabled_modules) ? $tenant->enabled_modules : []);
                if (is_array($decoded)) {
                    $normalized = array_map(fn ($m) => strtolower(trim((string) $m)), $decoded);
                    if (in_array($slug, $normalized, true)) {
                        $activeTenantIds[(int) $tenant->id] = true;
                    }
                }
            }
        }

        return [
            'count' => count($activeTenantIds),
            'as_of' => now()->toIso8601String(),
            'source' => 'tenants(status=active)+tenant_modules',
        ];
    }

    /**
     * @return array<int, array{slug: string, required: bool, enabled: bool}>
     */
    protected function resolvePrerequisites(object $module): array
    {
        $raw = $module->prerequisites ?? null;
        $decoded = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : []);
        if (! is_array($decoded) || $decoded === []) {
            return [];
        }

        $slugs = array_values(array_unique(array_map(fn ($x) => strtolower(trim((string) $x)), $decoded)));
        $mods = DB::table('platform_modules')->whereIn('id', $slugs)->pluck('is_active', 'id');

        $out = [];
        foreach ($slugs as $depSlug) {
            $out[] = [
                'slug' => $depSlug,
                'required' => true,
                'enabled' => (bool) ($mods[$depSlug] ?? false),
            ];
        }

        return $out;
    }
}
