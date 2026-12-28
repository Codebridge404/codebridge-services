<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-27
 * Task: Platform Operator Control Plane & Internal Staff RBAC
 */

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Security\AuditLogController;
use App\Models\Billing\PlatformPromoCode;
use App\Services\UserAuthorizationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PlatformPromoCodeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        if (! UserAuthorizationService::hasPlatformPermission($request->user(), 'platform.promos.manage')) {
            return response()->json(['success' => false, 'code' => 'FORBIDDEN', 'message' => 'Platform promo management authorization required.'], 403);
        }

        $query = PlatformPromoCode::query()->orderByDesc('id');

        if ($request->filled('is_active')) {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        if ($request->filled('q')) {
            $q = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $request->input('q')));
            $query->where(function ($builder) use ($q) {
                $builder->where('code', 'like', "%{$q}%")
                    ->orWhere('name', 'like', "%{$q}%");
            });
        }

        $promos = $query->paginate((int) min(100, max(1, (int) $request->input('per_page', 25))));

        return response()->json([
            'success' => true,
            'data' => $promos->items(),
            'meta' => [
                'current_page' => $promos->currentPage(),
                'total' => $promos->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();
        if (! UserAuthorizationService::hasPlatformPermission($actor, 'platform.promos.manage')) {
            return response()->json(['success' => false, 'code' => 'FORBIDDEN', 'message' => 'Platform promo management authorization required.'], 403);
        }

        if (is_string($request->input('code'))) {
            $request->merge(['code' => strtoupper(trim($request->input('code')))]);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9_-]+$/', Rule::unique('platform_promo_codes', 'code')],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'discount_type' => ['required', 'in:percentage,fixed'],
            'discount_value' => ['required', 'numeric', 'min:0.01'],
            'currency' => ['nullable', 'string', 'size:3'],
            'eligible_plan_ids' => ['nullable', 'array'],
            'eligible_plan_ids.*' => ['integer'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'max_total_uses' => ['nullable', 'integer', 'min:1'],
            'max_uses_per_tenant' => ['nullable', 'integer', 'min:1'],
            'applies_to_renewals' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $this->validateDates($validated['starts_at'] ?? null, $validated['expires_at'] ?? null);
        $this->validateCodeUniqueness($validated['code']);

        if ($validated['discount_type'] === 'percentage' && (float) $validated['discount_value'] > 100) {
            return response()->json(['success' => false, 'message' => 'Percentage discount cannot exceed 100%.'], 422);
        }

        $promo = PlatformPromoCode::create([
            'code' => strtoupper(trim($validated['code'])),
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'discount_type' => $validated['discount_type'],
            'discount_value' => round((float) $validated['discount_value'], 2),
            'currency' => strtoupper((string) ($validated['currency'] ?? 'USD')),
            'eligible_plan_ids' => $validated['eligible_plan_ids'] ?? null,
            'starts_at' => $validated['starts_at'] ?? null,
            'expires_at' => $validated['expires_at'] ?? null,
            'max_total_uses' => $validated['max_total_uses'] ?? null,
            'max_uses_per_tenant' => (int) ($validated['max_uses_per_tenant'] ?? 1),
            'applies_to_renewals' => (bool) ($validated['applies_to_renewals'] ?? false),
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'created_by' => $actor?->id,
        ]);

        $this->audit($request, $actor, 'billing.promo_created', ['promo_uuid' => $promo->uuid, 'code' => $promo->code]);

        return response()->json(['success' => true, 'data' => $promo], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        if (! UserAuthorizationService::hasPlatformPermission($request->user(), 'platform.promos.manage')) {
            return response()->json(['success' => false, 'code' => 'FORBIDDEN', 'message' => 'Platform promo management authorization required.'], 403);
        }

        $promo = $this->findPromo($id);
        if (! $promo) {
            return response()->json(['success' => false, 'message' => 'Promo code not found.'], 404);
        }

        return response()->json(['success' => true, 'data' => $promo]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $actor = $request->user();
        if (! UserAuthorizationService::hasPlatformPermission($actor, 'platform.promos.manage')) {
            return response()->json(['success' => false, 'code' => 'FORBIDDEN', 'message' => 'Platform promo management authorization required.'], 403);
        }

        $promo = $this->findPromo($id);
        if (! $promo) {
            return response()->json(['success' => false, 'message' => 'Promo code not found.'], 404);
        }

        if (is_string($request->input('code'))) {
            $request->merge(['code' => strtoupper(trim($request->input('code')))]);
        }

        $validated = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9_-]+$/', Rule::unique('platform_promo_codes', 'code')->ignore($promo->id)],
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'discount_type' => ['sometimes', 'required', 'in:percentage,fixed'],
            'discount_value' => ['sometimes', 'required', 'numeric', 'min:0.01'],
            'currency' => ['nullable', 'string', 'size:3'],
            'eligible_plan_ids' => ['nullable', 'array'],
            'eligible_plan_ids.*' => ['integer'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'max_total_uses' => ['nullable', 'integer', 'min:1'],
            'max_uses_per_tenant' => ['nullable', 'integer', 'min:1'],
            'applies_to_renewals' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $effectiveType = $validated['discount_type'] ?? $promo->discount_type;
        $effectiveVal = array_key_exists('discount_value', $validated) ? (float) $validated['discount_value'] : (float) $promo->discount_value;
        if ($effectiveType === 'percentage' && $effectiveVal > 100) {
            return response()->json(['success' => false, 'message' => 'Percentage discount cannot exceed 100%.'], 422);
        }

        if (isset($validated['code'])) {
            $validated['code'] = strtoupper(trim($validated['code']));
            $this->validateCodeUniqueness($validated['code'], (int) $promo->id);
        }
        if (isset($validated['currency'])) {
            $validated['currency'] = strtoupper($validated['currency']);
        }

        $effectiveDates = array_replace($promo->only(['starts_at', 'expires_at']), $validated);
        $this->validateDates($effectiveDates['starts_at'], $effectiveDates['expires_at']);
        if (isset($validated['discount_value'])) {
            $validated['discount_value'] = round((float) $validated['discount_value'], 2);
        }

        $promo->update($validated);
        $this->audit($request, $actor, 'billing.promo_updated', ['promo_uuid' => $promo->uuid, 'code' => $promo->code]);

        return response()->json(['success' => true, 'data' => $promo->fresh()]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $actor = $request->user();
        if (! UserAuthorizationService::hasPlatformPermission($actor, 'platform.promos.manage')) {
            return response()->json(['success' => false, 'code' => 'FORBIDDEN', 'message' => 'Platform promo management authorization required.'], 403);
        }

        $promo = $this->findPromo($id);
        if (! $promo) {
            return response()->json(['success' => false, 'message' => 'Promo code not found.'], 404);
        }

        $promoCode = $promo->code;
        $promoUuid = $promo->uuid;
        $promo->delete();

        $this->audit($request, $actor, 'billing.promo_deleted', ['promo_uuid' => $promoUuid, 'code' => $promoCode]);

        return response()->json(['success' => true, 'message' => 'Promo code deleted.']);
    }

    private function findPromo(string $id): ?PlatformPromoCode
    {
        return is_numeric($id)
            ? PlatformPromoCode::where('id', (int) $id)->first()
            : PlatformPromoCode::where('uuid', $id)->first();
    }

    private function audit(Request $request, $actor, string $action, array $details): void
    {
        if ($actor && class_exists(AuditLogController::class)) {
            AuditLogController::log(
                $actor->id,
                $actor->name ?? $actor->email ?? 'super_admin',
                $action,
                'billing',
                $request->ip(),
                $details
            );
        }
    }

    private function validateCodeUniqueness(string $code, ?int $except = null): void
    {
        if (PlatformPromoCode::query()->whereRaw('UPPER(code) = ?', [$code])
            ->when($except !== null, fn ($query) => $query->where('id', '!=', $except))->exists()) {
            throw ValidationException::withMessages(['code' => 'This promo code is already in use.']);
        }
    }

    private function validateDates(mixed $start, mixed $end): void
    {
        if ($start !== null && $end !== null && Carbon::parse($end)->lte(Carbon::parse($start))) {
            throw ValidationException::withMessages(['expires_at' => 'The expiration date must follow the start date.']);
        }
    }
}
