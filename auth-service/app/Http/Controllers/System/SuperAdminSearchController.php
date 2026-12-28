<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-27
 * Task: Platform Operator Control Plane & Internal Staff RBAC
 */

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Services\InternalOperationsService;
use App\Services\UserAuthorizationService;
use App\Support\SchemaGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SuperAdminSearchController extends Controller
{
    public function __construct(
        protected InternalOperationsService $operationsClient
    ) {}

    /**
     * Global Super Admin Omni-Search across tenants, users, outlets, invoices, and API clients.
     * GET /api/v1/super-admin/search?q=...&limit=5
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        if (! UserAuthorizationService::hasPlatformPermission($actor, 'platform.dashboard.view')) {
            return response()->json([
                'success' => false,
                'code' => 'FORBIDDEN',
                'message' => 'Platform control plane authorization required.',
            ], 403);
        }

        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $query = trim((string) $validated['q']);
        if (mb_strlen($query) < 2) {
            return response()->json([
                'success' => false,
                'message' => 'Search query must be at least 2 characters.',
            ], 422);
        }

        $limit = (int) ($validated['limit'] ?? 5);
        $like = SchemaGuard::containsLikePattern($query);
        $permissions = $this->resolvePermissions($actor);

        $results = [
            'tenants' => [],
            'users' => [],
            'outlets' => [],
            'invoices' => [],
            'api_clients' => [],
        ];

        if ($this->canSearchType($permissions, 'platform.search.tenants') && SchemaGuard::hasTable('tenants')) {
            $results['tenants'] = DB::table('tenants')
                ->where(function ($q) use ($like) {
                    $q->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(slug) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(company_code) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(uuid) LIKE ? ESCAPE '!'", [$like]);
                })
                ->orderBy('name')
                ->limit($limit)
                ->get(['id', 'uuid', 'name', 'slug', 'status', 'client_tier'])
                ->map(fn ($row) => [
                    'id' => (string) ($row->uuid ?? $row->id),
                    'numeric_id' => (int) $row->id,
                    'name' => (string) $row->name,
                    'slug' => (string) ($row->slug ?? ''),
                    'status' => (string) ($row->status ?? 'active'),
                    'client_tier' => (string) ($row->client_tier ?? 'free'),
                ])
                ->values()
                ->all();
        }

        if ($this->canSearchType($permissions, 'platform.search.users') && SchemaGuard::hasTable('users')) {
            $results['users'] = DB::table('users')
                ->where(function ($q) use ($like) {
                    $q->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(uuid) LIKE ? ESCAPE '!'", [$like]);
                })
                ->orderBy('name')
                ->limit($limit)
                ->get(['id', 'uuid', 'name', 'email', 'tenant_id', 'is_active'])
                ->map(fn ($row) => [
                    'id' => (string) ($row->uuid ?? $row->id),
                    'numeric_id' => (int) $row->id,
                    'name' => (string) $row->name,
                    'email' => (string) $row->email,
                    'tenant_id' => isset($row->tenant_id) ? (int) $row->tenant_id : null,
                    'is_active' => (bool) $row->is_active,
                ])
                ->values()
                ->all();
        }

        if ($this->canSearchType($permissions, 'platform.search.outlets') && SchemaGuard::hasTable('outlets')) {
            $results['outlets'] = DB::table('outlets as o')
                ->leftJoin('tenants as t', 't.id', '=', 'o.tenant_id')
                ->where(function ($q) use ($like) {
                    $q->whereRaw("LOWER(o.name) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(o.code) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(o.uuid) LIKE ? ESCAPE '!'", [$like]);
                })
                ->orderBy('o.name')
                ->limit($limit)
                ->get(['o.id', 'o.uuid', 'o.name', 'o.code', 'o.is_active', 't.name as tenant_name'])
                ->map(fn ($row) => [
                    'id' => (string) ($row->uuid ?? $row->id),
                    'numeric_id' => (int) $row->id,
                    'name' => (string) $row->name,
                    'code' => (string) ($row->code ?? ''),
                    'tenant_name' => $row->tenant_name !== null ? (string) $row->tenant_name : null,
                    'is_active' => (bool) $row->is_active,
                ])
                ->values()
                ->all();
        }

        if ($this->canSearchType($permissions, 'platform.search.invoices')) {
            $invoices = [];
            if (SchemaGuard::hasTable('store_credit_invoices')) {
                $invoices = DB::table('store_credit_invoices')
                    ->where(function ($q) use ($like) {
                        $q->whereRaw("LOWER(invoice_number) LIKE ? ESCAPE '!'", [$like])
                            ->orWhereRaw("LOWER(payment_reference) LIKE ? ESCAPE '!'", [$like])
                            ->orWhereRaw("LOWER(uuid) LIKE ? ESCAPE '!'", [$like]);
                    })
                    ->orderByDesc('id')
                    ->limit($limit)
                    ->get(['id', 'uuid', 'invoice_number', 'amount', 'status', 'tenant_id'])
                    ->map(fn ($row) => [
                        'id' => (string) ($row->uuid ?? $row->id),
                        'numeric_id' => (int) $row->id,
                        'invoice_number' => (string) $row->invoice_number,
                        'amount' => (float) $row->amount,
                        'status' => (string) $row->status,
                        'tenant_id' => isset($row->tenant_id) ? (int) $row->tenant_id : null,
                        'source' => 'auth-service',
                    ])
                    ->values()
                    ->all();
            }

            $opsInvoices = $this->fetchOperationsInvoices($query, $limit);
            $results['invoices'] = array_slice(array_merge($invoices, $opsInvoices), 0, $limit);
        }

        if ($this->canSearchType($permissions, 'platform.search.api_clients') && SchemaGuard::hasTable('api_clients')) {
            $results['api_clients'] = DB::table('api_clients')
                ->where(function ($q) use ($like) {
                    $q->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(client_type) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(uuid) LIKE ? ESCAPE '!'", [$like]);
                })
                ->orderBy('name')
                ->limit($limit)
                ->get(['id', 'uuid', 'name', 'client_type', 'is_active'])
                ->map(fn ($row) => [
                    'id' => (string) ($row->uuid ?? $row->id),
                    'numeric_id' => (int) $row->id,
                    'name' => (string) $row->name,
                    'client_type' => (string) $row->client_type,
                    'is_active' => (bool) $row->is_active,
                ])
                ->values()
                ->all();
        }

        return response()->json([
            'success' => true,
            'data' => $results,
            'meta' => [
                'query' => $query,
                'limit_per_type' => $limit,
            ],
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function resolvePermissions($actor): array
    {
        if (! empty($actor->exists) && ! empty($actor->id)) {
            $context = UserAuthorizationService::resolveAuthorizationContext($actor, null, null, false);

            return $context['permissions'] ?? ['*'];
        }

        return ['*'];
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function canSearchType(array $permissions, string $permission): bool
    {
        return in_array('*', $permissions, true) || in_array($permission, $permissions, true);
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * Fetch matching POS sales/invoices from operations-service over internal HTTP.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchOperationsInvoices(string $query, int $limit): array
    {
        $response = $this->operationsClient->get('internal/search', [
            'q' => $query,
            'limit' => $limit,
        ]);

        if ($response && $response->successful()) {
            $posInvoices = $response->json('data.pos_invoices');

            return is_array($posInvoices) ? $posInvoices : [];
        }

        return [];
    }
}
