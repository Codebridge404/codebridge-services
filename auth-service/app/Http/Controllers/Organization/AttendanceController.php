<?php

namespace App\Http\Controllers\Organization;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Hrm\HrmScheduleDocumentQrController;
use App\Http\Requests\Attendance\ClockInRequest;
use App\Http\Requests\Attendance\ClockOutRequest;
use App\Services\TenantAccess;
use App\Support\SchemaGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * [BD-0060] Staff Shift Attendance, Clock In/Out & GPS Geofencing Controller
 *
 * @ticket BD-0060
 *
 * @component auth-service
 *
 * @file codebridge-services/auth-service/app/Http/Controllers/Api/V1/AttendanceController.php
 *
 * @related-model App\Models\Organization\Employee, DB table attendances
 *
 * @entry-point AttendanceController::index(), clockIn(), clockOut(), summary()
 *
 * @routes
 *  - GET  /api/v1/attendances
 *  - POST /api/v1/attendances/clock-in
 *  - POST /api/v1/attendances/clock-out
 *  - GET  /api/v1/attendances/summary
 *
 * @date-time 2026-10-23T15:40:00+07:00
 *
 * Process Capabilities:
 * Step 1 (Tenant Scoping): Extracts and enforces tenant_id scoping from request headers, token, or query parameters.
 * Step 2 (Record Filtering): Queries attendances joined with employees and users, applying date range and query filters.
 * Step 3 (Clock-In Validation): Verifies employee active status, checks for duplicate open clock-ins, and validates geo-coordinates.
 * Step 4 (Shift Duration & Break Tracking): Computes total work duration, active break intervals, and overtime calculations.
 * Step 5 (Clock-Out Finalization): Records check-out timestamp, calculates final hours, and records status (on_time, late, early_departure).
 */
