<?php

namespace App\Http\Controllers\Meeting;

use App\Http\Controllers\Controller;
use App\Http\Requests\Meeting\StoreMeetingRoomRequest;
use App\Http\Requests\Meeting\UpdateMeetingRoomRequest;
use App\Http\Resources\Meeting\MeetingRoomResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * [BD-0072] Conference Room Scheduling & Conflict Resolution Controller
 *
 * @ticket BD-0072
 *
 * @component auth-service
 *
 * @file codebridge-services/auth-service/app/Http/Controllers/Api/V1/MeetingRoomController.php
 *
 * @related-model DB table meeting_rooms, App\Models\Organization\Outlet
 *
 * @entry-point MeetingRoomController::index(), store(), update(), destroy(), availability()
 *
 * @routes
 *  - GET    /api/v1/meeting-rooms
 *  - POST   /api/v1/meeting-rooms
 *  - PUT    /api/v1/meeting-rooms/{id}
 *  - DELETE /api/v1/meeting-rooms/{id}
 *  - GET    /api/v1/meeting-rooms/{id}/availability
 *
 * @date-time 2026-10-23T15:40:00+07:00
 *
 * Process Capabilities:
 * Step 1 (Tenant Room Directory): Lists physical conference rooms, boardrooms, and meeting pods per store/outlet.
 * Step 2 (Capacity & Amenity Filtering): Filters rooms by attendee seating capacity and audiovisual capabilities.
 * Step 3 (Overlap & Conflict Detection): Validates proposed booking time intervals against existing reservations.
 * Step 4 (Room Reservation Lock): Locks room slot and issues confirmation details to meeting organizer.
 * Step 5 (Room Maintenance Schedule): Blocks rooms during scheduled cleaning, maintenance, or refurbishments.
 */
class MeetingRoomController extends Controller
{
    /**
     * List all meeting rooms with current occupancy status.
     */
    public function index(Request $request)
    {
        $currentUser = $request->user();
        $tenantId = $currentUser?->tenant_id;

        $query = DB::table('meeting_rooms');
        if ($currentUser && $currentUser->role !== 'super_admin' && ! empty($tenantId)) {
            $query->where('tenant_id', $tenantId);
        }

        // [Phase 4 #23] Multi-Branch (outlet_id) & Timezone Filtering
        if ($request->filled('outlet_id') && Schema::hasColumn('meeting_rooms', 'outlet_id')) {
            $query->where('outlet_id', (int) $request->query('outlet_id'));
        }
        if ($request->filled('timezone') && Schema::hasColumn('meeting_rooms', 'timezone')) {
            $query->where('timezone', (string) $request->query('timezone'));
        }

        $rooms = $query->orderBy('name', 'asc')->get();
        $now = now();

        foreach ($rooms as $room) {
            // Check if room is currently in a meeting
            $activeMeeting = DB::table('meetings')
                ->where('room_id', $room->id)
                ->where('status', '!=', 'cancelled')
                ->where('start_time', '<=', $now)
                ->where('end_time', '>=', $now)
                ->first();

            $room->is_occupied = (bool) $activeMeeting;
            $room->active_meeting = $activeMeeting ? [
                'id' => $activeMeeting->id,
                'title' => $activeMeeting->title,
                'end_time' => $activeMeeting->end_time,
            ] : null;

            // Next upcoming meeting
            $nextMeeting = DB::table('meetings')
                ->where('room_id', $room->id)
                ->where('status', 'scheduled')
                ->where('start_time', '>', $now)
                ->orderBy('start_time', 'asc')
                ->first();

            $room->next_meeting = $nextMeeting ? [
                'id' => $nextMeeting->id,
                'title' => $nextMeeting->title,
                'start_time' => $nextMeeting->start_time,
            ] : null;
        }

        return response()->json(['status' => 'success', 'data' => MeetingRoomResource::collection($rooms)]);
    }

    /**
     * Create a new meeting room facility.
     */
    public function store(StoreMeetingRoomRequest $request)
    {
        $validated = $request->validated();

        $currentUser = $request->user();
        $tenantId = $currentUser?->tenant_id;

        if ($currentUser && $currentUser->role !== 'super_admin' && ! empty($tenantId)) {
            $tenant = DB::table('tenants')->where('id', $tenantId)->first();
            $tier = (string) ($tenant->client_tier ?? 'free_personal');
            $tierLimitMap = [
                'free_personal' => 2,
                'modular_single' => 5,
                'business_runner' => 15,
                'enterprise_org' => 100,
            ];
            $maxRooms = $tierLimitMap[$tier] ?? max(2, ((int) ($tenant->max_outlets ?? 1)) * 3);
            $currentCount = (int) DB::table('meeting_rooms')->where('tenant_id', $tenantId)->count();

            if ($currentCount >= $maxRooms) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'ROOM_QUOTA_EXCEEDED',
                    'message' => "Boardroom quota reached ({$currentCount}/{$maxRooms}) for your subscription tier. Upgrade your plan to add more rooms.",
                    'quota' => ['current' => $currentCount, 'limit' => $maxRooms, 'tier' => $tier],
                ], 403);
            }
        }

        $code = ! empty($validated['code']) ? $validated['code'] : ('ROOM-'.strtoupper(Str::random(6)));

        $id = DB::table('meeting_rooms')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'name' => $validated['name'],
            'code' => $code,
            'floor' => $validated['floor'] ?? null,
            'capacity' => $validated['capacity'],
            'amenities' => $validated['amenities'] ?? null,
            'status' => $validated['status'] ?? 'active',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Meeting room added successfully.',
            'data' => DB::table('meeting_rooms')->where('id', $id)->first(),
        ], 201);
    }

    /**
     * Update room details.
     */
    public function update(UpdateMeetingRoomRequest $request, $id)
    {
        $validated = $request->validated();

        DB::table('meeting_rooms')->where('id', $id)->update(array_merge($validated, ['updated_at' => now()]));

        return response()->json(['status' => 'success', 'message' => 'Meeting room updated successfully.']);
    }

    /**
     * Delete room.
     */
    public function destroy($id)
    {
        DB::table('meeting_rooms')->where('id', $id)->delete();

        return response()->json(['status' => 'success', 'message' => 'Meeting room deleted successfully.']);
    }
}
