<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class UserDirectory
{
    /** Use the workspace middleware's verified context for both pagination and results. */
    public static function query(array $context, ?int $targetTenantId): Builder
    {
        abort_unless($context['authorized'] ?? false, 403);
        $platform = $context['is_platform_super_admin'];
        $tenantId = $platform ? $targetTenantId : $context['tenant_id'];
        abort_unless($platform || $tenantId, 403, 'Tenant context is required.');

        $roles = UserAuthorizationService::scopeVisibleRoles(
            DB::table('roles'), $tenantId, $platform && $tenantId === null, false
        )->where('is_active', true);

        // Only a platform super admin assignment can span workspaces.
        $assignments = DB::table('user_roles as ur')
            ->joinSub($roles, 'r', 'ur.role_id', '=', 'r.id')
            ->where('ur.is_active', true)
            ->select('ur.user_id', 'ur.tenant_id', 'r.slug', 'r.name');

        $query = DB::table('users as u')
            ->leftJoin('tenant_users as tu', function ($join) {
                $join->on('u.id', '=', 'tu.user_id')->where('tu.status', '!=', 'left');
            })
            ->leftJoin('tenants as t', 'tu.tenant_id', '=', 't.id')
            ->leftJoin('tenant_user_outlets as tuo', function ($join) {
                $join->on('tu.id', '=', 'tuo.tenant_user_id')->where('tuo.is_active', true);
            })
            ->leftJoin('outlets as o', function ($join) {
                $join->on('tuo.outlet_uuid', '=', 'o.uuid')->on('o.tenant_id', '=', 'tu.tenant_id');
            })
            ->leftJoinSub($assignments, 'r', function ($join) {
                $join->on('u.id', '=', 'r.user_id')
                    ->where(function ($q) {
                        $q->whereColumn('r.tenant_id', 'tu.tenant_id')
                            ->orWhere(function ($global) {
                                $global->whereNull('r.tenant_id')
                                    ->where(fn ($role) => $role->whereNull('tu.tenant_id')->orWhere('r.slug', 'super_admin'));
                            });
                    });
            });

        if ($tenantId !== null) {
            $query->where('tu.tenant_id', $tenantId);
        }

        if (! $platform && ! $context['is_super_admin']
            && ! in_array($context['role'], UserAuthorizationService::ADMIN_ROLE_SLUGS, true)) {
            abort_unless(in_array($context['role'], ['outlet_manager', 'supervisor', 'store_manager'], true), 403);
            abort_unless($context['outlet_id'], 403, 'An assigned outlet is required.');
            $query->where('o.id', $context['outlet_id']);
        }

        return $query;
    }

    /** Select unique IDs before applying the page size or lookup limit. */
    public static function ids(Builder $query, bool $rankByRole = false): Builder
    {
        $ids = (clone $query)->select('u.id')->groupBy('u.id', 'u.created_at');
        if ($rankByRole) {
            $ids->orderByRaw('MIN('.self::roleRank().')');
        }

        return $ids->orderByDesc('u.created_at')->orderByDesc('u.id');
    }

    /** Keep the page order and pick the highest priority role for each user. */
    public static function rows(Builder $query, array $ids): Collection
    {
        if (! $ids) {
            return collect();
        }

        $rows = $query->whereIn('u.id', $ids)
            ->select(
                'u.id', 'u.uuid', 'u.name', 'u.email', 'u.phone', 'u.avatar_url', 'u.is_active',
                'u.email_verified_at', 'u.two_factor_enabled', 'u.preferred_language',
                'u.created_at', 'u.updated_at', 'tu.tenant_id', 't.name as tenant_name',
                DB::raw("COALESCE(r.slug, 'user') as role"), 'r.name as role_name',
                'o.id as outlet_id', 'o.uuid as outlet_uuid', 'o.name as outlet_name'
            )
            ->orderByRaw(self::roleRank())->orderBy('r.slug')->orderBy('tu.id')->orderBy('tuo.id')
            ->get()->unique('id')->keyBy('id');

        return collect($ids)->map(fn ($id) => $rows->get($id))->filter()->values();
    }

    private static function roleRank(): string
    {
        $sql = 'CASE r.slug';
        foreach (UserAuthorizationService::ROLE_PRIORITY as $slug => $rank) {
            $sql .= " WHEN '{$slug}' THEN {$rank}";
        }

        return $sql.' ELSE 100 END';
    }
}
