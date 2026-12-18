<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-05
 * Task: Meeting Management Phases 1-4 End-to-End Feature Tests
 */

namespace Tests\Feature\Meeting;

use App\Models\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MeetingPhasesFeatureTest extends TestCase
{
    use RefreshDatabase;

    private function createTenantAndAdmin(string $tier = 'business_runner'): array
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'MMS Test Org',
            'slug' => 'mms-test-'.uniqid(),
            'status' => 'active',
            'client_tier' => $tier,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::factory()->inWorkspace()->create([
            'role' => 'admin',
            'tenant_id' => $tenantId,
        ]);

        Sanctum::actingAs($user, ['*']);

        return [$tenantId, $user];
    }

    public function test_phase_1_room_quota_badge_checkin_and_roi_analytics(): void
    {
        [$tenantId] = $this->createTenantAndAdmin('free_personal');

        // Free tier allows 2 rooms max (#9)
        $r1 = $this->postJson('/api/v1/meeting-rooms', [
            'name' => 'Room Alpha',
            'code' => 'R-01',
            'capacity' => 8,
            'floor' => 'Floor 1',
        ])->assertStatus(201);

        $this->postJson('/api/v1/meeting-rooms', [
            'name' => 'Room Beta',
            'code' => 'R-02',
            'capacity' => 8,
            'floor' => 'Floor 1',
        ])->assertStatus(201);

        // 3rd room should be blocked with 403 ROOM_QUOTA_EXCEEDED
        $this->postJson('/api/v1/meeting-rooms', [
            'name' => 'Room Gamma',
            'code' => 'R-03',
            'capacity' => 8,
            'floor' => 'Floor 2',
        ])->assertStatus(403)
            ->assertJsonPath('code', 'ROOM_QUOTA_EXCEEDED');

        $roomId = $r1->json('data.id');

        // Create meeting starting now and test RFID/NFC badge check-in (#4)
        $meetingRes = $this->postJson('/api/v1/meetings', [
            'room_id' => $roomId,
            'title' => 'Badge Check-In Sync',
            'start_time' => now()->addMinutes(5)->format('Y-m-d H:i:s'),
            'end_time' => now()->addMinutes(65)->format('Y-m-d H:i:s'),
            'meeting_type' => 'internal',
        ])->assertStatus(201);

        $meetingId = $meetingRes->json('data.id');

        $this->postJson("/api/v1/meetings/{$meetingId}/check-in-badge", [
            'badge_uid' => 'NFC-99887766',
            'sensor_type' => 'nfc',
            'device_id' => 'DOOR-READER-01',
        ])->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.badge_uid', 'NFC-99887766');

        $this->assertEquals('in_progress', DB::table('meetings')->where('id', $meetingId)->value('status'));

        // Facility ROI Analytics (#12)
        $this->getJson('/api/v1/meetings/analytics/costs')
            ->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'data' => [
                    'period_days',
                    'hourly_rate_usd',
                    'summary' => [
                        'total_meetings',
                        'checked_in_meetings',
                        'attendance_rate_pct',
                        'total_booked_hours',
                        'utilized_hours',
                    ],
                ],
            ]);
    }

    public function test_phase_2_catering_video_bridge_and_feedback(): void
    {
        [$tenantId] = $this->createTenantAndAdmin();

        $roomId = $this->postJson('/api/v1/meeting-rooms', [
            'name' => 'Executive Suite',
            'code' => 'EX-01',
            'capacity' => 12,
            'floor' => 'Floor 5',
        ])->assertStatus(201)->json('data.id');

        // Book with auto-provisioned Zoom link (#16) and catering items (#14)
        $meetingRes = $this->postJson('/api/v1/meetings', [
            'room_id' => $roomId,
            'title' => 'Quarterly Client Review',
            'start_time' => now()->addHours(2)->format('Y-m-d H:i:s'),
            'end_time' => now()->addHours(3)->format('Y-m-d H:i:s'),
            'video_provider' => 'zoom',
            'auto_provision_video' => true,
            'cost_center' => 'Sales & Client Success',
            'catering_items' => [
                ['name' => 'Coffee & Pastries', 'quantity' => 10, 'unit_price' => 6.5],
            ],
        ])->assertStatus(201);

        $meetingId = $meetingRes->json('data.id');
        $this->assertStringStartsWith('https://zoom.us/j/', (string) $meetingRes->json('data.meeting_link'));
        $this->assertEquals(65.0, (float) $meetingRes->json('data.catering_budget'));

        // Catering summary (#14)
        $this->getJson('/api/v1/meetings/analytics/catering')
            ->assertStatus(200)
            ->assertJsonPath('data.total_catering_spend', 65);

        // Re-provision to Google Meet (#16)
        $prov = $this->postJson("/api/v1/meetings/{$meetingId}/provision-video", [
            'provider' => 'google_meet',
        ])->assertStatus(200);
        $this->assertStringStartsWith('https://meet.google.com/', (string) $prov->json('data.meeting_link'));

        // Submit & Fetch Feedback (#17)
        $this->postJson("/api/v1/meetings/{$meetingId}/feedback", [
            'rating' => 5,
            'room_rating' => 4,
            'av_rating' => 5,
            'comments' => 'Crystal clear audio and great room setup.',
        ])->assertStatus(201);

        $this->getJson("/api/v1/meetings/{$meetingId}/feedback")
            ->assertStatus(200)
            ->assertJsonPath('data.total_responses', 1)
            ->assertJsonPath('data.average_rating', 5);
    }

    public function test_phase_3_hrm_financial_and_inventory_integrations(): void
    {
        [$tenantId] = $this->createTenantAndAdmin();

        $roomId = $this->postJson('/api/v1/meeting-rooms', [
            'name' => 'Ops War Room',
            'code' => 'OPS-01',
            'capacity' => 10,
            'floor' => 'Floor 2',
        ])->assertStatus(201)->json('data.id');

        $meetingId = $this->postJson('/api/v1/meetings', [
            'room_id' => $roomId,
            'title' => 'Supply Chain Sync',
            'start_time' => now()->addHours(4)->format('Y-m-d H:i:s'),
            'end_time' => now()->addHours(5)->format('Y-m-d H:i:s'),
            'catering_budget' => 120,
            'cost_center' => 'Operations',
        ])->assertStatus(201)->json('data.id');

        // HRM Availability (#18)
        $this->getJson('/api/v1/meetings/hrm-availability?date='.now()->toDateString())
            ->assertStatus(200)
            ->assertJsonStructure(['status', 'data' => ['date', 'total_checked', 'staff']]);

        // Financial Post-Expense (#19)
        $this->postJson("/api/v1/meetings/{$meetingId}/post-expense", [
            'cost_center' => 'Operations',
        ])->assertStatus(200)
            ->assertJsonPath('data.cost_center', 'Operations')
            ->assertJsonPath('data.amount_posted', 120);

        // Inventory Material Sync (#20)
        $materialsRes = $this->getJson('/api/v1/meetings/materials')->assertStatus(200);
        $firstMatId = $materialsRes->json('data.0.id');
        $this->assertNotNull($firstMatId);

        $this->postJson("/api/v1/meetings/materials/{$firstMatId}/sync-inventory")
            ->assertStatus(200)
            ->assertJsonStructure(['status', 'data' => ['material_id', 'available_quantity', 'stock_status']]);
    }

    public function test_phase_4_visitor_pass_ai_summarize_and_branch_filter(): void
    {
        [$tenantId] = $this->createTenantAndAdmin();

        $roomId = $this->postJson('/api/v1/meeting-rooms', [
            'name' => 'Phnom Penh HQ Boardroom',
            'code' => 'PP-01',
            'capacity' => 12,
            'floor' => 'Floor 8',
        ])->assertStatus(201)->json('data.id');

        $meetingId = $this->postJson('/api/v1/meetings', [
            'room_id' => $roomId,
            'title' => 'Partner Onboarding',
            'start_time' => now()->addHours(6)->format('Y-m-d H:i:s'),
            'end_time' => now()->addHours(7)->format('Y-m-d H:i:s'),
        ])->assertStatus(201)->json('data.id');

        // Visitor Pass Issue & Lobby Check-In (#21)
        $passRes = $this->postJson("/api/v1/meetings/{$meetingId}/visitor-passes", [
            'visitor_name' => 'Sokha Chan',
            'visitor_company' => 'Mekong Logistics',
            'visitor_email' => 'sokha@example.com',
        ])->assertStatus(201);

        $passCode = $passRes->json('data.pass_code');
        $this->assertStringStartsWith('CBV-', (string) $passCode);

        $this->postJson("/api/v1/meetings/visitor-passes/{$passCode}/check-in")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'checked_in');

        // AI Minutes Summarizer (#22)
        $aiRes = $this->postJson("/api/v1/meetings/{$meetingId}/ai-summarize", [
            'agenda' => 'Q4 rollout timeline',
            'content' => 'The board approved the Q4 rollout budget. Dara will send the updated contract by 2026-12-10. Team agreed to launch pilot in Phnom Penh.',
        ])->assertStatus(200);

        $this->assertGreaterThanOrEqual(1, (int) $aiRes->json('data.stats.decisions_extracted'));
        $this->assertGreaterThanOrEqual(1, (int) $aiRes->json('data.stats.action_items_extracted'));

        // Multi-Branch & Timezone Room Query (#23)
        $this->getJson('/api/v1/meeting-rooms?timezone=UTC')
            ->assertStatus(200)
            ->assertJsonPath('status', 'success');
    }
}
