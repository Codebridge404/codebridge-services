<?php

/**
 * Author: Antigravity Team
 * Date: 2026-11-05
 * Task: BD-0138
 */

namespace App\Http\Controllers\Organization;

use App\Http\Controllers\Auth\UserInvitationController;
use App\Http\Controllers\Controller;
use App\Http\Requests\User\AttachUserRequest;
use App\Http\Requests\User\InviteUserRequest;
use App\Http\Requests\User\ResetPasswordRequest;
use App\Http\Requests\User\StoreUserRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Http\Requests\User\VerifyPinRequest;
use App\Http\Resources\User\UserResource;
use App\Models\Auth\User;
use App\Models\Auth\UserPosPin;
use App\Models\Organization\Outlet;
use App\Models\Security\SecurityEvent;
use App\Services\JwtService;
use App\Services\PinService;
use App\Services\TenantAccess;
use App\Services\UserAuthorizationService;
use App\Support\SchemaGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * [BD-0002] Multi-Tenant User Management & Role Assignment Controller.
 *
 * @ticket BD-0002
 *
 * @component auth-service
 *
 * @file codebridge-services/auth-service/app/Http/Controllers/Api/V1/UserController.php
 *
 * @related-model App\Models\Auth\User, App\Models\System\UserRole, App\Models\Organization\Outlet
 *
 * @entry-point GET /api/v1/users, POST /api/v1/users, PUT /api/v1/users/{id}
 *
 * @date-time 2026-10-23T15:40:00+07:00
 *
 * Process Capabilities:
 * 1. Queries users joined with user_roles pivot and outlets table by outlet_uuid.
 * 2. Enforces multi-tenant tenant_id scoping for organization admins.
 * 3. Provisions new staff with hashed password, personal 4-digit PIN, and assigned role.
 * 4. Updates roles seamlessly via the user_roles pivot table.
 */
