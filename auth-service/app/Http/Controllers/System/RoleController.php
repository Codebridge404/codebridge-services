<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Http\Requests\Role\StoreRoleRequest;
use App\Http\Requests\Role\UpdateRoleRequest;
use App\Http\Resources\Role\RoleResource;
use App\Models\System\Role;
use App\Services\UserAuthorizationService;
use App\Support\SchemaGuard;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * [BD-0005] Dynamic RBAC Roles & Granular Permissions Controller.
 *
 * @ticket BD-0005
 *
 * @component auth-service
 *
 * @file codebridge-services/auth-service/app/Http/Controllers/Api/V1/RoleController.php
 *
 * @related-model App\Models\System\Role, App\Models\System\Permission, App\Models\System\UserRole
 *
 * @entry-point GET /api/v1/roles, POST /api/v1/roles, PUT /api/v1/roles/{id}
 *
 * @date-time 2026-10-23T15:40:00+07:00
 *
 * Process Capabilities:
 * 1. Manages system default and custom tenant roles.
 * 2. Maps granular permission bits to roles via role_permissions pivot.
 * 3. Prevents modification or deletion of core system immutable roles.
 */
class RoleController extends Controller
{
    /**
     * List all dynamic roles with permission counts and pivot assignments.
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', Role::class);

        $currentUser = $request->user();
        $query = DB::table('roles');

        if (! UserAuthorizationService::hasPlatformSuperAdminRole($currentUser)) {
            $this->scopeRoles($query, $currentUser->tenant_id);
        }

        $roles = $query->orderBy('is_system', 'desc')
            ->orderBy('name', 'asc')
            ->get();

        $permissions = DB::table('role_permissions')
            ->whereIn('role_id', $roles->pluck('id'))
            ->get(['role_id', 'permission_id'])->groupBy('role_id');

        foreach ($roles as $role) {
            $role->is_system = (bool) $role->is_system;
            $role->permission_ids = $permissions->get($role->id, collect())->pluck('permission_id')->all();
            $role->permissions_count = count($role->permission_ids);
        }

        return response()->json([
            'success' => true,
            'data' => RoleResource::collection($roles),
        ]);
    }

    private function scopeRoles(Builder $query, ?int $tenantId): void
    {
        abort_unless($tenantId !== null && $tenantId > 0, 403);
        $query->where(fn ($q) => $q->where('is_system', true)
            ->orWhere('tenant_id', $tenantId)->orWhere('company_id', $tenantId));
        // Both the canonical owner and the legacy alias must agree when populated.
        foreach (['tenant_id', 'company_id'] as $column) {
            $query->where(fn ($q) => $q->whereNull($column)->orWhere($column, $tenantId));
        }
    }

    public function store(StoreRoleRequest $request)
    {
        $this->authorize('create', Role::class);

        $currentUser = $request->user();
        $isSuperAdmin = UserAuthorizationService::hasPlatformSuperAdminRole($currentUser);
        $slug = Str::slug($request->name, '_');

        if ($slug === 'super_admin' && ! $isSuperAdmin) {
            return response()->json([
                'success' => false,
                'message' => 'Only a super administrator may create or reserve the super_admin role.',
            ], 403);
        }

        // Ensure unique slug
        $existing = DB::table('roles')->where('slug', $slug)->first();
        if ($existing) {
            $slug .= '_'.substr(md5(microtime()), 0, 4);
        }

        $companyId = $isSuperAdmin
            ? ($request->company_id ?? $currentUser->tenant_id)
            : ($currentUser?->tenant_id ?? null);
        $parentRole = $request->parent_role ?? 'employee';

        $insertData = [
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $companyId,
            'company_id' => $companyId,
            'name' => $request->name,
            'slug' => $slug,
            'description' => $request->description,
            'is_system' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if (SchemaGuard::hasColumn('roles', 'parent_role')) {
            $insertData['parent_role'] = $parentRole;
        }

        $permissionIds = $this->assignablePermissions($request);
        $id = DB::transaction(function () use ($insertData, $permissionIds) {
            $role = Role::create($insertData);
            $role->permissions()->sync($permissionIds);

            return $role->id;
        });

        return response()->json([
            'success' => true,
            'message' => 'Custom role created successfully.',
            'data' => DB::table('roles')->where('id', $id)->first(),
        ], 201);
    }

    /**
     * View single role details with permissions.
     */
    public function show($id)
    {
        $roleModel = Role::find($id);
        if (! $roleModel) {
            return response()->json(['success' => false, 'message' => 'Role not found.'], 404);
        }

        $this->authorize('view', $roleModel);

        $role = DB::table('roles')->where('id', $id)->first();

        $role->is_system = (bool) $role->is_system;

        $permissions = DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.role_id', $id)
            ->select('permissions.*')
            ->get();

        $role->permissions = $permissions;
        $role->permission_ids = $permissions->pluck('id')->toArray();

        return response()->json([
            'success' => true,
            'data' => $role,
        ]);
    }

