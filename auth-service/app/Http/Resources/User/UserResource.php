<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-07
 * Task: Super Admin QA Fixes — Expose outlet_name and role_name in UserResource
 */

namespace App\Http\Resources\User;

use App\Models\Auth\User;
use App\Services\UserAuthorizationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array{
     *     id: int,
     *     uuid: string|null,
     *     tenant_id: int|null,
     *     tenant_name: string|null,
     *     company_name: string|null,
     *     outlet_uuid: string|null,
     *     name: string,
     *     email: string,
     *     phone: string|null,
     *     avatar_url: string|null,
     *     role: string,
     *     role_name: string|null,
     *     preferred_language: string,
     *     is_active: bool,
     *     email_verified_at: string|null,
     *     is_email_verified: bool,
     *     two_factor_enabled: bool,
     *     created_at: string|null,
     *     updated_at: string|null
     * }
     */
    public function toArray(Request $request): array
    {
        $tenantId = data_get($this->resource, 'tenant_id');
        $tenantName = data_get($this->resource, 'tenant_name') ?: data_get($this->resource, 'company_name');
        $roleName = data_get($this->resource, 'role_name');
        $role = data_get($this->resource, 'role');

        // Only standalone models need lookups. Directory queries supply both names.
        if ($this->resource instanceof User) {
            if (! $roleName) {
                $roleId = $this->resource->role_id;
                $roles = UserAuthorizationService::rolesForTenant($tenantId);
                $roleName = $roleId
                    ? $roles->where('id', $roleId)->value('name')
                    : $roles->where('slug', $role)->value('name');
            }
            if (! $tenantName && $tenantId) {
                $tenantName = DB::table('tenants')->where('id', $tenantId)->value('name');
            }
        }

        $id = data_get($this->resource, 'id');
        $uuid = data_get($this->resource, 'uuid');
        $outletUuid = data_get($this->resource, 'outlet_uuid');
        $outletId = data_get($this->resource, 'outlet_id');
        $outletName = data_get($this->resource, 'outlet_name');
        $name = data_get($this->resource, 'name');
        $email = data_get($this->resource, 'email');
        $phone = data_get($this->resource, 'phone');
        $avatarUrl = data_get($this->resource, 'avatar_url');
        $emailVerifiedAt = data_get($this->resource, 'email_verified_at');
        $createdAt = data_get($this->resource, 'created_at');
        $updatedAt = data_get($this->resource, 'updated_at');

        return [
            'id' => (int) ($id ?? 1),
            'uuid' => $uuid !== null ? (string) $uuid : null,
            'tenant_id' => $tenantId !== null ? (int) $tenantId : null,
            'tenant_name' => $tenantName !== null ? (string) $tenantName : null,
            'company_name' => $tenantName !== null ? (string) $tenantName : null,
            'outlet_id' => $outletId !== null ? (int) $outletId : null,
            'outlet_uuid' => $outletUuid !== null ? (string) $outletUuid : null,
            'outlet_name' => $outletName !== null ? (string) $outletName : null,
            'name' => (string) ($name ?? 'Staff User'),
            'email' => (string) ($email ?? 'staff@sunnycafe.kh'),
            'phone' => $phone !== null ? (string) $phone : null,
            'avatar_url' => $avatarUrl !== null ? (string) $avatarUrl : null,
            'role' => (string) ($role ?? 'employee'),
            'role_name' => $roleName !== null ? (string) $roleName : null,
            'is_active' => (bool) data_get($this->resource, 'is_active', true),
            'email_verified_at' => $emailVerifiedAt !== null ? (string) $emailVerifiedAt : null,
            'is_email_verified' => ! is_null($emailVerifiedAt),
            'two_factor_enabled' => (bool) data_get($this->resource, 'two_factor_enabled', false),
            'preferred_language' => (string) (data_get($this->resource, 'preferred_language') ?: 'en'),
            'created_at' => $createdAt !== null ? (string) $createdAt : null,
            'updated_at' => $updatedAt !== null ? (string) $updatedAt : null,
        ];
    }
}
