<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\AddonCheckoutRequest;
use App\Http\Requests\Billing\StoreSubscriptionAddonRequest;
use App\Models\Billing\PaymentProviderAccount;
use App\Models\Billing\SubscriptionAddon;
use App\Models\Billing\TenantSubscriptionAddon;
use App\Models\Organization\Tenant;
use App\Services\Billing\SubscriptionAddonService;
use App\Services\ModuleEntitlementService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SubscriptionAddonController extends Controller
{
    public function __construct(
        protected SubscriptionAddonService $addonService
    ) {}

    /**
     * GET /api/v1/billing/addons
     */
    public function listAvailableAddons(): JsonResponse
    {
        if (! Schema::hasTable('subscription_addons')) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $addons = SubscriptionAddon::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        return response()->json(['success' => true, 'data' => $addons]);
    }

    /**
     * GET /api/v1/billing/addons/active
     */
    public function listActiveTenantAddons(Request $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        if (! Schema::hasTable('tenant_subscription_addons')) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $addons = TenantSubscriptionAddon::query()
            ->with('addon')
            ->where('tenant_id', (int) $tenantId)
            ->whereIn('status', ['active', 'pending'])
            ->orderByDesc('id')
            ->get();

        return response()->json(['success' => true, 'data' => $addons]);
    }

    /**
     * POST /api/v1/billing/addons/preview
     */
    public function preview(AddonCheckoutRequest $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $tenant = Tenant::find((int) $tenantId);
        if (! $tenant) {
            return response()->json(['success' => false, 'message' => 'Organization not found.'], 404);
        }

        try {
            $preview = $this->addonService->previewAddons($tenant, $request->validated()['items']);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'data' => $preview]);
    }

    /**
     * POST /api/v1/billing/addons/checkout
     */
    public function checkout(AddonCheckoutRequest $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $validated = $request->validated();
        $tenant = Tenant::find((int) $tenantId);
        $provider = PaymentProviderAccount::where('id', (int) $validated['provider_account_id'])
            ->where('is_active', true)
            ->first();

        if (! $tenant || ! $provider) {
            return response()->json(['success' => false, 'message' => 'Organization or payment provider not found.'], 404);
        }

        try {
            $result = $this->addonService->checkoutAddons(
                tenant: $tenant,
                items: $validated['items'],
                providerAccount: $provider,
                actorId: $request->user()?->id,
                ip: $request->ip()
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Add-on checkout initiated. Complete payment to activate your extra resources.',
            'data' => $result,
        ], 201);
    }

    /**
     * POST /api/v1/billing/addons/{uuid}/cancel
     */
    public function cancel(Request $request, string $uuid): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $tenant = Tenant::find((int) $tenantId);
        if (! $tenant) {
            return response()->json(['success' => false, 'message' => 'Organization not found.'], 404);
        }

        try {
            $addon = $this->addonService->cancelAddon($tenant, $uuid, $request->user()?->id);
        } catch (ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 404);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Add-on scheduled for cancellation at end of billing period.',
            'data' => $addon,
        ]);
    }

    /**
     * GET /api/v1/billing/usage
     */
    public function usage(Request $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request);
        if (! $tenantId) {
            return response()->json(['success' => false, 'message' => 'Tenant context is required.'], 422);
        }

        $now = now()->utc();
        $tenant = Tenant::find((int) $tenantId);
        $outletsUsed = Schema::hasTable('outlets')
            ? (int) DB::table('outlets')->where('tenant_id', (int) $tenantId)->count()
            : 0;
        $staffUsed = Schema::hasTable('tenant_users')
            ? (int) DB::table('tenant_users')->where('tenant_id', (int) $tenantId)->where('status', 'active')->count()
            : 0;
        $registersUsed = Schema::hasTable('outlets') && Schema::hasColumn('outlets', 'registers_count')
            ? (int) DB::table('outlets')->where('tenant_id', (int) $tenantId)->sum('registers_count')
            : 0;

        $activeSubs = DB::table('tenant_subscriptions')
            ->where('tenant_id', (int) $tenantId)
            ->whereIn('status', ['active', 'past_due'])
            ->get();
        $eligibleSubs = $activeSubs->filter(fn ($s) => ModuleEntitlementService::isPaidSubscriptionEligible($s, $now));
        $eligibleIds = $eligibleSubs->pluck('id')->map(fn ($id) => (int) $id)->all();

        $bonuses = $this->addonService->getActiveAddonBonuses((int) $tenantId, $eligibleIds, $now);

        $maxOutlets = (int) ($tenant?->max_outlets ?? 1);
        $maxStaff = (int) ($tenant?->max_users ?? 2);
        $maxRegisters = (int) ($tenant?->max_registers ?? 0);

        return response()->json([
            'success' => true,
            'data' => [
                'outlets_used' => $outletsUsed,
                'base_outlets' => max(0, $maxOutlets - $bonuses['outlet']),
                'addon_outlets' => $bonuses['outlet'],
                'max_outlets' => $maxOutlets,
                'staff_used' => $staffUsed,
                'base_staff' => max(0, $maxStaff - $bonuses['staff']),
                'addon_staff' => $bonuses['staff'],
                'max_staff' => $maxStaff,
                'registers_used' => $registersUsed,
                'base_registers' => max(0, $maxRegisters - $bonuses['register']),
                'addon_registers' => $bonuses['register'],
                'max_registers' => $maxRegisters,
                'enabled_modules_count' => count(app(ModuleEntitlementService::class)->getEnabledModulesForTenant((int) $tenantId)),
            ],
        ]);
    }

    /**
     * GET /api/v1/super-admin/billing/addons
     */
    public function superAdminIndex(): JsonResponse
    {
        if (! Schema::hasTable('subscription_addons')) {
            return response()->json(['success' => true, 'data' => []]);
        }

        return response()->json([
            'success' => true,
            'data' => SubscriptionAddon::query()->orderBy('id')->get(),
        ]);
    }

    /**
     * POST /api/v1/super-admin/billing/addons
     */
    public function superAdminStore(StoreSubscriptionAddonRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $addon = SubscriptionAddon::create([
            'uuid' => (string) Str::uuid(),
            'name' => $validated['name'],
            'code' => strtolower($validated['code']),
            'resource_type' => $validated['resource_type'],
            'units_per_quantity' => (int) ($validated['units_per_quantity'] ?? 1),
            'monthly_price' => $validated['monthly_price'],
            'annual_price' => $validated['annual_price'],
            'currency' => strtoupper((string) ($validated['currency'] ?? 'USD')),
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Subscription add-on created.',
            'data' => $addon,
        ], 201);
    }

    /**
     * PUT /api/v1/super-admin/billing/addons/{uuid}
     */
    public function superAdminUpdate(StoreSubscriptionAddonRequest $request, string $uuid): JsonResponse
    {
        $addon = SubscriptionAddon::where('uuid', $uuid)->first();
        if (! $addon) {
            return response()->json(['success' => false, 'message' => 'Add-on not found.'], 404);
        }

        $validated = $request->validated();
        $addon->update([
            'name' => $validated['name'],
            'code' => strtolower($validated['code']),
            'resource_type' => $validated['resource_type'],
            'units_per_quantity' => (int) ($validated['units_per_quantity'] ?? $addon->units_per_quantity),
            'monthly_price' => $validated['monthly_price'],
            'annual_price' => $validated['annual_price'],
            'currency' => strtoupper((string) ($validated['currency'] ?? $addon->currency)),
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $addon->is_active,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Subscription add-on updated.',
            'data' => $addon->fresh(),
        ]);
    }

    /**
     * PATCH /api/v1/super-admin/billing/addons/{uuid}/status
     */
    public function superAdminToggleStatus(Request $request, string $uuid): JsonResponse
    {
        $addon = SubscriptionAddon::where('uuid', $uuid)->first();
        if (! $addon) {
            return response()->json(['success' => false, 'message' => 'Add-on not found.'], 404);
        }

        $isActive = $request->has('is_active') ? (bool) $request->boolean('is_active') : ! $addon->is_active;
        $addon->update(['is_active' => $isActive]);

        return response()->json([
            'success' => true,
            'message' => $isActive ? 'Add-on activated.' : 'Add-on deactivated.',
            'data' => $addon->fresh(),
        ]);
    }
}
