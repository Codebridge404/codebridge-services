<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-17
 * Task: HRM-Phase-2 - Shift Scheduling (#7), HR Document Vault (#8), and Rotating QR Attendance (#18)
 */

namespace App\Http\Controllers\Hrm;

use App\Http\Controllers\Controller;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HrmScheduleDocumentQrController extends Controller
{
    private function requireTenantId(Request $request): ?int
    {
        $tid = $this->getTenantId($request);

        return ($tid !== null && $tid !== '' && $tid !== 'all') ? (int) $tid : null;
    }

    // -------------------------------------------------------------------------
    // Shift Scheduling (#7)
    // -------------------------------------------------------------------------

    public function listSchedules(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $from = $request->query('from') ?: now()->startOfWeek()->toDateString();
        $to = $request->query('to') ?: now()->endOfWeek()->toDateString();
        $outletId = $request->query('outlet_id');
        $employeeId = $request->query('employee_id');

        $rows = DB::table('hrm_shift_schedules as s')
            ->join('employees as e', 's.employee_id', '=', 'e.id')
            ->leftJoin('outlets as o', 's.outlet_id', '=', 'o.id')
            ->where('s.tenant_id', $tenantId)
            ->whereBetween('s.shift_date', [$from, $to])
            ->when($outletId, fn ($q) => $q->where('s.outlet_id', (int) $outletId))
            ->when($employeeId, fn ($q) => $q->where('s.employee_id', (int) $employeeId))
            ->orderBy('s.shift_date')
            ->orderBy('s.start_time')
            ->select(['s.*', 'e.first_name', 'e.last_name', 'e.employee_code', 'o.name as outlet_name'])
            ->get()
            ->map(function ($r) {
                $r->employee_name = trim(($r->first_name ?? '').' '.($r->last_name ?? ''));
                unset($r->first_name, $r->last_name);

                return $r;
            });

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function storeSchedule(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $validated = $request->validate([
            'employee_id' => ['required', 'integer'],
            'outlet_id' => ['nullable', 'integer'],
            'shift_date' => ['required', 'date'],
            'start_time' => ['nullable', 'string', 'max:10'],
            'end_time' => ['nullable', 'string', 'max:10'],
            'shift_name' => ['sometimes', 'string', 'max:80'],
            'is_rest_day' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:400'],
        ]);

        if (! DB::table('employees')->where('id', $validated['employee_id'])->where('tenant_id', $tenantId)->exists()) {
            return response()->json(['status' => 'error', 'message' => 'Employee not found in this organization.'], 404);
        }

        if (! empty($validated['outlet_id']) && ! DB::table('outlets')->where('id', $validated['outlet_id'])->where('tenant_id', $tenantId)->exists()) {
            return response()->json(['status' => 'error', 'message' => 'Outlet not found in this organization.'], 422);
        }

        $date = Carbon::parse($validated['shift_date'])->toDateString();
        $isRest = (bool) ($validated['is_rest_day'] ?? false);
        $start = $isRest ? null : ($validated['start_time'] ?? '08:00');
        $end = $isRest ? null : ($validated['end_time'] ?? '17:00');

        if (! $isRest && $start && $end && $end <= $start) {
            return response()->json(['status' => 'error', 'message' => 'Shift end_time must be after start_time.'], 422);
        }

        // Overlap check for same employee on same date
        $conflict = DB::table('hrm_shift_schedules')
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $validated['employee_id'])
            ->where('shift_date', $date)
            ->when(! $isRest && $start && $end, function ($q) use ($start, $end) {
                $q->where(function ($sub) use ($start, $end) {
                    $sub->where('is_rest_day', true)
                        ->orWhere(fn ($ov) => $ov->where('start_time', '<', $end)->where('end_time', '>', $start));
                });
            })
            ->exists();

        if ($conflict) {
            return response()->json(['status' => 'error', 'message' => 'Employee already has an overlapping shift or rest day on this date.'], 422);
        }

        $now = now();
        $id = DB::table('hrm_shift_schedules')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'employee_id' => $validated['employee_id'],
            'outlet_id' => $validated['outlet_id'] ?? null,
            'shift_date' => $date,
            'start_time' => $start,
            'end_time' => $end,
            'shift_name' => $isRest ? 'Rest Day' : ($validated['shift_name'] ?? 'Regular Shift'),
            'is_rest_day' => $isRest,
            'notes' => $validated['notes'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('hrm_shift_schedules')->find($id)], 201);
    }

    public function updateSchedule(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $existing = DB::table('hrm_shift_schedules')->where('id', $id)->where('tenant_id', $tenantId)->first();
        if (! $existing) {
            return response()->json(['status' => 'error', 'message' => 'Schedule not found.'], 404);
        }

        $validated = $request->validate([
            'start_time' => ['nullable', 'string', 'max:10'],
            'end_time' => ['nullable', 'string', 'max:10'],
            'shift_name' => ['sometimes', 'string', 'max:80'],
            'is_rest_day' => ['sometimes', 'boolean'],
            'outlet_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:400'],
        ]);

        if (! empty($validated['outlet_id']) && ! DB::table('outlets')->where('id', $validated['outlet_id'])->where('tenant_id', $tenantId)->exists()) {
            return response()->json(['status' => 'error', 'message' => 'Outlet not found in this organization.'], 422);
        }

        $isRest = array_key_exists('is_rest_day', $validated) ? (bool) $validated['is_rest_day'] : (bool) $existing->is_rest_day;
        $start = $isRest ? null : (array_key_exists('start_time', $validated) ? $validated['start_time'] : $existing->start_time);
        $end = $isRest ? null : (array_key_exists('end_time', $validated) ? $validated['end_time'] : $existing->end_time);

        if (! $isRest && $start && $end && $end <= $start) {
            return response()->json(['status' => 'error', 'message' => 'Shift end_time must be after start_time.'], 422);
        }

        $conflict = DB::table('hrm_shift_schedules')
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $existing->employee_id)
            ->where('shift_date', $existing->shift_date)
            ->where('id', '!=', $id)
            ->when(! $isRest && $start && $end, function ($q) use ($start, $end) {
                $q->where(function ($sub) use ($start, $end) {
                    $sub->where('is_rest_day', true)
                        ->orWhere(fn ($ov) => $ov->where('start_time', '<', $end)->where('end_time', '>', $start));
                });
            })
            ->exists();

        if ($conflict) {
            return response()->json(['status' => 'error', 'message' => 'Employee already has an overlapping shift or rest day on this date.'], 422);
        }

        $updateData = array_merge($validated, [
            'is_rest_day' => $isRest,
            'start_time' => $start,
            'end_time' => $end,
            'updated_at' => now(),
        ]);

        DB::table('hrm_shift_schedules')->where('id', $id)->where('tenant_id', $tenantId)->update($updateData);

        return response()->json(['status' => 'success', 'data' => DB::table('hrm_shift_schedules')->find($id)]);
    }

    public function destroySchedule(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $deleted = DB::table('hrm_shift_schedules')->where('id', $id)->where('tenant_id', $tenantId)->delete();
        if (! $deleted) {
            return response()->json(['status' => 'error', 'message' => 'Schedule not found.'], 404);
        }

        return response()->json(['status' => 'success', 'message' => 'Schedule deleted.']);
    }

    // -------------------------------------------------------------------------
    // Rotating Branch QR Token (#18)
    // -------------------------------------------------------------------------

    public static function generateQrToken(int $tenantId, int $outletId, int $bucket): string
    {
        $secret = (string) config('app.key');
        $payload = "{$tenantId}:{$outletId}:{$bucket}";
        $sig = hash_hmac('sha256', $payload, $secret);

        return rtrim(strtr(base64_encode("{$payload}:{$sig}"), '+/', '-_'), '=');
    }

    public static function verifyQrToken(string $token, int $tenantId, ?int $expectedOutletId = null): ?int
    {
        $decoded = base64_decode(strtr($token, '-_', '+/'), true);
        if (! $decoded) {
            return null;
        }
        $parts = explode(':', $decoded);
        if (count($parts) !== 4) {
            return null;
        }
        [$tId, $oId, $bucket, $sig] = $parts;
        if ((int) $tId !== $tenantId) {
            return null;
        }
        if ($expectedOutletId !== null && (int) $oId !== $expectedOutletId) {
            return null;
        }
        $currentBucket = (int) floor(time() / 300);
        if (abs($currentBucket - (int) $bucket) > 1) {
            return null;
        }
        $expected = hash_hmac('sha256', "{$tId}:{$oId}:{$bucket}", (string) config('app.key'));

        return hash_equals($expected, $sig) ? (int) $oId : null;
    }

    public function outletAttendanceQr(Request $request, int $outletId): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $outlet = DB::table('outlets')->where('id', $outletId)->where('tenant_id', $tenantId)->first();
        if (! $outlet) {
            return response()->json(['status' => 'error', 'message' => 'Outlet not found.'], 404);
        }

        $bucket = (int) floor(time() / 300);
        $token = self::generateQrToken($tenantId, $outletId, $bucket);
        $expiresAt = Carbon::createFromTimestamp(($bucket + 1) * 300)->toIso8601String();

        $svg = null;
        try {
            $renderer = new ImageRenderer(new RendererStyle(220), new SvgImageBackEnd);
            $writer = new Writer($renderer);
            $svg = $writer->writeString($token);
        } catch (\Throwable) {
            $svg = null;
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'outlet_id' => $outletId,
                'outlet_name' => $outlet->name,
                'token' => $token,
                'qr_svg' => $svg,
                'expires_at' => $expiresAt,
                'geofence' => [
                    'latitude' => $outlet->latitude ?? null,
                    'longitude' => $outlet->longitude ?? null,
                    'radius_m' => $outlet->geofence_radius_m ?? null,
                ],
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // HR Documents & Contract Vault (#8)
    // -------------------------------------------------------------------------

    private function resolveDisk(): string
    {
        $preferred = (string) config('filesystems.hrm_disk', 's3');
        if ($preferred === 's3' && ! empty(config('filesystems.disks.s3.bucket')) && ! empty(config('filesystems.disks.s3.key'))) {
            return 's3';
        }

        return 'local';
    }

    public function listDocuments(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $employeeId = $request->query('employee_id');
        $category = $request->query('category');
        $today = now()->startOfDay();
        $soon = $today->copy()->addDays(30);

        $rows = DB::table('hrm_documents as d')
            ->join('employees as e', 'd.employee_id', '=', 'e.id')
            ->where('d.tenant_id', $tenantId)
            ->when($employeeId, fn ($q) => $q->where('d.employee_id', (int) $employeeId))
            ->when($category, fn ($q) => $q->where('d.category', $category))
            ->orderByDesc('d.created_at')
            ->select(['d.*', 'e.first_name', 'e.last_name', 'e.employee_code'])
            ->get()
            ->map(function ($r) use ($today, $soon) {
                $r->employee_name = trim(($r->first_name ?? '').' '.($r->last_name ?? ''));
                unset($r->first_name, $r->last_name);
                $exp = $r->expires_at ? Carbon::parse($r->expires_at)->startOfDay() : null;
                $r->is_expired = $exp ? $exp->lt($today) : false;
                $r->expiring_soon = $exp ? ($exp->gte($today) && $exp->lte($soon)) : false;

                return $r;
            });

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function storeDocument(Request $request): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $validated = $request->validate([
            'employee_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:180'],
            'category' => ['required', 'in:contract,national_id,passport,work_permit,certificate,other'],
            'file' => ['required', 'file', 'max:10240', 'mimes:pdf,png,jpg,jpeg,webp,doc,docx'],
            'expires_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        if (! DB::table('employees')->where('id', $validated['employee_id'])->where('tenant_id', $tenantId)->exists()) {
            return response()->json(['status' => 'error', 'message' => 'Employee not found.'], 404);
        }

        $file = $request->file('file');
        $disk = $this->resolveDisk();
        $uuid = (string) Str::uuid();
        $guessedExt = strtolower((string) ($file->guessExtension() ?: $file->extension() ?: 'bin'));
        $ext = preg_replace('/[^a-z0-9]/', '', $guessedExt) ?: 'bin';
        $path = "hrm/tenant-{$tenantId}/emp-{$validated['employee_id']}/{$uuid}.{$ext}";

        try {
            Storage::disk($disk)->putFileAs(dirname($path), $file, basename($path));
        } catch (\Throwable) {
            $disk = 'local';
            Storage::disk($disk)->putFileAs(dirname($path), $file, basename($path));
        }

        $now = now();
        $id = DB::table('hrm_documents')->insertGetId([
            'uuid' => $uuid,
            'tenant_id' => $tenantId,
            'employee_id' => $validated['employee_id'],
            'title' => trim($validated['title']),
            'category' => $validated['category'],
            'file_path' => $path,
            'disk' => $disk,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
            'file_size' => (int) $file->getSize(),
            'expires_at' => ! empty($validated['expires_at']) ? Carbon::parse($validated['expires_at'])->toDateString() : null,
            'uploaded_by' => $request->user()?->id,
            'notes' => $validated['notes'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->recordAuditLog('hrm.document.uploaded', 'hrm', 'hrm_documents', (string) $id, ['category' => $validated['category']], null, $request->user()?->id, $request->user()?->name, $tenantId);

        return response()->json(['status' => 'success', 'data' => DB::table('hrm_documents')->find($id)], 201);
    }

    public function downloadDocument(Request $request, int $id): StreamedResponse|JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $doc = DB::table('hrm_documents')->where('id', $id)->where('tenant_id', $tenantId)->first();
        if (! $doc) {
            return response()->json(['status' => 'error', 'message' => 'Document not found.'], 404);
        }

        $disk = $doc->disk ?: 'local';
        if (! Storage::disk($disk)->exists($doc->file_path)) {
            return response()->json(['status' => 'error', 'message' => 'Stored file is unavailable.'], 404);
        }

        return Storage::disk($disk)->download($doc->file_path, $doc->original_name);
    }

    public function destroyDocument(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireTenantId($request);
        if (! $tenantId) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 403);
        }

        $doc = DB::table('hrm_documents')->where('id', $id)->where('tenant_id', $tenantId)->first();
        if (! $doc) {
            return response()->json(['status' => 'error', 'message' => 'Document not found.'], 404);
        }

        try {
            Storage::disk($doc->disk ?: 'local')->delete($doc->file_path);
        } catch (\Throwable) {
            // Ignore storage cleanup error
        }

        DB::table('hrm_documents')->where('id', $id)->delete();
        $this->recordAuditLog('hrm.document.deleted', 'hrm', 'hrm_documents', (string) $id, ['title' => $doc->title], null, $request->user()?->id, $request->user()?->name, $tenantId);

        return response()->json(['status' => 'success', 'message' => 'Document deleted.']);
    }
}
