<?php

namespace App\Policies;

use App\Models\Auth\User;
use App\Models\System\Role;
use App\Services\UserAuthorizationService;

class RolePolicy
{
    /**
     * Platform Super Admin bypasses all checks.
     */
    public function before(User $user, string $ability): ?bool
    {
        if (UserAuthorizationService::hasPlatformSuperAdminRole($user)) {
            return true;
        }

        return null;
    }

    /**
     * Determine whether the user can view roles.
     */
    public function viewAny(User $user): bool
    {
        return ! empty($user->tenant_id) || UserAuthorizationService::isSuperAdmin($user);
    }

    /**
     * Determine whether the user can view a specific role.
     */
    public function view(User $user, Role $role): bool
    {
        return $this->viewAny($user)
            && UserAuthorizationService::roleVisibleToTenant($role, $user->tenant_id);
    }

    /**
     * Determine whether the user can create custom roles.
     */
    public function create(User $user): bool
    {
        return UserAuthorizationService::isTenantAdmin($user);
    }

    /**
     * Determine whether the user can update a role.
     */
    public function update(User $user, Role $role): bool
    {
        return ($role->tenant_id !== null || $role->company_id !== null)
            && $this->view($user, $role)
            && UserAuthorizationService::isTenantAdmin($user);
    }

    /**
     * Determine whether the user can delete a role.
     */
    public function delete(User $user, Role $role): bool
    {
        return $this->update($user, $role);
    }
}
