<?php

namespace App\Policies;

use App\Models\Auth\User;
use App\Services\UserAuthorizationService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Contracts\HasAbilities;

final class SmokeTestPolicy
{
    public const ACTIONS = ['view', 'manage', 'execute', 'assign', 'export'];

    public function abilities(User $user): array
    {
        if (! UserAuthorizationService::hasPlatformSuperAdminRole($user)) {
            return [];
        }

        $grants = DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'r.id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('ur.user_id', $user->id)->whereNull('ur.tenant_id')->where('ur.is_active', true)
            ->whereNull('r.tenant_id')->whereNull('r.company_id')->where('r.is_active', true)
            ->whereIn('p.slug', array_map(fn ($a) => 'smoke-tests.'.$a, self::ACTIONS))->pluck('p.slug');
        $token = $user->currentAccessToken();

        return array_values(array_filter(self::ACTIONS, function ($action) use ($grants, $token) {
            $slug = 'smoke-tests.'.$action;

            return $grants->containsStrict($slug) && (! ($token instanceof HasAbilities) || $token->can($slug));
        }));
    }

    public static function staff()
    {
        return DB::table('users as u')->join('user_roles as ur', 'u.id', '=', 'ur.user_id')
            ->join('roles as r', 'r.id', '=', 'ur.role_id')->where('u.is_active', true)
            ->whereNull('ur.tenant_id')->where('ur.is_active', true)->whereNull('r.tenant_id')
            ->whereNull('r.company_id')->where('r.is_active', true)->where('r.slug', 'super_admin')
            ->select('u.id', 'u.name')->distinct();
    }
}
