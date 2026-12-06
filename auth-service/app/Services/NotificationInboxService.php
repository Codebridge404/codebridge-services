<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-05
 * Task: Unified Notification Inbox Dispatcher Service
 */

namespace App\Services;

use App\Support\SchemaGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class NotificationInboxService
{
    /**
     * Push a persistent in-app notification scoped by tenant, user, and/or target role.
     *
     * @param  array<string, mixed>  $metadata
     */
    public static function dispatch(
        string $title,
        string $message,
        string $category = 'system',
        string $severity = 'info',
        ?int $tenantId = null,
        ?int $userId = null,
        ?string $targetRole = null,
        ?string $actionUrl = null,
        array $metadata = []
    ): ?int {
        if (! SchemaGuard::hasTable('user_notifications')) {
            return null;
        }

        $now = now();

        return (int) DB::table('user_notifications')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'target_role' => $targetRole ? strtolower(trim($targetRole)) : null,
            'category' => strtolower(trim($category)),
            'severity' => strtolower(trim($severity)),
            'title' => mb_substr($title, 0, 200),
            'message' => $message,
            'action_url' => $actionUrl,
            'metadata' => empty($metadata) ? null : json_encode($metadata),
            'read_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