    /**
     * Update an existing custom role and sync permission assignments.
     */
    public function update(UpdateRoleRequest $request, $id)
    {
        $roleModel = Role::find($id);
        if (! $roleModel) {
            return response()->json(['success' => false, 'message' => 'Role not found.'], 404);
        }

        $role = DB::table('roles')->where('id', $id)->first();

        if ($role->is_system) {
            return response()->json(['success' => false, 'message' => 'System default roles cannot be modified.'], 422);
        }

        $this->authorize('update', $roleModel);

        $currentUser = $request->user();
        if ($currentUser && ! UserAuthorizationService::hasPlatformSuperAdminRole($currentUser) && ! empty($currentUser->tenant_id)) {
            if ($role->company_id && $role->company_id != $currentUser->tenant_id) {
                return response()->json(['success' => false, 'message' => 'Unauthorized to modify role for another organization.'], 403);
            }
        }

        $updateData = ['updated_at' => now()];
        if ($request->has('name')) {
            $updateData['name'] = $request->name;
        }
        if ($request->has('description')) {
            $updateData['description'] = $request->description;
        }

        $permissionIds = $request->has('permission_ids') ? $this->assignablePermissions($request) : null;
        DB::transaction(function () use ($roleModel, $updateData, $permissionIds) {
            DB::table('roles')->where('id', $roleModel->id)->update($updateData);
            if ($permissionIds !== null) {
                $roleModel->permissions()->sync($permissionIds);
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Role permissions updated successfully.',
        ]);
    }

    /**
     * Delete a custom role (protect system roles).
     */
    public function destroy(Request $request, $id)
    {
        $roleModel = Role::find($id);
        if (! $roleModel) {
            return response()->json(['success' => false, 'message' => 'Role not found.'], 404);
        }

        $role = DB::table('roles')->where('id', $id)->first();

        if ($role->is_system) {
            return response()->json(['success' => false, 'message' => 'System default roles cannot be deleted.'], 422);
        }

        $this->authorize('delete', $roleModel);

        $currentUser = $request->user();
        if ($currentUser && ! UserAuthorizationService::hasPlatformSuperAdminRole($currentUser) && ! empty($currentUser->tenant_id)) {
            if ($role->company_id && $role->company_id != $currentUser->tenant_id) {
                return response()->json(['success' => false, 'message' => 'Unauthorized to delete role for another organization.'], 403);
            }
        }

        DB::table('role_permissions')->where('role_id', $id)->delete();
        DB::table('roles')->where('id', $id)->delete();

        return response()->json([
            'success' => true,
            'message' => 'Custom role deleted successfully.',
        ]);
    }

    /**
     * List built-in role preset templates for quick role creation.
     * GET /api/v1/roles/presets
     */
    public function presets(Request $request)
    {
        $this->authorize('viewAny', Role::class);

        return response()->json([
            'success' => true,
            'data' => [
                ['key' => 'store_manager', 'name' => 'Store Manager', 'parent_role' => 'outlet_manager', 'description' => 'Branch operations, POS overrides, shifts, and inventory control.'],
                ['key' => 'senior_cashier', 'name' => 'Senior Cashier', 'parent_role' => 'cashier', 'description' => 'POS checkout, refunds within limit, and shift close.'],
                ['key' => 'inventory_lead', 'name' => 'Inventory Lead', 'parent_role' => 'inventory_clerk', 'description' => 'Stock counts, purchase orders, and warehouse transfers.'],
                ['key' => 'finance_auditor', 'name' => 'Finance Auditor', 'parent_role' => 'accountant', 'description' => 'Read-only financial ledgers, tax reports, and audit logs.'],
            ],
        ]);
    }

    /**
     * Clone an existing system or same-tenant role with its permissions.
     * POST /api/v1/roles/{id}/clone
     */
    public function clone(Request $request, string $id)
    {
        $this->authorize('create', Role::class);

        $currentUser = $request->user();
        $isSuperAdmin = UserAuthorizationService::hasPlatformSuperAdminRole($currentUser);
        $tenantId = $currentUser?->tenant_id;

        $query = DB::table('roles');
        if (! $isSuperAdmin) {
            $this->scopeRoles($query, $tenantId);
        }
        $source = $query->where(ctype_digit($id) ? 'id' : 'uuid', $id)->first();

        if (! $source) {
            return response()->json(['success' => false, 'message' => 'Source role not found.'], 404);
        }

        if (strtolower((string) $source->slug) === 'super_admin' && ! $isSuperAdmin) {
            return response()->json(['success' => false, 'message' => 'Only a super administrator may clone the super_admin role.'], 403);
        }

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'min:2', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $newName = trim((string) ($validated['name'] ?? (Str::limit($source->name, 95, '').' Copy')));
        $baseSlug = substr(Str::slug($newName, '_'), 0, 100) ?: 'role';
        if ($baseSlug === 'super_admin' && ! $isSuperAdmin) {
            return response()->json(['success' => false, 'message' => 'Reserved role slug super_admin.'], 403);
        }

        $slug = DB::table('roles')->where('slug', $baseSlug)->exists()
            ? substr($baseSlug, 0, 91).'_'.Str::lower(Str::random(8))
            : $baseSlug;

        $permissionIds = DB::table('role_permissions')->where('role_id', $source->id)->pluck('permission_id')->all();
        if (! $isSuperAdmin && ! empty($permissionIds)) {
            $platformPermIds = DB::table('permissions')
                ->whereIn('id', $permissionIds)
                ->where(fn ($q) => $q->whereRaw("LOWER(slug) LIKE 'platform.%'")->orWhereRaw("LOWER(name) LIKE 'platform.%'"))
                ->pluck('id')
                ->all();
            $permissionIds = array_values(array_diff($permissionIds, $platformPermIds));
        }

        $companyId = $isSuperAdmin ? ($source->tenant_id ?? $source->company_id ?? $tenantId) : $tenantId;

        $newRoleId = DB::transaction(function () use ($source, $companyId, $newName, $slug, $validated, $permissionIds) {
            $insert = [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $companyId,
                'company_id' => $companyId,
                'name' => $newName,
                'slug' => $slug,
                'description' => $validated['description'] ?? $source->description,
                'is_system' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if (SchemaGuard::hasColumn('roles', 'parent_role')) {
                $insert['parent_role'] = $source->parent_role ?? 'employee';
            }

            $roleId = DB::table('roles')->insertGetId($insert);
            if (! empty($permissionIds)) {
                DB::table('role_permissions')->insert(array_map(fn ($pid) => [
                    'role_id' => $roleId,
                    'permission_id' => $pid,
                ], $permissionIds));
            }

            return $roleId;
        });

        $created = DB::table('roles')->where('id', $newRoleId)->first();
        $created->is_system = false;
        $created->permission_ids = $permissionIds;
        $created->permissions_count = count($permissionIds);

        return response()->json([
            'success' => true,
            'message' => 'Role cloned successfully.',
            'data' => new RoleResource($created),
        ], 201);
    }

    private function assignablePermissions(Request $request): array
    {
        $permissionIds = array_values(array_unique($request->input('permission_ids') ?? []));
        if (! UserAuthorizationService::hasPlatformSuperAdminRole($request->user())) {
            $reserved = DB::table('permissions')->whereIn('id', $permissionIds)
                ->where(fn ($query) => $query->whereRaw("LOWER(slug) LIKE 'platform.%'")
                    ->orWhereRaw("LOWER(name) LIKE 'platform.%'"))->exists();
            abort_if($reserved, 403, 'Only platform administrators may assign platform permissions.');
        }

        return $permissionIds;
    }
}
