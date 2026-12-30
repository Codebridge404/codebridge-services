<?php

namespace App\Http\Resources\UserSession;

use App\Models\Auth\UserSession;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin UserSession
 */
class UserSessionResource extends JsonResource
{
    /**
     * Transform the user session into an array representation.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $now = now();
        $isRevoked = ! empty($this->revoked_at);
        $isExpired = $this->expires_at ? $this->expires_at->isPast() : false;

        $status = 'active';
        if ($isRevoked) {
            $status = 'revoked';
        } elseif ($isExpired) {
            $status = 'expired';
        }

        $loginIp = $this->login_ip ?? $this->ip_address;
        $rotationCount = isset($this->token_rotation_count)
            ? (int) $this->token_rotation_count
            : max(0, $this->refreshTokens()->count() - 1);

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'session_uuid' => $this->uuid,
            'tenant_id' => $this->tenant_id,
            'tenant_name' => $this->tenant?->name,
            'user_id' => $this->user_id,
            'user_name' => $this->user?->name,
            'user_email' => $this->user?->email,
            'api_client_id' => $this->api_client_id,
            'client_name' => $this->apiClient?->name,
            'client_type' => $this->apiClient?->client_type,
            'auth_scope' => $this->auth_scope ?? 'standard',
            'user_device_id' => $this->user_device_id,
            'device_uuid' => $this->device?->uuid ?? $this->device_uuid,
            'device_name' => $this->device_name,
            'platform' => $this->platform ?? $this->device?->platform,
            'os_family' => $this->device?->os_family,
            'browser' => $this->browser ?? $this->device?->browser,
            'login_ip' => $loginIp,
            'login_ip_address' => $loginIp,
            'ip_address' => $this->ip_address,
            'last_ip_address' => $this->ip_address,
            'last_ip_changed_at' => $this->last_ip_changed_at instanceof \DateTimeInterface ? $this->last_ip_changed_at->toISOString() : $this->last_ip_changed_at,
            'location' => $this->location,
            'latitude' => $this->latitude !== null ? (float) $this->latitude : null,
            'longitude' => $this->longitude !== null ? (float) $this->longitude : null,
            'location_source' => $this->location_source,
            'user_agent' => $this->user_agent,
            'permissions' => $this->permissions ?? [],
            'status' => $status,
            'is_active' => $status === 'active',
            'revocation_reason' => $this->revocation_reason,
            'active_refresh_token_id' => $this->activeRefreshToken?->id,
            'token_rotation_count' => $rotationCount,
            'total_refresh_tokens_issued' => $this->refreshTokens()->count(),
            'expires_at' => $this->expires_at instanceof \DateTimeInterface ? $this->expires_at->toISOString() : $this->expires_at,
            'revoked_at' => $this->revoked_at instanceof \DateTimeInterface ? $this->revoked_at->toISOString() : $this->revoked_at,
            'last_seen_at' => $this->last_seen_at instanceof \DateTimeInterface ? $this->last_seen_at->toISOString() : $this->last_seen_at,
            'created_at' => $this->created_at instanceof \DateTimeInterface ? $this->created_at->toISOString() : $this->created_at,
        ];
    }
}
