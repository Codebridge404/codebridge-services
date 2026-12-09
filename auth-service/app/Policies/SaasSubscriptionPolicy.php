<?php

namespace App\Policies;

use App\Models\Auth\User;
use App\Models\Subscription\SaasSubscription;
use App\Services\UserAuthorizationService;

class SaasSubscriptionPolicy
{
    private const VIEW_ROLES = ['super_admin', 'organization', 'admin', 'outlet_manager', 'accountant', 'supervisor'];

    private const MANAGE_ROLES = ['super_admin', 'organization', 'admin', 'accountant'];

    public function before(User $user, string $ability): ?bool
    {
        if (UserAuthorizationService::hasPlatformSuperAdminRole($user)) {
            return true;
        }

        return null;
    }

    public function viewAny(User $user): bool
    {
        $context = UserAuthorizationService::resolveAuthorizationContext($user, null, null, false);
        if (empty($context['authorized'])) {
            return false;
        }

        return ! empty(array_intersect($context['roles'] ?? [], self::VIEW_ROLES));
    }

    public function view(User $user, SaasSubscription $subscription): bool
    {
        $context = UserAuthorizationService::resolveAuthorizationContext($user, null, null, false);
        if (empty($context['authorized']) || empty($context['tenant_id'])) {
            return false;
        }

        return (int) $context['tenant_id'] === (int) $subscription->tenant_id
            && ! empty(array_intersect($context['roles'] ?? [], self::VIEW_ROLES));
    }

    public function create(User $user): bool
    {
        $context = UserAuthorizationService::resolveAuthorizationContext($user, null, null, false);
        if (empty($context['authorized'])) {
            return false;
        }

        return ! empty(array_intersect($context['roles'] ?? [], self::MANAGE_ROLES));
    }

    public function update(User $user, SaasSubscription $subscription): bool
    {
        $context = UserAuthorizationService::resolveAuthorizationContext($user, null, null, false);
        if (empty($context['authorized']) || empty($context['tenant_id'])) {
            return false;
        }

        return (int) $context['tenant_id'] === (int) $subscription->tenant_id
            && ! empty(array_intersect($context['roles'] ?? [], self::MANAGE_ROLES));
    }

    public function delete(User $user, SaasSubscription $subscription): bool
    {
        return $this->update($user, $subscription);
    }
}
