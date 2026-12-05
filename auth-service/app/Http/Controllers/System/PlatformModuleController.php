<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Security\AuditLogController;
use App\Http\Requests\Platform\StorePlatformModuleRequest;
use App\Http\Requests\Platform\UpdatePlatformModuleRequest;
use App\Jobs\SendPlatformAlertNotificationJob;
use App\Services\ImageService;
use App\Services\ModuleDependencyRegistryService;
use App\Services\ModuleEntitlementService;
use App\Services\UserAuthorizationService;
use App\Support\SchemaGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * [BD-0076] Global Platform Microservice Modules & Features Controller
 *
 * @ticket BD-0076
 *
 * @component auth-service
 *
 * @file codebridge-services/auth-service/app/Http/Controllers/Api/V1/PlatformModuleController.php
 *
 * @related-model DB table platform_modules, App\Models\Organization\Tenant
 *
 * @entry-point PlatformModuleController::index(), updateModuleStatus()
 *
 * @routes
 *  - GET /api/v1/platform-modules
 *  - PUT /api/v1/platform-modules/{id}
 *
 * @date-time 2026-10-23T15:40:00+07:00
 *
 * Process Capabilities:
 * Step 1 (Superadmin Authorization): Requires superadmin platform credentials to configure system modules.
 * Step 2 (Module Registry Listing): Returns all platform modules (KDS, Tables, Loyalty, Multi-currency, Store Credit).
 * Step 3 (Feature Flag Definition): Defines availability flags, beta release toggles, and minimum service version requirements.
 * Step 4 (Dependency Validation): Verifies required base services before enabling advanced platform add-ons.
 * Step 5 (Global Catalog Distribution): Synchronizes enabled module registry with downstream microservices.
 */
