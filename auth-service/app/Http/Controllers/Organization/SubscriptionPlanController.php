<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Super Admin Subscription Plans & Tiers CRUD Controller
 */

namespace App\Http\Controllers\Organization;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SubscriptionPlanController extends Controller
{
    /**
     * List all subscription plans with live tenant adoption & MRR/ARR stats.
     * GET /api/v1/super-admin/subscription-plans
     */
    public function index(Request $request)
    {
        $query = DB::table('subscription_plans')->orderBy('price', 'asc');
        $planType = $request->query('plan_type');
        if (in_array($planType, ['module', 'family'], true) && Schema::hasColumn('subscription_plans', 'plan_type')) {
            $query->where('plan_type', $planType);
        }
        $rows = $query->get();

        // Map plans by ID, slug, name, and tier_code so active subscriptions always resolve accurately
        $planCountSets = [];
        $planBySlug = [];
        $planByName = [];
        $planPriceById = [];
        $planIsActiveById = [];
        $firstPlanByTier = [];

        foreach ($rows as $row) {
            $planId = (int) $row->id;
            $features = json_decode((string) $row->features_json, true) ?: [];
            $tierCode = (string) ($features['tier_code'] ?? $row->slug);
            $planBySlug[strtolower((string) $row->slug)] = $planId;
            $planByName[strtolower((string) $row->name)] = $planId;
            $planPriceById[$planId] = (float) $row->price;
            $planIsActiveById[$planId] = (bool) $row->is_active;
            if ($row->is_active && ! isset($firstPlanByTier[$tierCode])) {
                $firstPlanByTier[$tierCode] = $planId;
            }
            $planCountSets[$planId] = [];
        }

        $tenants = DB::table('tenants')->select('id', 'client_tier')->get();
        $validTenantIds = $tenants->pluck('id')->map(fn ($id) => (int) $id)->flip();
        $tenantsWithAnySub = DB::table('tenant_subscriptions')
            ->distinct()
            ->pluck('tenant_id')
            ->map(fn ($id) => (int) $id)
            ->flip();
        $activeSubs = DB::table('tenant_subscriptions')
            ->whereIn('status', ['active', 'past_due'])
            ->orderByDesc('id')
            ->get();

        $subscribedTenantIds = [];
        $estimatedMrr = 0.0;

        foreach ($activeSubs as $sub) {
            $tenantId = (int) $sub->tenant_id;
            if (! isset($validTenantIds[$tenantId])) {
                continue;
            }

            $matchedPlanId = null;
            if (! empty($sub->plan_id) && isset($planCountSets[(int) $sub->plan_id])) {
                $matchedPlanId = (int) $sub->plan_id;
            } elseif (! empty($sub->plan_name)) {
                $key = strtolower((string) $sub->plan_name);
                $matchedPlanId = $planBySlug[$key] ?? $planByName[$key] ?? null;
            }

            if ($matchedPlanId === null) {
                continue;
            }

            $planCountSets[$matchedPlanId][$tenantId] = true;

            if ($planIsActiveById[$matchedPlanId] ?? false) {
                $subscribedTenantIds[$tenantId] = true;
                $subPrice = $sub->price !== null ? (float) $sub->price : ($planPriceById[$matchedPlanId] ?? 0.0);
                $cycle = strtolower((string) ($sub->billing_cycle ?? 'monthly'));
                $monthlyEquivalent = match ($cycle) {
                    'annual', 'yearly' => $subPrice / 12,
                    'quarterly' => $subPrice / 3,
                    default => $subPrice,
                };
                $estimatedMrr += $monthlyEquivalent;
            }
        }

        // Legacy fallback ONLY for tenants with zero tenant_subscriptions contract history
        foreach ($tenants as $tenant) {
            $tenantId = (int) $tenant->id;
            if (isset($tenantsWithAnySub[$tenantId]) || empty($tenant->client_tier)) {
                continue;
            }
            $matchedPlanId = $firstPlanByTier[$tenant->client_tier] ?? null;
            if ($matchedPlanId !== null && isset($planCountSets[$matchedPlanId])) {
                $planCountSets[$matchedPlanId][$tenantId] = true;
                if ($planIsActiveById[$matchedPlanId] ?? false) {
                    $subscribedTenantIds[$tenantId] = true;
                    $estimatedMrr += ($planPriceById[$matchedPlanId] ?? 0.0);
                }
            }
        }

        $totalSubscribers = count($subscribedTenantIds);

        $plans = $rows->map(function ($row) use ($planCountSets) {
            $features = json_decode((string) $row->features_json, true) ?: [];
            $tierCode = (string) ($features['tier_code'] ?? $row->slug);
            $activeTenants = count($planCountSets[(int) $row->id] ?? []);
            $priceMonthly = (float) $row->price;
            $priceAnnual = (float) ($features['price_annual'] ?? ($priceMonthly * 10));

            return [
                'id' => (int) $row->id,
                'uuid' => (string) $row->uuid,
                'slug' => (string) $row->slug,
                'tier_code' => $tierCode,
                'plan_type' => $row->plan_type ?? null,
                'grace_period_days' => (int) ($row->grace_period_days ?? 14),
                'name' => (string) $row->name,
                'priceMonthly' => $priceMonthly,
                'priceAnnual' => $priceAnnual,
                'currency' => (string) $row->currency,
                'popular' => (bool) ($features['popular'] ?? false),
                'is_active' => (bool) $row->is_active,
                'maxOutlets' => (int) $row->max_outlets,
                'maxRegisters' => (int) $row->max_registers,
                'maxStaff' => (int) $row->max_users,
                'modulesIncluded' => array_values($features['modules_included'] ?? []),
                'module_keys' => array_values($features['module_keys'] ?? []),
                'activeTenantsCount' => $activeTenants,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'data' => $plans,
            'currencies' => $this->availableCurrencies(),
            'available_modules' => $this->availablePlatformModules(),
            'summary' => [
                'total_plans' => $plans->count(),
                'active_plans' => $plans->where('is_active', true)->count(),
                'total_subscribers' => $totalSubscribers,
                'estimated_mrr' => round($estimatedMrr, 2),
                'estimated_arr' => round($estimatedMrr * 12, 2),
            ],
        ]);
    }

    protected function availableCurrencies(): array
    {
        try {
            $codes = DB::table('currency_exchange_rates')
                ->distinct()
                ->pluck('target_currency')
                ->map(fn ($c) => strtoupper((string) $c))
                ->filter()
                ->values()
                ->all();
            if (! empty($codes)) {
                return array_values(array_unique(array_merge(['USD'], $codes)));
            }
        } catch (\Throwable) {
            // Table may not exist in isolated test runs
        }

        return ['USD', 'KHR', 'EUR', 'SGD'];
    }

    protected function availablePlatformModules(): array
    {
        try {
            return DB::table('platform_modules')
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name', 'category', 'is_core'])
                ->map(fn ($m) => [
                    'module_key' => (string) $m->id,
                    'name' => (string) $m->name,
                    'category' => (string) $m->category,
                    'is_core' => (bool) $m->is_core,
                ])
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    protected function validateModuleKeysForPlanType(?string $planType, array $moduleKeys, bool $isActive = true): array
    {
        $normalized = array_values(array_unique(array_map('strval', $moduleKeys)));
        if ($planType !== 'module' || ! Schema::hasTable('platform_modules')) {
            return $normalized;
        }

        $activePaid = DB::table('platform_modules')
            ->where('is_active', true)
            ->where('is_core', false)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        if (empty($normalized)) {
            if ($isActive && ! empty($activePaid)) {
                throw ValidationException::withMessages([
                    'module_keys' => 'An active individual module plan must include at least one active paid business module.',
                ]);
            }

            return $normalized;
        }

        foreach ($normalized as $key) {
            if (! in_array($key, $activePaid, true)) {
                throw ValidationException::withMessages([
                    'module_keys' => "Module '{$key}' is not an active paid business module.",
                ]);
            }
        }

        return $normalized;
    }

    protected function syncPlanModulesPivot(int $planId, array $moduleKeys): void
    {
        if (! Schema::hasTable('subscription_plan_modules')) {
            return;
        }

        DB::table('subscription_plan_modules')->where('plan_id', $planId)->delete();
        if (! empty($moduleKeys)) {
            $rows = array_map(fn ($key) => [
                'plan_id' => $planId,
                'module_id' => (string) $key,
            ], array_values(array_unique($moduleKeys)));
            DB::table('subscription_plan_modules')->insert($rows);
        }
    }

    /**
     * List active subscription plans for authenticated Organization users.
     * GET /api/v1/tenants/subscription-plans
     */
    public function publicPlans(Request $request)
    {
        $query = DB::table('subscription_plans')
            ->where('is_active', true)
            ->orderBy('price', 'asc');
        $planType = $request->query('plan_type');
        if (in_array($planType, ['module', 'family'], true) && Schema::hasColumn('subscription_plans', 'plan_type')) {
            $query->where('plan_type', $planType);
        }
        $rows = $query->get();

        $plans = $rows->map(function ($row) {
            $features = json_decode((string) $row->features_json, true) ?: [];

            return [
                'id' => (int) $row->id,
                'uuid' => (string) $row->uuid,
                'slug' => (string) $row->slug,
                'tier_code' => (string) ($features['tier_code'] ?? $row->slug),
                'plan_type' => $row->plan_type ?? null,
                'grace_period_days' => (int) ($row->grace_period_days ?? 14),
                'name' => (string) $row->name,
                'priceMonthly' => (float) $row->price,
                'priceAnnual' => (float) ($features['price_annual'] ?? ((float) $row->price * 10)),
                'currency' => (string) $row->currency,
                'popular' => (bool) ($features['popular'] ?? false),
                'is_active' => true,
                'maxOutlets' => (int) $row->max_outlets,
                'maxRegisters' => (int) $row->max_registers,
                'maxStaff' => (int) $row->max_users,
                'modulesIncluded' => array_values($features['modules_included'] ?? []),
                'module_keys' => array_values($features['module_keys'] ?? []),
                'activeTenantsCount' => 0,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'data' => $plans,
        ]);
    }

    /**
     * Create a new subscription plan.
     * POST /api/v1/super-admin/subscription-plans
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'slug' => ['nullable', 'string', 'max:100'],
            'tier_code' => ['required', 'string', 'max:60'],
            'plan_type' => ['nullable', 'in:module,family'],
            'grace_period_days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'currency' => ['nullable', 'string', 'size:3'],
            'priceMonthly' => ['required', 'numeric', 'min:0'],
            'priceAnnual' => ['nullable', 'numeric', 'min:0'],
            'maxOutlets' => ['required', 'integer', 'min:1'],
            'maxRegisters' => ['required', 'integer', 'min:1'],
            'maxStaff' => ['required', 'integer', 'min:1'],
            'modulesIncluded' => ['nullable', 'array'],
            'module_keys' => ['nullable', 'array'],
            'module_keys.*' => ['string', 'exists:platform_modules,id'],
            'popular' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $baseSlug = Str::slug($validated['slug'] ?? $validated['name']);
        $slug = DB::table('subscription_plans')->where('slug', $baseSlug)->exists()
            ? $baseSlug.'-'.Str::lower(Str::random(4))
            : $baseSlug;

        $priceMonthly = (float) $validated['priceMonthly'];
        $priceAnnual = (float) ($validated['priceAnnual'] ?? ($priceMonthly * 10));
        $isActive = (bool) ($validated['is_active'] ?? true);
        $rawModuleKeys = $validated['module_keys'] ?? [];
        if (array_key_exists('plan_type', $validated)) {
            $planType = $validated['plan_type'];
        } elseif ($isActive && $priceMonthly > 0) {
            $planType = count($rawModuleKeys) === 1 ? 'module' : 'family';
        } else {
            $planType = null;
        }
        $moduleKeys = $this->validateModuleKeysForPlanType($planType, $rawModuleKeys, $isActive);

        $id = DB::transaction(function () use ($validated, $slug, $priceMonthly, $priceAnnual, $planType, $moduleKeys) {
            $planId = DB::table('subscription_plans')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'name' => $validated['name'],
                'slug' => $slug,
                'price' => $priceMonthly,
                'currency' => strtoupper($validated['currency'] ?? 'USD'),
                'billing_cycle' => 'monthly',
                'plan_type' => $planType,
                'grace_period_days' => $validated['grace_period_days'] ?? 14,
                'features_json' => json_encode([
                    'tier_code' => $validated['tier_code'],
                    'price_annual' => $priceAnnual,
                    'popular' => (bool) ($validated['popular'] ?? false),
                    'modules_included' => $validated['modulesIncluded'] ?? [],
                    'module_keys' => $moduleKeys,
                ]),
                'max_outlets' => $validated['maxOutlets'],
                'max_registers' => $validated['maxRegisters'],
                'max_users' => $validated['maxStaff'],
                'is_active' => (bool) ($validated['is_active'] ?? true),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (! empty($moduleKeys)) {
                $this->syncPlanModulesPivot($planId, $moduleKeys);
            }

            return $planId;
        });

        return response()->json([
            'success' => true,
            'message' => 'Subscription plan created successfully.',
            'data' => ['id' => $id, 'slug' => $slug],
        ], 201);
    }

    /**
     * Update an existing subscription plan by numeric ID or UUID.
     * PUT /api/v1/super-admin/subscription-plans/{id}
     */
    public function update(Request $request, string $id)
    {
        $plan = $this->findPlan($id);
        if (! $plan) {
            return response()->json(['success' => false, 'message' => 'Subscription plan not found.'], 404);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'tier_code' => ['sometimes', 'required', 'string', 'max:60'],
            'plan_type' => ['nullable', 'in:module,family'],
            'grace_period_days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'currency' => ['nullable', 'string', 'size:3'],
            'priceMonthly' => ['sometimes', 'required', 'numeric', 'min:0'],
            'priceAnnual' => ['nullable', 'numeric', 'min:0'],
            'maxOutlets' => ['sometimes', 'required', 'integer', 'min:1'],
            'maxRegisters' => ['sometimes', 'required', 'integer', 'min:1'],
            'maxStaff' => ['sometimes', 'required', 'integer', 'min:1'],
            'modulesIncluded' => ['nullable', 'array'],
            'module_keys' => ['nullable', 'array'],
            'module_keys.*' => ['string', 'exists:platform_modules,id'],
            'popular' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $features = json_decode((string) $plan->features_json, true) ?: [];
        if (array_key_exists('tier_code', $validated)) {
            $features['tier_code'] = $validated['tier_code'];
        }
        if (array_key_exists('priceAnnual', $validated)) {
            $features['price_annual'] = (float) $validated['priceAnnual'];
        }
        if (array_key_exists('popular', $validated)) {
            $features['popular'] = (bool) $validated['popular'];
        }
        if (array_key_exists('modulesIncluded', $validated)) {
            $features['modules_included'] = $validated['modulesIncluded'] ?? [];
        }
        $resolvedPlanType = array_key_exists('plan_type', $validated) ? $validated['plan_type'] : ($plan->plan_type ?? null);
        $resolvedIsActive = array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : (bool) $plan->is_active;
        $shouldSyncPivot = array_key_exists('module_keys', $validated);
        $effectiveModuleKeys = $shouldSyncPivot
            ? ($validated['module_keys'] ?? [])
            : array_values($features['module_keys'] ?? []);
        $moduleKeys = $this->validateModuleKeysForPlanType($resolvedPlanType, $effectiveModuleKeys, $resolvedIsActive);
        if ($shouldSyncPivot) {
            $features['module_keys'] = $moduleKeys;
        }

        DB::transaction(function () use ($plan, $validated, $resolvedPlanType, $features, $shouldSyncPivot, $moduleKeys) {
            if ($shouldSyncPivot) {
                $this->syncPlanModulesPivot((int) $plan->id, $moduleKeys);
            }

            DB::table('subscription_plans')->where('id', $plan->id)->update([
                'plan_type' => $resolvedPlanType,
                'grace_period_days' => array_key_exists('grace_period_days', $validated) ? ($validated['grace_period_days'] ?? 14) : (int) ($plan->grace_period_days ?? 14),
                'name' => $validated['name'] ?? $plan->name,
                'currency' => isset($validated['currency']) ? strtoupper($validated['currency']) : $plan->currency,
                'price' => $validated['priceMonthly'] ?? $plan->price,
                'max_outlets' => $validated['maxOutlets'] ?? $plan->max_outlets,
                'max_registers' => $validated['maxRegisters'] ?? $plan->max_registers,
                'max_users' => $validated['maxStaff'] ?? $plan->max_users,
                'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $plan->is_active,
                'features_json' => json_encode($features),
                'updated_at' => now(),
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Subscription plan updated successfully.',
        ]);
    }

    /**
     * Delete a subscription plan by numeric ID or UUID.
     * DELETE /api/v1/super-admin/subscription-plans/{id}
     */
    public function destroy(string $id)
    {
        $plan = $this->findPlan($id);
        if (! $plan) {
            return response()->json(['success' => false, 'message' => 'Subscription plan not found.'], 404);
        }

        DB::table('subscription_plans')->where('id', $plan->id)->delete();

        return response()->json([
            'success' => true,
            'message' => 'Subscription plan deleted successfully.',
        ]);
    }

    protected function findPlan(string $identifier): ?object
    {
        return DB::table('subscription_plans')
            ->where(fn ($q) => ctype_digit($identifier) ? $q->where('id', (int) $identifier) : $q->where('uuid', $identifier))
            ->first();
    }

    protected function ensureBaselinePlansSeeded(): void
    {
        if (DB::table('subscription_plans')->count() > 0) {
            return;
        }

        $now = now();
        $defaults = [
            [
                'name' => 'A-La-Carte Single Module',
                'slug' => 'modular',
                'price' => 19,
                'max_outlets' => 1,
                'max_registers' => 2,
                'max_users' => 10,
                'features_json' => json_encode([
                    'tier_code' => 'modular_single',
                    'price_annual' => 190,
                    'popular' => false,
                    'modules_included' => ['Select Any 1 Independent Module (POS, Inventory, HRM, CRM, or Finance)'],
                ]),
            ],
            [
                'name' => 'Starter Business',
                'slug' => 'starter',
                'price' => 29,
                'max_outlets' => 1,
                'max_registers' => 2,
                'max_users' => 5,
                'features_json' => json_encode([
                    'tier_code' => 'free_personal',
                    'price_annual' => 290,
                    'popular' => false,
                    'modules_included' => ['POS System', 'Basic Inventory'],
                ]),
            ],
            [
                'name' => 'Growth & Multi-Outlet',
                'slug' => 'growth',
                'price' => 79,
                'max_outlets' => 5,
                'max_registers' => 15,
                'max_users' => 25,
                'features_json' => json_encode([
                    'tier_code' => 'business_runner',
                    'price_annual' => 790,
                    'popular' => true,
                    'modules_included' => ['POS System', 'Advanced Inventory', 'Staff & HRM', 'Kitchen KDS', 'Customer CFD'],
                ]),
            ],
            [
                'name' => 'Enterprise Scale',
                'slug' => 'enterprise',
                'price' => 199,
                'max_outlets' => 50,
                'max_registers' => 200,
                'max_users' => 100,
                'features_json' => json_encode([
                    'tier_code' => 'enterprise_org',
                    'price_annual' => 1990,
                    'popular' => false,
                    'modules_included' => ['POS System', 'All 8 Ecosystem Services', 'Custom Domain', 'Dedicated Database', '24/7 SLA Support'],
                ]),
            ],
        ];

        foreach ($defaults as $d) {
            DB::table('subscription_plans')->insert(array_merge($d, [
                'uuid' => (string) Str::uuid(),
                'currency' => 'USD',
                'billing_cycle' => 'monthly',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]));
        }
    }
}
