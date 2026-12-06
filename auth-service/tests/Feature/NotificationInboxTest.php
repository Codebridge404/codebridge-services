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
}
