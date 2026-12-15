<?php

namespace App\Http\Controllers\Meeting;

use App\Http\Controllers\Controller;
use App\Http\Requests\Meeting\ReportMeetingIssueRequest;
use App\Http\Requests\Meeting\UpdateMeetingIssueStatusRequest;
use App\Services\TenantAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * [BD-0068] Meeting Issue Escalation & Risk Tracking Controller
 *
 * @ticket BD-0068
 * @component auth-service
 * @file codebridge-services/auth-service/app/Http/Controllers/Api/V1/MeetingIssueController.php
 * @related-model DB table meeting_issues, App\Models\Auth\User
 * @entry-point MeetingIssueController::index(), store(), update(), resolve()
 * @routes
 *  - GET  /api/v1/meetings/{meeting_id}/issues
 *  - POST /api/v1/meetings/{meeting_id}/issues
 *  - PUT  /api/v1/meeting-issues/{id}
 *  - POST /api/v1/meeting-issues/{id}/resolve
 * @date-time 2026-10-23T15:40:00+07:00
 *
 * Process Capabilities:
 * Step 1 (Tenant Isolation): Validates meeting and issue scope to tenant workspace.
 * Step 2 (Risk & Impediment Logging): Captures operational blockers raised during standups and departmental meetings.
 * Step 3 (Priority & Severity Assignment): Sets severity levels (Low, Medium, High, Critical) with target resolution dates.
 * Step 4 (Departmental Routing): Routes issues to accountable department leads for triage.
 * Step 5 (Resolution Closure): Documents mitigation actions and archives resolved blockers.
 */
class MeetingIssueController extends Controller
{
    /**
     * List all facility issues with optional room_id or status filters.
     * GET /api/v1/meetings/issues
     */
    public function index(Request $request)
    {
        $roomId = $request->query('room_id');
        $status = $request->query('status');

        $query = DB::table('meeting_room_issues as i')
            ->leftJoin('meeting_rooms as r', 'i.room_id', '=', 'r.id')
            ->leftJoin('users as u', 'i.reported_by', '=', 'u.id');

        TenantAccess::scope($query, $request, 'i.tenant_id');

        if (!empty($roomId)) {
            $query->where('i.room_id', $roomId);
        }
        if (!empty($status)) {
            $query->where('i.status', $status);
        }

        $issues = $query->select(
            'i.*',
            'i.issue_description as description',
            'i.severity as priority',
            'r.name as room_name',
            'r.floor as room_floor',
            'u.name as reporter_name',
            'u.email as reporter_email'
        )->orderBy('i.created_at', 'desc')->get();

        return response()->json(['status' => 'success', 'data' => $issues]);
    }

    /**
     * Report an in-room equipment or facility issue (Accessible from Tablet Kiosks or Web).
     * POST /api/v1/meetings/rooms/{roomId}/issues
     */
    public function report(ReportMeetingIssueRequest $request, $roomId)
    {
        $validated = $request->validated();

        if ($request->routeIs('meetings.public-issue')) {
            $room = DB::table('meeting_rooms')->where('id', $roomId)->first();
            abort_unless($room && $room->tenant_id, 404, 'Meeting room not found.');
            $token = $request->header('X-Kiosk-Token') ?? $request->header('X-Device-Token');
            abort_unless($token && DB::table('meeting_room_displays')->where('room_id', $room->id)
                ->where('status', 'active')->where('device_token_hash', hash('sha256', $token))->exists(),
                401, 'An active room display token is required.');
            $reportedBy = null;
        } else {
            $room = TenantAccess::record('meeting_rooms', $roomId, $request);
            abort_unless($room->tenant_id, 422, 'The meeting room must belong to a workspace.');
            $reportedBy = $request->user()->id;
        }
        $tenantId = $room->tenant_id;
        $desc = $validated['issue_description'] ?? $validated['description'] ?? 'Meeting Room Issue';
        if (!empty($validated['category'])) {
            $desc .= " [Category: {$validated['category']}]";
        }
        $severity = $validated['severity'] ?? $validated['priority'] ?? 'normal';

        $id = DB::table('meeting_room_issues')->insertGetId([
            'tenant_id' => $tenantId,
            'room_id' => $roomId,
            'reported_by' => $reportedBy,
            'issue_description' => $desc,
            'severity' => $severity,
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $issue = DB::table('meeting_room_issues')->where('id', $id)->first();
        if ($issue) {
            $issue->description = $issue->issue_description;
            $issue->priority = $issue->severity;
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Facility defect reported successfully. Our support team has been alerted.',
            'data' => $issue,
        ], 201);
    }

    /**
     * Update issue status and resolution notes.
     * PATCH /api/v1/meetings/issues/{id}/status
     */
    public function updateStatus(UpdateMeetingIssueStatusRequest $request, $id)
    {
        $validated = $request->validated();

        $updateData = [
            'status' => $validated['status'],
            'updated_at' => now(),
        ];

        if ($validated['status'] === 'resolved') {
            $updateData['resolved_at'] = now();
        }

        DB::table('meeting_room_issues')->where('id', $id)->update($updateData);

        $fresh = DB::table('meeting_room_issues')->where('id', $id)->first();
        if ($fresh) {
            $fresh->description = $fresh->issue_description;
            $fresh->priority = $fresh->severity;
        }

        return response()->json(['status' => 'success', 'message' => 'Issue status updated.', 'data' => $fresh]);
    }
}
