<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-05
 * Task: Unified Notification Inbox Feature Tests
 */

namespace Tests\Feature;

use App\Models\Auth\User;
use App\Models\Organization\Tenant;
use App\Services\NotificationInboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationInboxTest extends TestCase
{
    use RefreshDatabase;

    public function test_notifications_are_strictly_scoped_by_tenant_and_role(): void
    {
        $tenantA = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Tenant A',
            'slug' => 'tenant-a',
            'status' => 'active',
        ]);
        $tenantB = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Tenant B',
            'slug' => 'tenant-b',
            'status' => 'active',
        ]);

        $cashierA = User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantA->id,
            'name' => 'Cashier A',
            'email' => 'cashier-a@example.com',
            'password' => bcrypt('password'),
            'role' => 'cashier',
            'is_active' => true,
        ]);

        // Visible to Cashier A: direct personal + platform broadcast
        $personalId = NotificationInboxService::dispatch(
            title: 'Shift Reminder',
            message: 'Your shift starts soon.',
            category: 'pos',
            tenantId: $tenantA->id,
            userId: $cashierA->id
        );
        NotificationInboxService::dispatch(
            title: 'System Maintenance',
            message: 'Scheduled maintenance tonight.',
            category: 'system'
        );

        // Hidden from Cashier A: admin-only role in Tenant A + Tenant B notification
        NotificationInboxService::dispatch(
            title: 'Admin Budget Alert',
            message: 'SaaS spend at 80%.',
            category: 'subscriptions',
            tenantId: $tenantA->id,
            targetRole: 'admin'
        );
        $otherTenantId = NotificationInboxService::dispatch(
            title: 'Tenant B Private',
            message: 'Secret alert.',
            category: 'inventory',
            tenantId: $tenantB->id
        );

        Sanctum::actingAs($cashierA);

        $this->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('unread_count', 2);

        $this->patchJson("/api/v1/notifications/{$otherTenantId}/read")->assertNotFound();
        $this->patchJson("/api/v1/notifications/{$personalId}/read")->assertOk();

        $this->getJson('/api/v1/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('unread_count', 1);

        $this->postJson('/api/v1/notifications/mark-all-read')->assertOk();
        $this->deleteJson("/api/v1/notifications/{$personalId}")->assertOk();
    }

    public function test_broadcast_notification_read_and_dismiss_state_is_isolated_per_recipient(): void
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Shared Tenant',
            'slug' => 'shared-tenant',
            'status' => 'active',
        ]);

        $userA = User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Admin A',
            'email' => 'admin-a@example.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $userB = User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Admin B',
            'email' => 'admin-b@example.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $broadcastId = NotificationInboxService::dispatch(
            title: 'Role Broadcast Alert',
            message: 'Shared alert for all tenant admins.',
            category: 'system',
            tenantId: $tenant->id,
            targetRole: 'admin'
        );

        // User A marks the broadcast read and then dismisses it
        Sanctum::actingAs($userA);
        $this->patchJson("/api/v1/notifications/{$broadcastId}/read")->assertOk();
        $this->getJson('/api/v1/notifications/unread-count')->assertOk()->assertJsonPath('unread_count', 0);

        $this->deleteJson("/api/v1/notifications/{$broadcastId}")->assertOk();
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(0, 'data');

        // User B still sees the broadcast unread and intact
        Sanctum::actingAs($userB);
        $this->getJson('/api/v1/notifications/unread-count')->assertOk()->assertJsonPath('unread_count', 1);
        $this->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $broadcastId)
            ->assertJsonPath('data.0.is_unread', true)
            ->assertJsonPath('unread_count', 1);
    }
}
