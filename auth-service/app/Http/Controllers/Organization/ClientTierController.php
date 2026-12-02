<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-02
 * Task: Dynamic Client Tiers CRUD Controller
 */

namespace App\Http\Controllers\Organization;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ClientTierController extends Controller
{
    /**
     * List all client tiers (Super Admin).
     * GET /api/v1/super-admin/client-tiers
     */
    public function index(Request $request)
    {
        $query = DB::table('client_tiers')->orderBy('sort_order')->orderBy('name');
        if ($request->boolean('active_only', false)) {
            $query->where('is_active', true);
        }

        $tiers = $query->get();

        return response()->json([
            'success' => true,
            'data' => $tiers,
        ]);
    }

    /**
     * Create a new client tier.
     * POST /api/v1/super-admin/client-tiers
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:60', 'unique:client_tiers,code'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'default_max_outlets' => ['required', 'integer', 'min:1'],
            'default_max_registers' => ['required', 'integer', 'min:1'],
            'default_max_users' => ['required', 'integer', 'min:1'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $code = Str::slug($validated['code'] ?? $validated['name'], '_');
        if (DB::table('client_tiers')->where('code', $code)->exists()) {
            $code .= '_'.Str::lower(Str::random(4));
        }

        $id = DB::table('client_tiers')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'code' => $code,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'default_max_outlets' => $validated['default_max_outlets'],
            'default_max_registers' => $validated['default_max_registers'],
            'default_max_users' => $validated['default_max_users'],
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Client tier created successfully.',
            'data' => DB::table('client_tiers')->find($id),
        ], 201);
    }

    /**
     * Update an existing client tier by numeric ID or UUID.
     * PUT/PATCH /api/v1/super-admin/client-tiers/{id}
     */
    public function update(Request $request, string $id)
    {
        $tier = $this->findTier($id);
        if (! $tier) {
            return response()->json(['success' => false, 'message' => 'Client tier not found.'], 404);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'default_max_outlets' => ['sometimes', 'required', 'integer', 'min:1'],
            'default_max_registers' => ['sometimes', 'required', 'integer', 'min:1'],
            'default_max_users' => ['sometimes', 'required', 'integer', 'min:1'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        DB::table('client_tiers')->where('id', $tier->id)->update([
            'name' => $validated['name'] ?? $tier->name,
            'description' => array_key_exists('description', $validated) ? $validated['description'] : $tier->description,
            'default_max_outlets' => $validated['default_max_outlets'] ?? $tier->default_max_outlets,
            'default_max_registers' => $validated['default_max_registers'] ?? $tier->default_max_registers,
            'default_max_users' => $validated['default_max_users'] ?? $tier->default_max_users,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $tier->is_active,
            'sort_order' => $validated['sort_order'] ?? $tier->sort_order,
            'updated_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Client tier updated successfully.',
            'data' => DB::table('client_tiers')->find($tier->id),
        ]);
    }

    /**
     * Delete a client tier by numeric ID or UUID.
     * DELETE /api/v1/super-admin/client-tiers/{id}
     */
    public function destroy(string $id)
    {
        $tier = $this->findTier($id);
        if (! $tier) {
            return response()->json(['success' => false, 'message' => 'Client tier not found.'], 404);
        }

        DB::table('client_tiers')->where('id', $tier->id)->delete();

        return response()->json([
            'success' => true,
            'message' => 'Client tier deleted successfully.',
        ]);
    }

    protected function findTier(string $identifier): ?object
    {
        return DB::table('client_tiers')
            ->where(fn ($q) => ctype_digit($identifier) ? $q->where('id', (int) $identifier) : $q->where('uuid', $identifier))
            ->first();
    }
}