class UserController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', User::class);

        $currentUser = $request->user();
        $role = $request->query('role');
        $search = $request->query('q') ?? $request->query('search');
        $scope = $request->query('scope', 'staff');

        $isPlatformSuper = UserAuthorizationService::hasPlatformSuperAdminRole($currentUser);
        $visibleRoles = UserAuthorizationService::scopeVisibleRoles(
            DB::table('roles'), $currentUser?->tenant_id, $isPlatformSuper, false
        );
        $query = DB::table('users as u')
            ->leftJoin('tenant_users as tu', function ($join) {
                $join->on('u.id', '=', 'tu.user_id');
            })
            ->leftJoin('tenant_user_outlets as tuo', function ($join) {
                $join->on('tu.id', '=', 'tuo.tenant_user_id');
            })
            ->leftJoin('outlets as o', function ($join) {
                $join->on('tuo.outlet_uuid', '=', 'o.uuid');
            })
            ->leftJoin('user_roles as ur', function ($join) {
                $join->on('u.id', '=', 'ur.user_id')
                    ->where('ur.is_active', true)
                    ->where(function ($q) {
                        $q->whereColumn('ur.tenant_id', 'tu.tenant_id')
                            ->orWhereNull('ur.tenant_id');
                    });
            })
            ->leftJoinSub($visibleRoles, 'r', 'ur.role_id', '=', 'r.id');

        if ($currentUser && ! $isPlatformSuper && ! empty($currentUser->tenant_id)) {
            $query->where('tu.tenant_id', $currentUser->tenant_id);
        }
        if (! empty($role) && $role !== 'all') {
            $query->where(function ($rq) use ($role) {
                $rq->where('r.slug', $role);
            });
        }
        if ($scope !== 'all' && ! $request->has('include_customers')) {
            $query->where(function ($q) {
                $q->whereNull('r.slug')->orWhereNotIn('r.slug', ['customer', 'client', 'guest']);
            });
        }
        if (! empty($search)) {
            $escaped = SchemaGuard::escapeLike(trim((string) $search));
            $query->where(function ($q) use ($escaped) {
                $q->where('u.name', 'like', "%{$escaped}%")->orWhere('u.email', 'like', "%{$escaped}%");
            });
        }

        $roleRankSql = "CASE 
            WHEN r.slug = 'super_admin' THEN 1
            WHEN r.slug = 'organization' THEN 2
            WHEN r.slug = 'admin' THEN 3
            WHEN r.slug = 'outlet_manager' THEN 4
            WHEN r.slug = 'cashier' THEN 5
            ELSE 6 END";

        $perPage = min(100, max(1, (int) $request->query('per_page', 50)));
        $idPaginator = (clone $query)
            ->select('u.id')
            ->groupBy(['u.id', 'u.created_at'])
            ->orderByRaw("MIN({$roleRankSql}) ASC")
            ->orderBy('u.created_at', 'desc')
            ->paginate($perPage);

        $pageIds = collect($idPaginator->items())->pluck('id')->all();

        $dedupedUsers = empty($pageIds)
            ? collect()
            : $query->whereIn('u.id', $pageIds)->select(
                'u.id', 'u.uuid',
                DB::raw('COALESCE(tu.tenant_id, NULL) as tenant_id'),
                'u.name', 'u.email', 'u.phone', 'u.avatar_url',
                'r.slug',
                DB::raw("COALESCE(r.slug, 'user') as role"),
                DB::raw('r.id as role_id'),
                DB::raw('r.name as role_name'),
                DB::raw("COALESCE(r.slug, 'user') as role_slug"),
                DB::raw('COALESCE(o.id, NULL) as outlet_id'),
                DB::raw('COALESCE(tuo.outlet_uuid, NULL) as outlet_uuid'),
                DB::raw('NULL as pin_code'),
                'u.is_active',
                'u.email_verified_at',
                'u.two_factor_enabled',
                'u.preferred_language',
                'u.created_at', 'u.updated_at', 'o.name as outlet_name'
            )->distinct()
                ->orderByRaw("{$roleRankSql} ASC")
                ->orderBy('u.created_at', 'desc')
                ->get()
                ->unique('id')
                ->values();

        return response()->json([
            'status' => 'success',
            'data' => UserResource::collection($dedupedUsers),
            'pagination' => [
                'current_page' => $idPaginator->currentPage(),
                'last_page' => $idPaginator->lastPage(),
                'per_page' => $idPaginator->perPage(),
                'total' => $idPaginator->total(),
            ],
        ]);
    }

    public function permissions(Request $request)
    {
        $currentUser = $request->user();
        $isPlatformSuperAdmin = UserAuthorizationService::hasPlatformSuperAdminRole($currentUser);
        $tenantId = $currentUser?->tenant_id ? (int) $currentUser->tenant_id : null;

        $query = DB::table('roles');
        UserAuthorizationService::scopeVisibleRoles($query, $tenantId, $isPlatformSuperAdmin, true);

        $roles = $query->orderBy('is_system', 'desc')
            ->orderByRaw('CASE WHEN tenant_id IS NULL THEN 0 ELSE 1 END ASC')
            ->orderBy('name', 'asc')
            ->orderBy('id', 'asc')
            ->get(['id', 'uuid', 'tenant_id', 'name', 'slug', 'is_system']);

        $roleIds = $roles->pluck('id')->all();

        $permissionsByRole = empty($roleIds)
            ? collect()
            : DB::table('role_permissions')
                ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
                ->whereIn('role_permissions.role_id', $roleIds)
                ->orderBy('permissions.slug', 'asc')
                ->get(['role_permissions.role_id', 'permissions.slug'])
                ->groupBy('role_id');

        $matrix = [];
        foreach ($roles as $role) {
            $capabilities = $permissionsByRole
                ->get($role->id, collect())
                ->pluck('slug')
                ->values()
                ->all();

            // Prevent duplicate slugs (e.g. system role + tenant custom role sharing a slug)
            // from overwriting earlier entries in the associative response map.
            $key = array_key_exists($role->slug, $matrix)
                ? "{$role->slug}#{$role->id}"
                : $role->slug;

            $matrix[$key] = [
                'id' => (int) $role->id,
                'uuid' => $role->uuid,
                'slug' => $role->slug,
                'tenant_id' => $role->tenant_id !== null ? (int) $role->tenant_id : null,
                'name' => $role->name,
                'is_system' => (bool) $role->is_system,
                'capabilities' => $capabilities,
            ];
        }

        return response()->json([
            'status' => 'success',
            'data' => $matrix,
        ]);
    }

    public static function getAllowedRoles(): array
    {
        try {
            $dynamic = DB::table('roles')->pluck('slug')->toArray();
        } catch (\Throwable $e) {
            $dynamic = [];
        }

        return array_unique(array_merge([
            'super_admin', 'organization', 'employee', 'admin', 'administrator', 'outlet_manager',
            'cashier', 'inventory_clerk', 'accountant', 'meeting_organizer', 'supervisor', 'user',
        ], $dynamic));
    }

    private function resolveRoleAndId($role, $roleId = null, $currentUser = null): array
    {
        $isSuperAdmin = UserAuthorizationService::isSuperAdmin($currentUser);
        $isPlatformSuper = UserAuthorizationService::hasPlatformSuperAdminRole($currentUser);

        if (! $isSuperAdmin && $role === 'super_admin') {
            abort(403);
        }

        $query = $isPlatformSuper && $roleId
            ? DB::table('roles')
            : UserAuthorizationService::rolesForTenant($currentUser?->tenant_id);
        $record = $roleId ? $query->where('id', $roleId)->first() : $query->where('slug', $role)->first();

        if ($roleId && ! $record && DB::table('roles')->where('id', $roleId)->exists()) {
            abort(403);
        }
        abort_unless($record !== null, 422, 'The selected role does not exist.');
        if (! $isSuperAdmin) {
            abort_if($record->slug === 'super_admin', 403, 'Only a super administrator may assign this role.');
        }
        if (! $isPlatformSuper) {
            if (! TenantAccess::isAdmin($currentUser)) {
                abort_unless(in_array($record->slug, ['cashier', 'employee', 'user'], true), 403);
            }
        }

        return [$record->slug, $record->id];
    }

    public function lookup(Request $request)
    {
        $this->authorize('viewAny', User::class);

        $q = trim((string) $request->query('q', ''));
        if (strlen($q) < 2) {
            return response()->json(['status' => 'success', 'data' => []]);
        }

        $currentUser = $request->user();
        $isCallerPlatformSuper = UserAuthorizationService::hasPlatformSuperAdminRole($currentUser);
        $currentTenantId = $this->getTenantId($request);
        $currentTenantId = $currentTenantId !== null ? (int) $currentTenantId : null;

        if (! $isCallerPlatformSuper && ! $currentTenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $escapedQ = SchemaGuard::escapeLike($q);

        $query = DB::table('users as u')
            ->leftJoin('tenant_users as tu', function ($j) use ($currentTenantId, $isCallerPlatformSuper) {
                $j->on('u.id', '=', 'tu.user_id');
                if (! $isCallerPlatformSuper && $currentTenantId) {
                    $j->where('tu.tenant_id', '=', $currentTenantId);
                }
            })
            ->leftJoin('tenants as t', 'tu.tenant_id', '=', 't.id')
            ->where(function ($w) use ($escapedQ) {
                $w->where('u.email', 'like', "%{$escapedQ}%")->orWhere('u.name', 'like', "%{$escapedQ}%");
            });

        // Strictly scope non-platform-super-admin lookups to the active tenant's own members
        if (! $isCallerPlatformSuper) {
            $query->where('tu.tenant_id', $currentTenantId);
        }

        $users = $query
            ->select(
                'u.id',
                'u.uuid',
                'u.name',
                'u.email',
                'u.phone',
                'u.avatar_url',
                'u.is_active',
                'u.email_verified_at',
                'u.two_factor_enabled',
                'u.preferred_language',
                'u.created_at',
                'u.updated_at',
                DB::raw('COALESCE(tu.tenant_id, NULL) as tenant_id'),
                't.name as tenant_name'
            )
            ->limit(10)
            ->get()
            ->map(function ($u) use ($currentTenantId) {
                return [
                    'id' => $u->id,
                    'uuid' => $u->uuid,
                    'tenant_id' => $u->tenant_id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'phone' => $u->phone,
                    'avatar_url' => $u->avatar_url,
                    'role' => 'employee',
                    'is_active' => $u->is_active,
                    'email_verified_at' => $u->email_verified_at,
                    'two_factor_enabled' => $u->two_factor_enabled,
                    'preferred_language' => $u->preferred_language,
                    'created_at' => $u->created_at,
                    'updated_at' => $u->updated_at,
                    'is_already_member' => ($u->tenant_id && $u->tenant_id == $currentTenantId),
                    'tenant_name' => $u->tenant_name,
                ];
            });

        return response()->json(['status' => 'success', 'data' => UserResource::collection($users)]);
    }

    public function attach(AttachUserRequest $request)
    {
        $this->authorize('create', User::class);

        $validated = $request->validated();

        $query = DB::table('users');
        if (! empty($validated['user_id'])) {
            $query->where('id', $validated['user_id']);
        } elseif (! empty($validated['email'])) {
            $query->where('email', $validated['email']);
        } else {
            return response()->json(['status' => 'error', 'message' => 'User ID or email is required.'], 422);
        }

        $targetUser = $query->first();
        if (! $targetUser) {
            return response()->json(['status' => 'error', 'message' => 'User account not found.'], 404);
        }

        $userModel = User::find($targetUser->id);
        $isTargetPlatformSuper = $userModel ? UserAuthorizationService::hasPlatformSuperAdminRole($userModel) : (($targetUser->role ?? null) === 'super_admin');
        $isUserActive = (bool) ($targetUser->is_active ?? $userModel?->is_active);

        $currentUser = $request->user();
        $isCallerPlatformSuper = UserAuthorizationService::hasPlatformSuperAdminRole($currentUser);
        $isCallerSuper = UserAuthorizationService::isSuperAdmin($currentUser);

        // Protect platform super_admin accounts from tenant hijacking
        if ($isTargetPlatformSuper && ! $isCallerSuper) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized to attach platform administrator accounts.'], 403);
        }

        // Global account reactivation is reserved for platform administrators
        if (! $isUserActive && ! $isCallerPlatformSuper) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cannot attach a suspended user. Global account reactivation requires platform administrator approval.',
            ], 403);
        }

        $tenantId = ($isCallerPlatformSuper && ! empty($validated['tenant_id']))
            ? (int) $validated['tenant_id']
            : ($this->getTenantId($request) !== null ? (int) $this->getTenantId($request) : null);

        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        // Require explicit user consent (accepted invitation) before a tenant admin can attach an external user
        if (! $isCallerPlatformSuper) {
            $hasAcceptedInvite = ! empty($targetUser->email)
                && SchemaGuard::hasTable('user_invitations')
                && DB::table('user_invitations')
                    ->where('tenant_id', $tenantId)
                    ->where('email', $targetUser->email)
                    ->whereNotNull('accepted_at')
                    ->exists();

            if (! $hasAcceptedInvite) {
                try {
                    if (SchemaGuard::hasTable('security_events')) {
                        SecurityEvent::record(
                            eventType: 'cross_tenant_attach_blocked',
                            ruleCode: 'SEC_UNCONSENTED_USER_ATTACH',
                            summary: 'Blocked unconsented cross-tenant user attachment attempt',
                            severity: 'high',
                            outcome: 'blocked',
                            confidence: 'confirmed',
                            request: $request,
                            statusCode: 403,
                            metadata: ['target_user_id' => $targetUser->id, 'tenant_id' => $tenantId]
                        );
                    }
                } catch (\Throwable) {
                }

                return response()->json([
                    'status' => 'error',
                    'code' => 'INVITATION_CONSENT_REQUIRED',
                    'message' => 'Users outside your workspace must accept an invitation before being attached. Send an invitation via /users/invite instead.',
                ], 403);
            }
        }

        $isMember = DB::table('tenant_users')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $targetUser->id)
            ->exists();
        if ($isMember) {
            return response()->json(['status' => 'error', 'message' => 'This user is already a member of your workspace.'], 422);
        }

        if ($quotaErr = UserAuthorizationService::checkTenantUserQuota($currentUser, $tenantId)) {
            return response()->json(['status' => 'error', 'code' => 'QUOTA_EXCEEDED', 'message' => $quotaErr], 403);
        }

        $outletUuid = null;
        if (! empty($validated['outlet_id'])) {
            $outlet = Outlet::where(fn ($q) => $q->where('id', $validated['outlet_id'])->orWhere('uuid', $validated['outlet_id']))->first();
            abort_unless($outlet && ($isCallerPlatformSuper || (int) $outlet->tenant_id === (int) $tenantId), 403);
            $outletUuid = $outlet->uuid;
        }

        // Enforce unified authorization policy on role and outlet scope
        [$isAuth, $authMsg, $authStatus] = UserAuthorizationService::authorizeInvitation($currentUser, $validated['role'], $outletUuid, $tenantId);
        if (! $isAuth) {
            return response()->json(['status' => 'error', 'message' => $authMsg], $authStatus);
        }

        [$parentRole, $subRoleId] = $this->resolveRoleAndId($validated['role'], $validated['role_id'] ?? null, $currentUser);

        // Limit attach strictly to tenant membership changes; do NOT mutate users.is_active globally

        DB::table('tenant_users')->updateOrInsert(
            ['tenant_id' => $tenantId, 'user_id' => $targetUser->id],
            [
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        $tuId = DB::table('tenant_users')->where('tenant_id', $tenantId)->where('user_id', $targetUser->id)->value('id');

        if ($outletUuid && $tuId) {
            DB::table('tenant_user_outlets')->updateOrInsert(
                ['tenant_user_id' => $tuId, 'outlet_uuid' => $outletUuid],
                ['is_active' => true, 'created_at' => now(), 'updated_at' => now()]
            );
        }

        if (! empty($validated['pin_code'])) {
            DB::table('user_pos_pins')->updateOrInsert(
                ['tenant_id' => $tenantId, 'user_id' => $targetUser->id],
                [
                    'pin_hash' => Hash::make((string) $validated['pin_code']),
                    'failed_attempts' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }

        if ($subRoleId) {
            DB::table('user_roles')->updateOrInsert(
                ['tenant_id' => $tenantId, 'user_id' => $targetUser->id, 'role_id' => $subRoleId],
                [
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => "{$targetUser->name} ({$targetUser->email}) is now assigned to your workspace!",
            'data' => ['id' => $targetUser->id],
        ]);
    }

    public function store(StoreUserRequest $request)
    {
        $this->authorize('create', User::class);

        $validated = $request->validated();

        $currentUser = $request->user();
        $isPlatformSuper = UserAuthorizationService::hasPlatformSuperAdminRole($currentUser);
        $tenantId = ($isPlatformSuper && ! empty($validated['tenant_id']))
            ? (int) $validated['tenant_id']
            : $currentUser?->tenant_id;

        if ($quotaErr = UserAuthorizationService::checkTenantUserQuota($currentUser, $tenantId)) {
            return response()->json(['status' => 'error', 'code' => 'QUOTA_EXCEEDED', 'message' => $quotaErr], 403);
        }

        [$parentRole, $subRoleId] = $this->resolveRoleAndId($validated['role'], $validated['role_id'] ?? null, $currentUser);

        $outletUuid = null;
        if (! empty($validated['outlet_id'])) {
            $outlet = Outlet::where(fn ($q) => $q->where('id', $validated['outlet_id'])->orWhere('uuid', $validated['outlet_id']))->first();
            abort_unless($outlet && ($isPlatformSuper || (int) $outlet->tenant_id === (int) $tenantId), 403);
            $outletUuid = $outlet->uuid;
        }

        // Enforce unified authorization policy on role and outlet scope
        [$canCreate, $createMsg, $createCode] = UserAuthorizationService::authorizeInvitation($currentUser, $validated['role'], $outletUuid, $tenantId);
        if (! $canCreate) {
            return response()->json(['status' => 'error', 'message' => $createMsg], $createCode);
        }

        $userId = DB::table('users')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => $validated['name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? null,
            'avatar_url' => $validated['avatar_url'] ?? null,
            'password' => Hash::make($validated['password']),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($tenantId) {
            DB::table('tenant_users')->insert([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'status' => 'active',
                'joined_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $tuId = DB::table('tenant_users')->where('tenant_id', $tenantId)->where('user_id', $userId)->value('id');

            if ($outletUuid && $tuId) {
                DB::table('tenant_user_outlets')->insert([
                    'tenant_user_id' => $tuId,
                    'outlet_uuid' => $outletUuid,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if (! empty($validated['pin_code'])) {
                DB::table('user_pos_pins')->insert([
                    'tenant_id' => $tenantId,
                    'user_id' => $userId,
                    'pin_hash' => Hash::make((string) $validated['pin_code']),
                    'failed_attempts' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        if ($subRoleId) {
            DB::table('user_roles')->updateOrInsert(
                ['tenant_id' => $tenantId, 'user_id' => $userId, 'role_id' => $subRoleId],
                [
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }

        return response()->json(['status' => 'success', 'message' => 'User account created successfully.', 'data' => ['id' => $userId]], 201);
    }

    public function invite(InviteUserRequest $request)
    {
        $this->authorize('create', User::class);

        return app(UserInvitationController::class)->store($request);
    }

    public function update(UpdateUserRequest $request, $id)
    {
        $currentUser = $request->user();
        $targetUser = User::find($id);
        if (! $targetUser) {
            return response()->json(['status' => 'error', 'message' => 'User account not found.'], 404);
        }

        $this->authorize('update', $targetUser);

        // Enforce unified user management authorization policy
        $requestedRole = $request->input('role');
        $requestedOutletUuid = null;
        if ($request->filled('outlet_id')) {
            $outlet = Outlet::where(fn ($q) => $q->where('id', $request->input('outlet_id'))->orWhere('uuid', $request->input('outlet_id')))->first();
            $requestedOutletUuid = $outlet?->uuid;
        }

        [$canManage, $manageMsg, $manageCode] = UserAuthorizationService::authorizeUserManagement(
            $currentUser,
            $targetUser,
            $requestedRole,
            $requestedOutletUuid
        );
        if (! $canManage) {
            return response()->json(['status' => 'error', 'message' => $manageMsg], $manageCode);
        }

        $validated = $request->validated();

        // Prevent self-suspension (active -> inactive)
        if ($currentUser && (int) $currentUser->id === (int) $id && array_key_exists('is_active', $validated) && ! $validated['is_active']) {
            return response()->json([
                'status' => 'error',
                'message' => 'You cannot suspend your own active account.',
            ], 422);
        }

        $isPlatformSuper = UserAuthorizationService::hasPlatformSuperAdminRole($currentUser);

        // Prevent self-demotion if sole administrator
        if ($currentUser && (int) $currentUser->id === (int) $id && ! empty($validated['role']) && ! UserAuthorizationService::isSuperAdmin($currentUser)) {
            $newRole = $validated['role'];
            if (! in_array($newRole, UserAuthorizationService::ADMIN_ROLE_SLUGS, true)) {
                $otherAdminsCount = DB::table('tenant_users as tu')
                    ->join('user_roles as ur', function ($join) {
                        $join->on('tu.user_id', '=', 'ur.user_id')
                            ->on('tu.tenant_id', '=', 'ur.tenant_id');
                    })
                    ->join('roles as r', 'ur.role_id', '=', 'r.id')
                    ->where('tu.tenant_id', $currentUser->tenant_id)
                    ->where('tu.user_id', '!=', $currentUser->id)
                    ->where('tu.status', 'active')
                    ->where('ur.is_active', true)
                    ->whereIn('r.slug', UserAuthorizationService::ADMIN_ROLE_SLUGS)
                    ->count();

                if ($otherAdminsCount === 0) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Cannot demote your own administrator role when you are the sole administrator of this workspace.',
                    ], 422);
                }
            }
        }

        // Resolve before any membership, PIN or outlet writes.
        $rId = null;
        if (! empty($validated['role']) || ! empty($validated['role_id'])) {
            [, $rId] = $this->resolveRoleAndId($validated['role'] ?? 'employee', $validated['role_id'] ?? null, $currentUser);
        }

        $effectiveTenantId = $isPlatformSuper
            ? ($validated['tenant_id'] ?? $targetUser->tenant_id ?? $currentUser?->tenant_id)
            : $currentUser?->tenant_id;
        if (array_key_exists('tenant_id', $validated) && $isPlatformSuper) {
            $effectiveTenantId = $validated['tenant_id'];
            if ($effectiveTenantId) {
                DB::table('tenant_users')->updateOrInsert(
                    ['user_id' => $id],
                    ['tenant_id' => $effectiveTenantId, 'status' => 'active', 'updated_at' => now()]
                );
            } else {
                DB::table('tenant_users')->where('user_id', $id)->delete();
            }
        }

        $updateData = [];
        foreach (['name', 'email', 'phone', 'is_active', 'avatar_url'] as $field) {
            if (array_key_exists($field, $validated)) {
                $updateData[$field] = $validated[$field];
            }
        }

        if (array_key_exists('pin_code', $validated)) {
            DB::table('user_pos_pins')->updateOrInsert(
                ['tenant_id' => $effectiveTenantId ?? 1, 'user_id' => $id],
                [
                    'pin_hash' => Hash::make((string) $validated['pin_code']),
                    'failed_attempts' => 0,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }

        if (! empty($validated['outlet_id'])) {
            $outlet = Outlet::where(fn ($q) => $q->where('id', $validated['outlet_id'])->orWhere('uuid', $validated['outlet_id']))->first();
            abort_unless($outlet && ($isPlatformSuper || (int) $outlet->tenant_id === (int) $effectiveTenantId), 403);
            $outletUuid = $outlet->uuid;
            if ($outletUuid && $effectiveTenantId) {
                $tuId = DB::table('tenant_users')->where('tenant_id', $effectiveTenantId)->where('user_id', $id)->value('id');
                if ($tuId) {
                    DB::table('tenant_user_outlets')->updateOrInsert(
                        ['tenant_user_id' => $tuId, 'outlet_uuid' => $outletUuid],
                        ['is_active' => true, 'created_at' => now(), 'updated_at' => now()]
                    );
                }
            }
        }

        if ($rId) {
            $deactivateRoleQuery = DB::table('user_roles')->where('user_id', $id);
            if ($effectiveTenantId === null) {
                $deactivateRoleQuery->whereNull('tenant_id');
            } else {
                $deactivateRoleQuery->where('tenant_id', $effectiveTenantId);
            }
            $deactivateRoleQuery->update(['is_active' => false]);

            DB::table('user_roles')->updateOrInsert(
                ['tenant_id' => $effectiveTenantId, 'user_id' => $id, 'role_id' => $rId],
                [
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }

        if (! empty($validated['password'])) {
            $updateData['password'] = Hash::make($validated['password']);
            $targetUser->tokens()->delete();
            app(JwtService::class)->revokeAllUserTokens($id);
        }
        $updateData['updated_at'] = now();

        DB::table('users')->where('id', $id)->update($updateData);

        return response()->json(['status' => 'success', 'message' => 'User account updated successfully.']);
    }

    public function resetPassword(ResetPasswordRequest $request, $id)
    {
        $currentUser = $request->user();
        $targetUser = User::find($id);
        if (! $targetUser) {
            return response()->json(['status' => 'error', 'message' => 'User account not found.'], 404);
        }

        $this->authorize('resetPassword', $targetUser);

        [$canReset, $resetMsg, $resetCode] = UserAuthorizationService::authorizePasswordReset(
            $currentUser,
            $targetUser
        );
        if (! $canReset) {
            return response()->json(['status' => 'error', 'message' => $resetMsg], $resetCode);
        }

        $validated = $request->validated();
        DB::table('users')->where('id', $id)->update(['password' => Hash::make($validated['new_password']), 'updated_at' => now()]);
        $targetUser->tokens()->delete();
        app(JwtService::class)->revokeAllUserTokens($id);

        return response()->json(['status' => 'success', 'message' => 'User password reset successfully.']);
    }

    public function verifyWaitstaff(Request $request, int $id)
    {
        $tenantId = $request->user()->tenant_id;
        abort_unless($tenantId && (string) $tenantId === $request->header('X-Tenant-Id'), 403);
        $active = DB::table('tenant_users as tu')->join('users as u', 'tu.user_id', '=', 'u.id')
            ->where('tu.tenant_id', $tenantId)->where('tu.status', 'active')
            ->where('u.id', $id)->where('u.is_active', true)->exists();

        return response()->json(['valid' => $active]);
    }

    public function verifyPin(VerifyPinRequest $request)
    {
        $validated = $request->validated();
        $currentUser = $request->user();

        $supervisor = null;
        $callerTenantId = $currentUser?->tenant_id ? (int) $currentUser->tenant_id : null;
        $pins = $callerTenantId
            ? UserPosPin::where('tenant_id', $callerTenantId)
                ->where('is_active', true)->with('user')->get()
            : collect();
        foreach ($pins as $candidate) {
            $staff = $candidate->user;
            if (! $staff || ! $staff->is_active || $staff->isLockedOut() || $candidate->isLockedOut()) {
                continue;
            }
            $scopedStaff = clone $staff;
            $scopedStaff->pendingTenantId = $callerTenantId;
            $scopedStaff->unsetRelation('roles');
            $context = UserAuthorizationService::resolveAuthorizationContext($scopedStaff, null, $callerTenantId, true);
            if (empty($context['authorized'])) {
                continue;
            }
            $allowedSupervisorRoles = array_merge(['super_admin', 'outlet_manager', 'supervisor', 'store_manager'], UserAuthorizationService::ADMIN_ROLE_SLUGS);
            if (empty(array_intersect($context['roles'] ?? [], $allowedSupervisorRoles))) {
                continue;
            }
            if (PinService::matches($validated['pin_code'], $candidate->pin_hash)) {
                $supervisor = $scopedStaff;
                break;
            }
        }

        if (! $supervisor) {
            return response()->json(['status' => 'error', 'message' => 'Invalid authorization PIN code or unauthorized role.'], 403);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'PIN authorized successfully.',
            'data' => ['tenant_id' => $callerTenantId, 'user_id' => $supervisor->id, 'user_name' => $supervisor->name, 'role' => $supervisor->role, 'roles' => $context['roles']],
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $currentUser = $request->user();
        $targetUser = User::find($id);
        if (! $targetUser) {
            return response()->json(['status' => 'error', 'message' => 'User account not found.'], 404);
        }

        // Prevent self-deletion / self-deactivation
        if ($currentUser && (int) $currentUser->id === (int) $id) {
            return response()->json([
                'status' => 'error',
                'message' => 'You cannot remove or deactivate your own account. Another administrator must perform this action.',
            ], 422);
        }

        $isPlatformSuper = UserAuthorizationService::hasPlatformSuperAdminRole($currentUser);
        if ($currentUser && ! $isPlatformSuper) {
            if (UserAuthorizationService::hasPlatformSuperAdminRole($targetUser)) {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized access to user account.'], 403);
            }

            $callerTenantId = $currentUser->tenant_id;
            $targetMemberInTenant = $callerTenantId && DB::table('tenant_users')
                ->where('tenant_id', $callerTenantId)
                ->where('user_id', $id)
                ->exists();

            if (! $targetMemberInTenant && (int) $targetUser->tenant_id !== (int) $callerTenantId) {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized access to user account.'], 403);
            }

            $scopedTarget = clone $targetUser;
            if ($callerTenantId) {
                $scopedTarget->pendingTenantId = (int) $callerTenantId;
                $scopedTarget->unsetRelation('roles');
            }
            $targetScopedRole = $scopedTarget->role;

            if ($targetScopedRole === 'super_admin') {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized access to user account.'], 403);
            }

            // Prevent deleting the workspace owner
            if ($targetScopedRole === 'owner') {
                return response()->json(['status' => 'error', 'message' => 'Cannot delete the primary workspace owner account.'], 422);
            }

            // Prevent deleting the sole remaining administrator
            $isTargetAdmin = in_array($targetScopedRole, ['organization', 'admin', 'owner'], true) ||
                DB::table('user_roles as ur')
                    ->join('roles as r', 'ur.role_id', '=', 'r.id')
                    ->where('ur.user_id', $id)
                    ->where('ur.tenant_id', $callerTenantId)
                    ->where('ur.is_active', true)
                    ->whereIn('r.slug', ['organization', 'admin', 'owner'])
                    ->exists();

            if ($isTargetAdmin) {
                $activeAdminsCount = DB::table('tenant_users as tu')
                    ->join('user_roles as ur', function ($join) {
                        $join->on('tu.user_id', '=', 'ur.user_id')
                            ->on('tu.tenant_id', '=', 'ur.tenant_id');
                    })
                    ->join('roles as r', 'ur.role_id', '=', 'r.id')
                    ->where('tu.tenant_id', $callerTenantId)
                    ->where('tu.status', 'active')
                    ->where('ur.is_active', true)
                    ->whereIn('r.slug', ['organization', 'admin', 'owner'])
                    ->count();

                if ($activeAdminsCount <= 1) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Cannot remove the last remaining administrator of this workspace.',
                    ], 422);
                }
            }
        }

        $this->authorize('delete', $targetUser);

        DB::beginTransaction();
        try {
            if ($currentUser && ! $isPlatformSuper) {
                // Tenant Admin scope: Detach user from this specific tenant workspace
                $tenantId = $currentUser->tenant_id;
                $tu = DB::table('tenant_users')->where('tenant_id', $tenantId)->where('user_id', $id)->first();
                if ($tu) {
                    DB::table('tenant_user_outlets')->where('tenant_user_id', $tu->id)->delete();
                    DB::table('tenant_users')->where('id', $tu->id)->delete();
                }
                DB::table('user_roles')->where('tenant_id', $tenantId)->where('user_id', $id)->delete();
                DB::table('user_pos_pins')->where('tenant_id', $tenantId)->where('user_id', $id)->delete();

                // If user no longer belongs to any tenant and isn't super admin, clean up completely
                $hasOtherTenants = DB::table('tenant_users')->where('user_id', $id)->exists();
                if (! $hasOtherTenants && ! UserAuthorizationService::hasPlatformSuperAdminRole($targetUser)) {
                    $targetUser->tokens()->delete();
                    try {
                        app(JwtService::class)->revokeAllUserTokens($id);
                    } catch (\Throwable $e) {
                    }

                    DB::table('api_keys')->where('user_id', $id)->delete();
                    DB::table('support_tickets')->where('user_id', $id)->delete();
                    DB::table('meeting_notifications')->where('user_id', $id)->delete();
                    $this->nullifyUserAuditReferences($id);

                    DB::table('users')->where('id', $id)->delete();
                }

                DB::commit();

                return response()->json(['status' => 'success', 'message' => 'User account removed from workspace.']);
            }

            // Super Admin scope: Complete platform deletion of the user
            $targetUser->tokens()->delete();
            try {
                app(JwtService::class)->revokeAllUserTokens($id);
            } catch (\Throwable $e) {
            }

            $tuIds = DB::table('tenant_users')->where('user_id', $id)->pluck('id');
            if ($tuIds->isNotEmpty()) {
                DB::table('tenant_user_outlets')->whereIn('tenant_user_id', $tuIds)->delete();
            }
            DB::table('tenant_users')->where('user_id', $id)->delete();
            DB::table('user_roles')->where('user_id', $id)->delete();
            DB::table('user_pos_pins')->where('user_id', $id)->delete();
            DB::table('api_keys')->where('user_id', $id)->delete();
            DB::table('support_tickets')->where('user_id', $id)->delete();
            DB::table('meeting_notifications')->where('user_id', $id)->delete();
            $this->nullifyUserAuditReferences($id);

            DB::table('users')->where('id', $id)->delete();

            DB::commit();

            return response()->json(['status' => 'success', 'message' => 'User account permanently deleted from the platform.']);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json(['status' => 'error', 'message' => 'Failed to delete user account: '.$e->getMessage()], 500);
        }
    }

    private function nullifyUserAuditReferences(int $userId): void
    {
        if (SchemaGuard::hasTable('employees')) {
            DB::table('employees')->where('user_id', $userId)->update(['user_id' => null]);
        }
        if (SchemaGuard::hasTable('tenants')) {
            DB::table('tenants')->where('owner_user_id', $userId)->update(['owner_user_id' => null]);
        }
        foreach (['attendances', 'audit_logs', 'api_request_logs', 'security_events', 'meeting_attendees'] as $table) {
            if (SchemaGuard::hasTable($table)) {
                DB::table($table)->where('user_id', $userId)->update(['user_id' => null]);
            }
        }
    }
}