class PlatformModuleController extends Controller
{
    /**
     * List all platform modules.
     * GET /api/v1/platform-modules
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $isSuperAdmin = UserAuthorizationService::hasPlatformSuperAdminRole($user);
        $showAll = $request->boolean('all', $isSuperAdmin);

        $query = DB::table('platform_modules');

        if (! $showAll) {
            $query->where('is_active', true);
        }

        if ($request->filled('category')) {
            $query->where('category', $request->query('category'));
        }

        if ($request->filled('search')) {
            $escaped = SchemaGuard::escapeLike(trim((string) $request->query('search')));
            $search = '%'.$escaped.'%';
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', $search)
                    ->orWhere('description', 'like', $search)
                    ->orWhere('id', 'like', $search);
            });
        }

        $modules = $query->orderBy('sort_order', 'asc')->orderBy('name', 'asc')->limit(100)->get();

        // Calculate tenant adoption counts if Super Admin
        if ($isSuperAdmin) {
            $tenants = DB::table('tenants')->select('enabled_modules')->get();
            $modules = $modules->map(function ($mod) use ($tenants) {
                $modObj = (array) $mod;
                $modId = $modObj['id'];
                $count = 0;
                foreach ($tenants as $t) {
                    $raw = $t->enabled_modules;
                    if (is_string($raw)) {
                        $raw = json_decode($raw, true);
                    }
                    if (is_array($raw)) {
                        if (in_array($modId, $raw) || in_array(str_replace('-management', '', $modId), $raw) || in_array(str_replace('-suite', '', $modId), $raw)) {
                            $count++;
                        }
                    }
                }
                $modObj['adoption_count'] = $count;

                return $modObj;
            });
        }

        return response()->json([
            'success' => true,
            'data' => $modules,
        ]);
    }

    /**
     * Show a specific module.
     * GET /api/v1/platform-modules/{id}
     */
    public function show($id)
    {
        $module = DB::table('platform_modules')->where('id', $id)->first();

        if (! $module) {
            return response()->json([
                'success' => false,
                'message' => 'Module not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $module,
        ]);
    }

    /**
     * Register a new platform module.
     * POST /api/v1/super-admin/platform-modules
     */
    public function store(StorePlatformModuleRequest $request)
    {
        $validated = $request->validated();

        $id = ! empty($validated['id']) ? Str::slug($validated['id']) : Str::slug($validated['name']);

        // Ensure ID is unique
        if (DB::table('platform_modules')->where('id', $id)->exists()) {
            return response()->json([
                'success' => false,
                'message' => "Module with slug '{$id}' already exists. Please choose a different identifier.",
            ], 422);
        }

        $monogram = ! empty($validated['monogram'])
            ? strtoupper($validated['monogram'])
            : strtoupper(substr(preg_replace('/[^a-zA-Z]/', '', $validated['name']), 0, 3));

        $logoUrl = $validated['logo_url'] ?? null;
        if ($logoUrl !== null && ! ImageService::isSafeImageUrlOrDataUri($logoUrl)) {
            return response()->json([
                'success' => false,
                'message' => 'Unsupported or unsafe module logo URL format.',
            ], 422);
        }

        if ($request->hasFile('logo')) {
            try {
                /** @var ImageService $imageService */
                $imageService = app(ImageService::class);
                $logoUrl = $imageService->storeLogo($request->file('logo'), 'mod_'.$id);
            } catch (\InvalidArgumentException $e) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            } catch (\Throwable $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to process uploaded module logo.',
                ], 500);
            }
        } elseif ($request->filled('logo_data') && stripos((string) $request->logo_data, 'data:') === 0) {
            try {
                /** @var ImageService $imageService */
                $imageService = app(ImageService::class);
                $logoUrl = $imageService->storeLogo($request->logo_data, 'mod_'.$id);
            } catch (\InvalidArgumentException $e) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            } catch (\Throwable $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to process module logo data.',
                ], 422);
            }
        }

        $requiredServices = $validated['required_services'] ?? ['auth-service'];
        $prerequisites = $validated['prerequisites'] ?? [];
        $depErrors = app(ModuleDependencyRegistryService::class)->validateDependencies($id, $requiredServices, $prerequisites);
        if ($depErrors !== []) {
            return response()->json([
                'success' => false,
                'code' => 'VALIDATION_ERROR',
                'message' => $depErrors[0],
                'errors' => ['dependencies' => $depErrors],
            ], 422);
        }

        $record = [
            'id' => $id,
            'name' => $validated['name'],
            'monogram' => $monogram ?: 'MOD',
            'category' => $validated['category'],
            'description' => $validated['description'],
            'icon' => $validated['icon'] ?? 'Store',
            'logo_url' => $logoUrl,
            'href' => $validated['href'],
            'bg_pill' => $validated['bg_pill'] ?? 'bg-brand-subtle text-brand',
            'card_bg' => $validated['card_bg'] ?? 'bg-blue-50/70 border-blue-200/90 hover:border-blue-400',
            'is_core' => (bool) ($validated['is_core'] ?? false),
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if (SchemaGuard::hasColumn('platform_modules', 'required_services')) {
            $record['required_services'] = json_encode(array_values($requiredServices));
        }
        if (SchemaGuard::hasColumn('platform_modules', 'prerequisites')) {
            $record['prerequisites'] = json_encode(array_values($prerequisites));
        }

        DB::table('platform_modules')->insert($record);

        $authUser = $request->user();
        if ($authUser && class_exists(AuditLogController::class)) {
            AuditLogController::log(
                $authUser->id,
                $authUser->name,
                'create_platform_module',
                'platform_modules',
                $request->ip(),
                ['module_id' => $id, 'name' => $record['name']]
            );
        }

        return response()->json([
            'success' => true,
            'message' => "Successfully registered module '{$record['name']}'.",
            'data' => $record,
        ], 201);
    }

    /**
     * Update an existing platform module.
     * PUT /api/v1/super-admin/platform-modules/{id}
     */
    public function update(UpdatePlatformModuleRequest $request, $id)
    {
        $module = DB::table('platform_modules')->where('id', $id)->first();
        if (! $module) {
            return response()->json([
                'success' => false,
                'message' => 'Module not found to update.',
            ], 404);
        }

        $validated = $request->validated();

        $updates = [];
        foreach ($validated as $key => $val) {
            if ($val !== null && $key !== 'logo' && $key !== 'logo_data') {
                $updates[$key] = $val;
            }
        }

        if (array_key_exists('required_services', $updates) || array_key_exists('prerequisites', $updates)) {
            $candidateServices = $updates['required_services']
                ?? (is_string($module->required_services ?? null) ? json_decode($module->required_services, true) : ($module->required_services ?? ['auth-service']));
            $candidatePrereqs = $updates['prerequisites']
                ?? (is_string($module->prerequisites ?? null) ? json_decode($module->prerequisites, true) : ($module->prerequisites ?? []));

            $depErrors = app(ModuleDependencyRegistryService::class)->validateDependencies(
                (string) $id,
                is_array($candidateServices) ? $candidateServices : ['auth-service'],
                is_array($candidatePrereqs) ? $candidatePrereqs : []
            );
            if ($depErrors !== []) {
                return response()->json([
                    'success' => false,
                    'code' => 'VALIDATION_ERROR',
                    'message' => $depErrors[0],
                    'errors' => ['dependencies' => $depErrors],
                ], 422);
            }
            if (array_key_exists('required_services', $updates)) {
                $updates['required_services'] = json_encode(array_values($updates['required_services']));
            }
            if (array_key_exists('prerequisites', $updates)) {
                $updates['prerequisites'] = json_encode(array_values($updates['prerequisites']));
            }
        }

        if ($request->hasFile('logo')) {
            try {
                /** @var ImageService $imageService */
                $imageService = app(ImageService::class);
                $updates['logo_url'] = $imageService->storeLogo($request->file('logo'), 'mod_'.$id, $module->logo_url ?? null);
            } catch (\InvalidArgumentException $e) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            } catch (\Throwable $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to process uploaded module logo.',
                ], 500);
            }
        } elseif ($request->filled('logo_data') && stripos((string) $request->logo_data, 'data:') === 0) {
            try {
                /** @var ImageService $imageService */
                $imageService = app(ImageService::class);
                $updates['logo_url'] = $imageService->storeLogo($request->logo_data, 'mod_'.$id, $module->logo_url ?? null);
            } catch (\InvalidArgumentException $e) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            } catch (\Throwable $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to process module logo data.',
                ], 422);
            }
        } elseif ($request->has('logo_url')) {
            $candidateLogoUrl = $request->input('logo_url');
            if ($candidateLogoUrl !== null && ! ImageService::isSafeImageUrlOrDataUri((string) $candidateLogoUrl)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unsupported or unsafe module logo URL format.',
                ], 422);
            }
            $updates['logo_url'] = $candidateLogoUrl;
        }

        $updates['updated_at'] = now();

        $authUser = $request->user();
        $isGlobalStatusChanged = array_key_exists('is_active', $updates)
            && (bool) $updates['is_active'] !== (bool) $module->is_active;

        DB::transaction(function () use ($id, $updates, $module, $authUser, $request, $isGlobalStatusChanged) {
            DB::table('platform_modules')->where('id', $id)->update($updates);

            if ($authUser && class_exists(AuditLogController::class)) {
                $action = $isGlobalStatusChanged ? 'module.global_status_changed' : 'update_platform_module';
                $payload = $isGlobalStatusChanged
                    ? [
                        'module' => $id,
                        'module_id' => $id,
                        'old_value' => ['is_globally_enabled' => (bool) $module->is_active],
                        'new_value' => ['is_globally_enabled' => (bool) $updates['is_active']],
                        'reason' => $request->input('reason'),
                        'request_id' => $request->attributes->get('request_id'),
                        'trace_id' => $request->attributes->get('trace_id'),
                        'updates' => $updates,
                    ]
                    : [
                        'module_id' => $id,
                        'request_id' => $request->attributes->get('request_id'),
                        'trace_id' => $request->attributes->get('trace_id'),
                        'updates' => $updates,
                    ];

                AuditLogController::log(
                    $authUser->id,
                    $authUser->name,
                    $action,
                    'platform_modules',
                    $request->ip(),
                    $payload
                );
            }
        });

        app(ModuleEntitlementService::class)->invalidateGlobalCache();
        $updatedModule = DB::table('platform_modules')->where('id', $id)->first();

        if ($isGlobalStatusChanged) {
            $newState = (bool) $updates['is_active'] ? 'ENABLED' : 'DISABLED (Kill-Switch Active)';
            $actor = $authUser?->email ?? $authUser?->name ?? 'super_admin';
            $reason = $request->input('reason');
            $message = "<b>[Platform Module Global Status Changed]</b>\n"
                ."Module: <code>{$id}</code>\n"
                ."Status: <b>{$newState}</b>\n"
                ."Actor: <code>{$actor}</code>\n"
                .($reason ? "Reason: {$reason}\n" : '')
                .'Request ID: <code>'.($request->attributes->get('request_id') ?? 'n/a').'</code>';

            try {
                SendPlatformAlertNotificationJob::dispatch(
                    'module.global_status_changed',
                    'Platform Module Global Status Changed',
                    $message,
                    null,
                    [
                        'event' => 'module.global_status_changed',
                        'module' => $id,
                        'is_globally_enabled' => (bool) $updates['is_active'],
                        'request_id' => $request->attributes->get('request_id'),
                        'trace_id' => $request->attributes->get('trace_id'),
                    ]
                );
            } catch (\Throwable $e) {
                Log::error('Failed to queue module.global_status_changed alert notification', [
                    'module_id' => $id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => "Module '{$updatedModule->name}' updated successfully.",
            'data' => $updatedModule,
        ]);
    }

    /**
     * Delete/archive a platform module.
     * DELETE /api/v1/super-admin/platform-modules/{id}
     */
    public function destroy(Request $request, $id)
    {
        $module = DB::table('platform_modules')->where('id', $id)->first();
        if (! $module) {
            return response()->json([
                'success' => false,
                'message' => 'Module not found.',
            ], 404);
        }

        if ($module->is_core) {
            return response()->json([
                'success' => false,
                'message' => "Core system module '{$module->name}' cannot be deleted.",
            ], 403);
        }

        DB::table('platform_modules')->where('id', $id)->delete();
        app(ModuleEntitlementService::class)->invalidateGlobalCache();
        app(ModuleEntitlementService::class)->invalidateGlobalCache();

        $authUser = $request->user();
        if ($authUser && class_exists(AuditLogController::class)) {
            AuditLogController::log(
                $authUser->id,
                $authUser->name,
                'delete_platform_module',
                'platform_modules',
                $request->ip(),
                ['module_id' => $id, 'name' => $module->name]
            );
        }

        return response()->json([
            'success' => true,
            'message' => "Module '{$module->name}' deleted successfully.",
        ]);
    }

    /**
     * Cross-service module diagnostics and dependency registry status.
     * GET /api/v1/super-admin/platform-modules/{slug}/diagnostics
     */
    public function diagnostics(Request $request, string $slug, ModuleDependencyRegistryService $registry)
    {
        $diagnostics = $registry->collectDiagnostics($slug, $request->boolean('fresh', false));
        if ($diagnostics === null) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'code' => 'NOT_FOUND',
                'message' => 'Module not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'status' => 'success',
            'data' => $diagnostics,
        ]);
    }
}
