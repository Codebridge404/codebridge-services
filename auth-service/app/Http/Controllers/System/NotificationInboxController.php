<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-05
 * Task: Unified Cross-Module Notification Inbox Controller
 */

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Support\SchemaGuard;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NotificationInboxController extends Controller
{
    /**
     * List recent notifications for the authenticated user (role- and tenant-scoped).
     * GET /api/v1/notifications
     */
    public function index(Request $request): JsonResponse
    {
        if (! SchemaGuard::hasTable('user_notifications')) {
            return response()->json(['success' => true, 'data' => [], 'unread_count' => 0]);
        }

        $user = $request->user();
        $limit = min(100, max(1, (int) $request->query('limit', 40)));
        $category = $request->query('category');
        $unreadOnly = $request->boolean('unread_only', false);
        $hasStateTable = SchemaGuard::hasTable('user_notification_states');

        $query = $this->scopedQuery($user, $hasStateTable);

        if ($category && $category !== 'all') {
            $query->where('user_notifications.category', strtolower((string) $category));
        }
        if ($unreadOnly) {
            $this->applyUnreadFilter($query, $hasStateTable);
        }

        $selectColumns = ['user_notifications.*'];
        if ($hasStateTable) {
            $selectColumns[] = 'uns.read_at as state_read_at';
        }

        $rows = $query->select($selectColumns)
            ->orderByDesc('user_notifications.created_at')
            ->limit($limit)
            ->get()
            ->map(function ($row) use ($hasStateTable) {
                $effectiveReadAt = $this->resolveEffectiveReadAt($row, $hasStateTable);

                return [
                    'id' => (int) $row->id,
                    'uuid' => (string) $row->uuid,
                    'category' => (string) $row->category,
                    'severity' => (string) $row->severity,
                    'title' => (string) $row->title,
                    'message' => (string) $row->message,
                    'action_url' => $row->action_url,
                    'metadata' => is_string($row->metadata) ? json_decode($row->metadata, true) : $row->metadata,
                    'is_unread' => $effectiveReadAt === null,
                    'read_at' => $effectiveReadAt,
                    'created_at' => $row->created_at,
                ];
            })->values();

        $unreadQuery = $this->scopedQuery($user, $hasStateTable);
        $this->applyUnreadFilter($unreadQuery, $hasStateTable);
        $unreadCount = (int) $unreadQuery->count();

        return response()->json([
            'success' => true,
            'data' => $rows,
            'unread_count' => $unreadCount,
        ]);
    }

    /**
     * Lightweight unread notification count for header badges.
     * GET /api/v1/notifications/unread-count
     */
    public function unreadCount(Request $request): JsonResponse
    {
        if (! SchemaGuard::hasTable('user_notifications')) {
            return response()->json(['success' => true, 'unread_count' => 0]);
        }

        $hasStateTable = SchemaGuard::hasTable('user_notification_states');
        $query = $this->scopedQuery($request->user(), $hasStateTable);
        $this->applyUnreadFilter($query, $hasStateTable);

        return response()->json([
            'success' => true,
            'unread_count' => (int) $query->count(),
        ]);
    }

    /**
     * Mark a single notification as read for the authenticated user (by numeric ID or UUID).
     * PATCH /api/v1/notifications/{id}/read
     */
    public function markRead(Request $request, string $id): JsonResponse
    {
        if (! SchemaGuard::hasTable('user_notifications')) {
            return response()->json(['success' => true]);
        }

        $user = $request->user();
        $hasStateTable = SchemaGuard::hasTable('user_notification_states');
        $notification = $this->scopedQuery($user, $hasStateTable)
            ->where(fn ($q) => ctype_digit($id)
                ? $q->where('user_notifications.id', (int) $id)
                : $q->where('user_notifications.uuid', $id))
            ->select('user_notifications.id')
            ->first();

        if (! $notification) {
            return response()->json(['success' => false, 'message' => 'Notification not found.'], 404);
        }

        $now = now();
        if ($hasStateTable) {
            $this->upsertUserState((int) $notification->id, (int) ($user?->id ?? 0), [
                'read_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            DB::table('user_notifications')
                ->where('id', (int) $notification->id)
                ->update(['read_at' => $now, 'updated_at' => $now]);
        }

        return response()->json(['success' => true, 'message' => 'Notification marked as read.']);
    }

    /**
     * Mark all unread notifications for the authenticated user as read.
     * POST /api/v1/notifications/mark-all-read
     */
    public function markAllRead(Request $request): JsonResponse
    {
        if (! SchemaGuard::hasTable('user_notifications')) {
            return response()->json(['success' => true, 'updated' => 0]);
        }

        $user = $request->user();
        $userId = (int) ($user?->id ?? 0);
        $hasStateTable = SchemaGuard::hasTable('user_notification_states');
        $query = $this->scopedQuery($user, $hasStateTable);
        $this->applyUnreadFilter($query, $hasStateTable);

        $unreadIds = $query->pluck('user_notifications.id');
        if ($unreadIds->isEmpty()) {
            return response()->json([
                'success' => true,
                'updated' => 0,
                'message' => 'All notifications marked as read.',
            ]);
        }

        $now = now();
        if ($hasStateTable) {
            foreach ($unreadIds as $notificationId) {
                $this->upsertUserState((int) $notificationId, $userId, [
                    'read_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $updated = $unreadIds->count();
        } else {
            $updated = DB::table('user_notifications')
                ->whereIn('id', $unreadIds->all())
                ->update(['read_at' => $now, 'updated_at' => $now]);
        }

        return response()->json([
            'success' => true,
            'updated' => $updated,
            'message' => 'All notifications marked as read.',
        ]);
    }

    /**
     * Dismiss a notification for the authenticated user without deleting shared broadcast rows.
     * DELETE /api/v1/notifications/{id}
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        if (! SchemaGuard::hasTable('user_notifications')) {
            return response()->json(['success' => true]);
        }

        $user = $request->user();
        $hasStateTable = SchemaGuard::hasTable('user_notification_states');
        $notification = $this->scopedQuery($user, $hasStateTable)
            ->where(fn ($q) => ctype_digit($id)
                ? $q->where('user_notifications.id', (int) $id)
                : $q->where('user_notifications.uuid', $id))
            ->select('user_notifications.id', 'user_notifications.user_id')
            ->first();

        if (! $notification) {
            return response()->json(['success' => false, 'message' => 'Notification not found.'], 404);
        }

        if ($hasStateTable) {
            $now = now();
            $this->upsertUserState((int) $notification->id, (int) ($user?->id ?? 0), [
                'dismissed_at' => $now,
                'read_at' => $now,
                'updated_at' => $now,
            ]);
        } elseif ($notification->user_id !== null && (int) $notification->user_id === (int) ($user?->id ?? 0)) {
            DB::table('user_notifications')->where('id', (int) $notification->id)->delete();
        }

        return response()->json(['success' => true, 'message' => 'Notification dismissed.']);
    }

    /**
     * Enforce strict tenant_id, user/role scoping, and per-recipient dismissal filtering.
     */
    protected function scopedQuery($user, bool $hasStateTable = false): Builder
    {
        $tenantId = $user?->tenant_id ? (int) $user->tenant_id : null;
        $role = strtolower((string) ($user?->role ?? ''));
        $userId = (int) ($user?->id ?? 0);

        $query = DB::table('user_notifications')
            ->where(function ($q) use ($tenantId) {
                $q->whereNull('user_notifications.tenant_id');
                if ($tenantId !== null) {
                    $q->orWhere('user_notifications.tenant_id', $tenantId);
                }
            })
            ->where(function ($q) use ($userId, $role) {
                $q->where('user_notifications.user_id', $userId)
                    ->orWhere(function ($sub) use ($role) {
                        $sub->whereNull('user_notifications.user_id')
                            ->where(function ($roleQ) use ($role) {
                                $roleQ->whereNull('user_notifications.target_role');
                                if ($role !== '') {
                                    $roleQ->orWhere('user_notifications.target_role', $role);
                                }
                            });
                    });
            });

        if ($hasStateTable) {
            $query->leftJoin('user_notification_states as uns', function ($join) use ($userId) {
                $join->on('uns.notification_id', '=', 'user_notifications.id')
                    ->where('uns.user_id', '=', $userId);
            })->whereNull('uns.dismissed_at');
        }

        return $query;
    }

    private function applyUnreadFilter(Builder $query, bool $hasStateTable): void
    {
        if (! $hasStateTable) {
            $query->whereNull('user_notifications.read_at');

            return;
        }

        $query->where(function ($q) {
            $q->where(function ($broadcast) {
                $broadcast->whereNull('user_notifications.user_id')
                    ->whereNull('uns.read_at');
            })->orWhere(function ($personal) {
                $personal->whereNotNull('user_notifications.user_id')
                    ->whereNull('uns.read_at')
                    ->whereNull('user_notifications.read_at');
            });
        });
    }

    private function resolveEffectiveReadAt(object $row, bool $hasStateTable): mixed
    {
        if (! $hasStateTable) {
            return $row->read_at;
        }

        if ($row->user_id === null) {
            return $row->state_read_at ?? null;
        }

        return $row->state_read_at ?? $row->read_at;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function upsertUserState(int $notificationId, int $userId, array $attributes): void
    {
        $existing = DB::table('user_notification_states')
            ->where('notification_id', $notificationId)
            ->where('user_id', $userId)
            ->first();

        if ($existing) {
            DB::table('user_notification_states')
                ->where('id', $existing->id)
                ->update($attributes);

            return;
        }

        DB::table('user_notification_states')->insert(array_merge([
            'notification_id' => $notificationId,
            'user_id' => $userId,
            'created_at' => now(),
        ], $attributes));
    }
}
