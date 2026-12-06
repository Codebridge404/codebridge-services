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

        $query = $this->scopedQuery($user);

        if ($category && $category !== 'all') {
            $query->where('category', strtolower((string) $category));
        }
        if ($unreadOnly) {
            $query->whereNull('read_at');
        }

        $rows = $query->orderByDesc('created_at')->limit($limit)->get()->map(function ($row) {
            return [
                'id' => (int) $row->id,
                'uuid' => (string) $row->uuid,
                'category' => (string) $row->category,
                'severity' => (string) $row->severity,
                'title' => (string) $row->title,
                'message' => (string) $row->message,
                'action_url' => $row->action_url,
                'metadata' => is_string($row->metadata) ? json_decode($row->metadata, true) : $row->metadata,
                'is_unread' => $row->read_at === null,
                'read_at' => $row->read_at,
                'created_at' => $row->created_at,
            ];
        })->values();

        $unreadCount = (int) $this->scopedQuery($user)->whereNull('read_at')->count();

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

        $count = (int) $this->scopedQuery($request->user())->whereNull('read_at')->count();

        return response()->json([
            'success' => true,
            'unread_count' => $count,
        ]);
    }

    /**
     * Mark a single notification as read (by numeric ID or UUID).
     * PATCH /api/v1/notifications/{id}/read
     */
    public function markRead(Request $request, string $id): JsonResponse
    {
        if (! SchemaGuard::hasTable('user_notifications')) {
            return response()->json(['success' => true]);
        }

        $updated = $this->scopedQuery($request->user())
            ->where(fn ($q) => ctype_digit($id) ? $q->where('id', (int) $id) : $q->where('uuid', $id))
            ->update(['read_at' => now(), 'updated_at' => now()]);

        if ($updated === 0) {
            return response()->json(['success' => false, 'message' => 'Notification not found.'], 404);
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

        $updated = $this->scopedQuery($request->user())
            ->whereNull('read_at')
            ->update(['read_at' => now(), 'updated_at' => now()]);

        return response()->json([
            'success' => true,
            'updated' => $updated,
            'message' => 'All notifications marked as read.',
        ]);
    }

    /**
     * Dismiss/delete a notification owned by the authenticated user.
     * DELETE /api/v1/notifications/{id}
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        if (! SchemaGuard::hasTable('user_notifications')) {
            return response()->json(['success' => true]);
        }

        $deleted = $this->scopedQuery($request->user())
            ->where(fn ($q) => ctype_digit($id) ? $q->where('id', (int) $id) : $q->where('uuid', $id))
            ->delete();

        if ($deleted === 0) {
            return response()->json(['success' => false, 'message' => 'Notification not found.'], 404);
        }

        return response()->json(['success' => true, 'message' => 'Notification dismissed.']);
    }

    /**
     * Enforce strict tenant_id and user/role scoping so users never see other tenants' or roles' alerts.
     */
    protected function scopedQuery($user): Builder
    {
        $tenantId = $user?->tenant_id ? (int) $user->tenant_id : null;
        $role = strtolower((string) ($user?->role ?? ''));
        $userId = (int) ($user?->id ?? 0);

        return DB::table('user_notifications')
            ->where(function ($q) use ($tenantId) {
                $q->whereNull('tenant_id');
                if ($tenantId !== null) {
                    $q->orWhere('tenant_id', $tenantId);
                }
            })
            ->where(function ($q) use ($userId, $role) {
                $q->where('user_id', $userId)
                    ->orWhere(function ($sub) use ($role) {
                        $sub->whereNull('user_id')
                            ->where(function ($roleQ) use ($role) {
                                $roleQ->whereNull('target_role');
                                if ($role !== '') {
                                    $roleQ->orWhere('target_role', $role);
                                }
                            });
                    });
            });
    }
}