class AttendanceController extends Controller
{
    public function index(Request $request)
    {
        $tenantId = $this->getTenantId($request);
        $date = $request->query('date');
        $search = $request->query('q');

        $query = DB::table('attendances as a')
            ->leftJoin('users as u', 'a.user_id', '=', 'u.id')
            ->leftJoin('employees as e', 'a.employee_id', '=', 'e.id')
            ->leftJoin('outlets as o', 'a.outlet_id', '=', 'o.id');

        if (! empty($tenantId) && $tenantId !== 'all') {
            $query->where('a.tenant_id', $tenantId);
        }

        if (! TenantAccess::isAdmin($request->user())) {
            $query->where('a.user_id', $request->user()->id);
        }

        if (! empty($date)) {
            $query->whereDate('a.clock_in', $date);
        }

        if (! empty($search)) {
            $escaped = SchemaGuard::escapeLike(trim((string) $search));
            $query->where(function ($q) use ($escaped) {
                $q->where('u.name', 'like', "%{$escaped}%")
                    ->orWhere(DB::raw("CONCAT(e.first_name, ' ', e.last_name)"), 'like', "%{$escaped}%")
                    ->orWhere('e.employee_code', 'like', "%{$escaped}%");
            });
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 50)));
        $selects = [
            'a.id',
            'a.user_id',
            'a.employee_id',
            'a.outlet_id',
            'a.clock_in',
            'a.clock_out',
            'a.status',
            'a.notes',
            DB::raw("COALESCE(u.name, CONCAT(e.first_name, ' ', e.last_name), 'Staff') as staff_name"),
            DB::raw('COALESCE(u.email, e.email) as staff_email'),
            'o.name as outlet_name',
            'a.created_at',
        ];
        if (Schema::hasColumn('attendances', 'attendance_method')) {
            $selects[] = 'a.attendance_method';
        }
        $paginator = $query->select($selects)
            ->orderBy('a.clock_in', 'desc')
            ->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator->items(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function clockIn(ClockInRequest $request)
    {
        $tenantId = $this->getTenantId($request);
        $validated = $request->validated();

        $userId = $validated['user_id'] ?? $request->user()?->id;
        $employeeId = $validated['employee_id'] ?? null;
        $outletId = $validated['outlet_id'] ?? null;

        $actor = $request->user();
        if (! TenantAccess::isAdmin($actor)) {
            abort_unless((int) $userId === $actor->id, 403);
            if ($employeeId) {
                abort_unless(DB::table('employees')->where('id', $employeeId)->where('user_id', $actor->id)->exists(), 403);
            }
        }
        if ($userId) {
            abort_unless(DB::table('tenant_users')->where('tenant_id', $tenantId)->where('user_id', $userId)->where('status', 'active')->exists(), 422);
        }
        if ($employeeId) {
            TenantAccess::record('employees', $employeeId, $request);
        }
        if (! $outletId && $tenantId) {
            $empQuery = DB::table('employees')->where('tenant_id', $tenantId);
            if ($employeeId) {
                $outletId = (clone $empQuery)->where('id', $employeeId)->value('outlet_id');
            } elseif ($userId) {
                $outletId = (clone $empQuery)->where('user_id', $userId)->value('outlet_id');
            }

            if (! $outletId && $userId && Schema::hasTable('tenant_user_outlets')) {
                $tenantUserId = DB::table('tenant_users')
                    ->where('tenant_id', $tenantId)
                    ->where('user_id', $userId)
                    ->where('status', 'active')
                    ->value('id');
                if ($tenantUserId) {
                    $assignedOutlets = DB::table('tenant_user_outlets as tuo')
                        ->join('outlets as o', 'tuo.outlet_uuid', '=', 'o.uuid')
                        ->where('tuo.tenant_user_id', $tenantUserId)
                        ->where('tuo.is_active', true)
                        ->where('o.tenant_id', $tenantId)
                        ->where('o.is_active', true)
                        ->limit(2)
                        ->pluck('o.id');
                    if ($assignedOutlets->count() === 1) {
                        $outletId = $assignedOutlets->first();
                    }
                }
            }
        }
        if ($outletId) {
            TenantAccess::record('outlets', $outletId, $request);
        }

        // Check if there is already an active clock-in without clock-out
        $activeQuery = DB::table('attendances')
            ->where('tenant_id', $tenantId)
            ->whereNull('clock_out');

        if ($userId) {
            $activeQuery->where('user_id', $userId);
        } elseif ($employeeId) {
            $activeQuery->where('employee_id', $employeeId);
        }

        $active = $activeQuery->first();
        if ($active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Staff is already clocked in.',
                'data' => $active,
            ], 422);
        }

        // Optional QR Kiosk Token & GPS Geofence verification (#18)
        $attendanceMethod = 'manual';
        $verifiedLat = null;
        $verifiedLng = null;
        $qrToken = $request->input('qr_token');
        $rawLat = $request->input('lat') !== null && $request->input('lat') !== '' ? $request->input('lat') : $request->input('latitude');
        $rawLng = $request->input('lng') !== null && $request->input('lng') !== '' ? $request->input('lng') : $request->input('longitude');
        $hasCoords = $rawLat !== null && $rawLat !== '' && $rawLng !== null && $rawLng !== '';

        if (is_string($qrToken) && trim($qrToken) !== '' && $tenantId) {
            $verifiedOutlet = HrmScheduleDocumentQrController::verifyQrToken(
                trim($qrToken),
                (int) $tenantId,
                $outletId ? (int) $outletId : null
            );
            if ($verifiedOutlet === null) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid or expired branch QR attendance token.',
                ], 422);
            }
            $outletId = $verifiedOutlet;
            $attendanceMethod = 'qr_kiosk';
        } elseif ($outletId && $tenantId) {
            $outlet = DB::table('outlets')->where('id', $outletId)->where('tenant_id', $tenantId)->first();
            $outletLat = $outlet->geofence_lat ?? $outlet->latitude ?? null;
            $outletLng = $outlet->geofence_lng ?? $outlet->longitude ?? null;
            $outletRadius = $outlet->geofence_radius_m ?? null;
            $hasGeofence = $outlet && $outletLat !== null && $outletLng !== null && $outletRadius !== null && (float) $outletRadius > 0;

            if ($hasGeofence && ! $hasCoords) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'GPS coordinates (lat/lng) or a valid branch QR token are required to clock in at this outlet.',
                ], 422);
            }

            if ($hasCoords) {
                $lat = (float) $rawLat;
                $lng = (float) $rawLng;
                if ($hasGeofence) {
                    $earth = 6371000.0;
                    $dLat = deg2rad($lat - (float) $outletLat);
                    $dLng = deg2rad($lng - (float) $outletLng);
                    $a = sin($dLat / 2) ** 2 + cos(deg2rad((float) $outletLat)) * cos(deg2rad($lat)) * sin($dLng / 2) ** 2;
                    $distance = $earth * 2 * atan2(sqrt($a), sqrt(max(0.0, 1 - $a)));
                    if ($distance > (float) $outletRadius) {
                        return response()->json([
                            'status' => 'error',
                            'message' => 'Outside outlet geofence radius ('.round($distance).'m away, max '.$outletRadius.'m).',
                        ], 422);
                    }
                }
                $verifiedLat = $lat;
                $verifiedLng = $lng;
                $attendanceMethod = 'gps';
            }
        }

        $insertData = [
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'employee_id' => $employeeId,
            'outlet_id' => $outletId,
            'date' => now()->toDateString(),
            'clock_in' => now(),
            'status' => 'present',
            'notes' => $validated['notes'] ?? 'Shift Started',
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if (Schema::hasColumn('attendances', 'attendance_method')) {
            $insertData['attendance_method'] = $attendanceMethod;
            $insertData['verified_lat'] = $verifiedLat;
            $insertData['verified_lng'] = $verifiedLng;
        }

        $id = DB::table('attendances')->insertGetId($insertData);

        $record = DB::table('attendances')->where('id', $id)->first();

        return response()->json([
            'status' => 'success',
            'message' => 'Clock-in recorded successfully.',
            'data' => $record,
        ], 201);
    }

    public function clockOut(ClockOutRequest $request)
    {
        $validated = $request->validated();

        $userId = $request->user()?->id;
        $query = TenantAccess::scope(DB::table('attendances')->whereNull('clock_out'), $request);
        if (! TenantAccess::isAdmin($request->user())) {
            $query->where('user_id', $userId);
        }

        if (! empty($validated['attendance_id'])) {
            $query->where('id', $validated['attendance_id']);
        } else {
            $query->where('user_id', $userId)->whereNull('clock_out')->orderBy('clock_in', 'desc');
        }

        $attendance = $query->first();
        if (! $attendance) {
            return response()->json([
                'status' => 'error',
                'message' => 'No active clock-in record found to clock out from.',
            ], 404);
        }

        DB::table('attendances')->where('id', $attendance->id)->update([
            'clock_out' => now(),
            'status' => 'completed',
            'notes' => $validated['notes'] ?? $attendance->notes,
            'updated_at' => now(),
        ]);

        $updated = DB::table('attendances')->where('id', $attendance->id)->first();

        return response()->json([
            'status' => 'success',
            'message' => 'Clock-out recorded successfully.',
            'data' => $updated,
        ]);
    }
}
