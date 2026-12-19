<?php

namespace App\Http\Controllers\SmokeTest;

use App\Http\Controllers\Controller;
use App\Services\SmokeTest\SmokeWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;

abstract class SmokeController extends Controller
{
    public function __construct(protected SmokeWorkflow $workflow) {}

    protected function respond(mixed $data, int $status = 200): JsonResponse
    {
        $meta = [];
        if ($data instanceof LengthAwarePaginator) {
            $meta = ['page' => $data->currentPage(), 'last_page' => $data->lastPage(), 'total' => $data->total(), 'per_page' => $data->perPage()];
            $data = $data->items();
        }

        return $this->successResponse($data, statusCode: $status, headers: ['Cache-Control' => 'private, no-store'], meta: $meta, extra: ['request_id' => request()->header('X-Request-ID')]);
    }

    protected function audit(string $event, string $type, int $id, array $metadata = []): void
    {
        abort_unless($this->recordAuditLog('smoke.'.$event, 'smoke-tests', $type, (string) $id, $metadata), 500, 'Could not save audit record.');
    }
}
