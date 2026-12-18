<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: Organization-8-15 - Billing (#8), Branch Switch (#9), Domains (#11), Staff Transfer (#12), Multi-Store Policy (#13), API Keys/Webhooks (#14), Data Export (#15)
 */

namespace App\Http\Controllers\Organization;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class OrganizationSuiteController extends Controller
{
    private function requireTenantId(Request $request): int
    {
        $user = $request->user();
        abort_unless($user, 401);
        $tid = (int) ($user->tenant_id ?? 0);
        abort_if($tid <= 0, 403, 'A specific tenant workspace is required.');

        return $tid;
    }

    // -------------------------------------------------------------------------
    // #8 Subscription Billing Invoices & Plan Upgrade
    // -------------------------------------------------------------------------

    public function listBillingInvoices(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $rows = DB::table('tenant_billing_invoices')
            ->where('tenant_id', $tid)
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function upgradePlan(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $v = $request->validate([
            'plan_id' => ['required', 'integer'],
            'payment_method' => ['sometimes', 'in:khqr,card,bank'],
        ]);

        $plan = DB::table('subscription_plans')->where('id', (int) $v['plan_id'])->first();
        abort_unless($plan, 404, 'Subscription plan not found.');

        $actor = $request->user();
        $price = round((float) ($plan->price ?? 0), 2);
        $invNum = 'SUB-'.now()->format('Ym').'-'.strtoupper(Str::random(5));

        $invoice = DB::transaction(function () use ($tid, $plan, $v, $price, $invNum, $actor) {
            $status = $price <= 0 ? 'paid' : 'pending';
            $id = DB::table('tenant_billing_invoices')->insertGetId([
                'tenant_id' => $tid,
                'plan_id' => $plan->id,
                'invoice_number' => $invNum,
                'plan_name' => (string) $plan->name,
                'amount' => $price,
                'currency' => strtoupper((string) ($plan->currency ?? 'USD')),
                'payment_method' => $v['payment_method'] ?? 'khqr',
                'status' => $status,
                'paid_at' => $status === 'paid' ? now() : null,
                'created_by' => $actor?->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($status === 'paid' && Schema::hasColumn('tenants', 'subscription_plan_id')) {
                DB::table('tenants')->where('id', $tid)->update([
                    'subscription_plan_id' => $plan->id,
                    'updated_at' => now(),
                ]);
            }

            return DB::table('tenant_billing_invoices')->where('id', $id)->where('tenant_id', $tid)->first();
        });

        return response()->json(['status' => 'success', 'data' => $invoice], 201);
    }

    // -------------------------------------------------------------------------
    // #9 Multi-Branch Active Outlet Context Switcher
    // -------------------------------------------------------------------------

    public function switchOutlet(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $v = $request->validate(['outlet_id' => ['required', 'integer']]);

        $outlet = DB::table('outlets')
            ->where('id', (int) $v['outlet_id'])
            ->where('tenant_id', $tid)
            ->first();
        abort_unless($outlet, 404, 'Outlet not found in your organization.');

        $user = $request->user();
        DB::table('users')
            ->where('id', $user->id)
            ->where('tenant_id', $tid)
            ->update(['outlet_id' => $outlet->id, 'updated_at' => now()]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'outlet_id' => $outlet->id,
                'outlet_name' => $outlet->name,
                'outlet_code' => $outlet->code,
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // #11 Custom Domain & White-Label Portal Mapping
    // -------------------------------------------------------------------------

    public function listDomains(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);

        return response()->json([
            'status' => 'success',
            'data' => DB::table('tenant_domains')->where('tenant_id', $tid)->orderByDesc('id')->get(),
        ]);
    }

    public function storeDomain(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $v = $request->validate([
            'domain' => ['required', 'string', 'max:253', 'regex:/^(?:[a-zA-Z0-9-]+\.)+[a-zA-Z]{2,}$/'],
        ]);

        $domain = strtolower(trim($v['domain']));
        abort_if(DB::table('tenant_domains')->where('domain', $domain)->exists(), 422, 'Domain is already registered.');

        $id = DB::table('tenant_domains')->insertGetId([
            'tenant_id' => $tid,
            'domain' => $domain,
            'cname_target' => 'cname.codebridges.cloud',
            'verification_token' => 'cb-verify-'.Str::random(24),
            'is_verified' => false,
            'ssl_status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('tenant_domains')->where('id', $id)->where('tenant_id', $tid)->first()], 201);
    }

    public function verifyDomain(Request $request, int $id): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $row = DB::table('tenant_domains')->where('id', $id)->where('tenant_id', $tid)->first();
        abort_unless($row, 404, 'Domain not found.');

        $records = @dns_get_record($row->domain, DNS_CNAME) ?: [];
        $matched = false;
        foreach ($records as $rec) {
            if (isset($rec['target']) && strtolower(rtrim((string) $rec['target'], '.')) === strtolower($row->cname_target)) {
                $matched = true;
                break;
            }
        }

        if ($matched) {
            DB::table('tenant_domains')->where('id', $id)->where('tenant_id', $tid)->update([
                'is_verified' => true,
                'ssl_status' => 'active',
                'verified_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return response()->json([
            'status' => 'success',
            'verified' => $matched,
            'message' => $matched ? 'Domain CNAME verified and SSL active.' : "CNAME record pointing to {$row->cname_target} was not detected yet.",
            'data' => DB::table('tenant_domains')->where('id', $id)->where('tenant_id', $tid)->first(),
        ]);
    }

    public function destroyDomain(Request $request, int $id): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $deleted = DB::table('tenant_domains')->where('id', $id)->where('tenant_id', $tid)->delete();
        abort_unless($deleted > 0, 404, 'Domain not found.');

        return response()->json(['status' => 'success', 'message' => 'Domain removed.']);
    }

    // -------------------------------------------------------------------------
    // #12 Cross-Branch Staff Transfer
    // -------------------------------------------------------------------------

    public function listStaffTransfers(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $rows = DB::table('org_staff_transfers')
            ->where('tenant_id', $tid)
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function transferStaff(Request $request, int $id): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $v = $request->validate([
            'user_id' => ['required', 'integer'],
            'effective_date' => ['required', 'date_format:Y-m-d'],
            'retain_role' => ['sometimes', 'boolean'],
            'new_role' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        $targetOutlet = DB::table('outlets')->where('id', $id)->where('tenant_id', $tid)->first();
        abort_unless($targetOutlet, 404, 'Target outlet not found in your organization.');

        $staff = DB::table('users')->where('id', (int) $v['user_id'])->where('tenant_id', $tid)->first();
        abort_unless($staff, 404, 'Staff member not found in your organization.');

        $retain = (bool) ($v['retain_role'] ?? true);
        $actor = $request->user();

        $transfer = DB::transaction(function () use ($tid, $id, $v, $staff, $retain, $actor) {
            $userUpdate = ['outlet_id' => $id, 'updated_at' => now()];
            if (! $retain && ! empty($v['new_role']) && ! in_array(strtolower($v['new_role']), ['super_admin', 'owner', 'organization_owner'], true)) {
                $userUpdate['role'] = strtolower(trim($v['new_role']));
            }
            DB::table('users')->where('id', $staff->id)->where('tenant_id', $tid)->update($userUpdate);

            if (Schema::hasTable('employees') && Schema::hasColumn('employees', 'outlet_id')) {
                DB::table('employees')
                    ->where('tenant_id', $tid)
                    ->where(fn ($q) => $q->where('user_id', $staff->id)->orWhere('email', $staff->email))
                    ->update(['outlet_id' => $id, 'updated_at' => now()]);
            }

            $trId = DB::table('org_staff_transfers')->insertGetId([
                'tenant_id' => $tid,
                'user_id' => $staff->id,
                'from_outlet_id' => $staff->outlet_id ?? null,
                'to_outlet_id' => $id,
                'effective_date' => $v['effective_date'],
                'retain_role' => $retain,
                'new_role' => $retain ? null : ($v['new_role'] ?? null),
                'notes' => $v['notes'] ?? null,
                'transferred_by' => $actor?->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table('org_staff_transfers')->where('id', $trId)->where('tenant_id', $tid)->first();
        });

        return response()->json(['status' => 'success', 'data' => $transfer], 201);
    }

    // -------------------------------------------------------------------------
    // #13 Multi-Store Enterprise Policy & 1-Click Prerequisite Activation
    // -------------------------------------------------------------------------

    public static function missingMultiStoreModules(int $tenantId): array
    {
        if (! Schema::hasTable('tenant_modules')) {
            return [];
        }
        $active = DB::table('tenant_modules')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->pluck('module_id')
            ->map(fn ($m) => strtolower((string) $m))
            ->all();

        $missing = [];
        if (! in_array('inventory', $active, true)) {
            $missing[] = 'inventory';
        }
        if (! in_array('hrm', $active, true)) {
            $missing[] = 'hrm';
        }

        return $missing;
    }

    public function getMultiStorePolicy(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $outletCount = DB::table('outlets')->where('tenant_id', $tid)->count();
        $missing = self::missingMultiStoreModules($tid);

        return response()->json([
            'status' => 'success',
            'data' => [
                'outlet_count' => $outletCount,
                'required_for_multi_store' => ['inventory', 'hrm'],
                'recommended_modules' => ['accounting'],
                'missing_modules' => $missing,
                'can_add_more_stores' => $outletCount === 0 || empty($missing),
            ],
        ]);
    }

    public function activateMultiStoreBundle(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $v = $request->validate(['include_financial' => ['sometimes', 'boolean']]);
        $modules = ['inventory', 'hrm'];
        if (! empty($v['include_financial'])) {
            $modules[] = 'accounting';
        }

        $actor = $request->user();
        foreach ($modules as $mod) {
            if (Schema::hasTable('platform_modules') && ! DB::table('platform_modules')->where('id', $mod)->exists()) {
                continue;
            }
            DB::table('tenant_modules')->insertOrIgnore([
                'tenant_id' => $tid,
                'module_id' => $mod,
                'is_active' => true,
                'activated_by' => $actor?->id,
                'activated_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('tenant_modules')
                ->where('tenant_id', $tid)
                ->where('module_id', $mod)
                ->update(['is_active' => true, 'updated_at' => now()]);
        }

        return $this->getMultiStorePolicy($request);
    }

    // -------------------------------------------------------------------------
    // #14 Tenant-Scoped Developer API Keys & Webhooks
    // -------------------------------------------------------------------------

    public function listApiKeys(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $keys = DB::table('org_api_keys')
            ->where('tenant_id', $tid)
            ->select(['id', 'name', 'key_prefix', 'scopes', 'last_used_at', 'expires_at', 'is_active', 'created_at'])
            ->orderByDesc('id')
            ->get();
        $webhooks = DB::table('org_webhooks')
            ->where('tenant_id', $tid)
            ->select(['id', 'url', 'events', 'is_active', 'created_at'])
            ->orderByDesc('id')
            ->get();

        return response()->json(['status' => 'success', 'data' => ['api_keys' => $keys, 'webhooks' => $webhooks]]);
    }

    public function storeApiKey(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $v = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'scopes' => ['sometimes', 'array'],
            'scopes.*' => ['string', 'max:60'],
            'expires_at' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $plain = 'cbk_live_'.Str::random(36);
        $prefix = substr($plain, 0, 14);
        $hash = hash('sha256', $plain);

        $id = DB::table('org_api_keys')->insertGetId([
            'tenant_id' => $tid,
            'name' => trim($v['name']),
            'key_prefix' => $prefix,
            'key_hash' => $hash,
            'scopes' => json_encode($v['scopes'] ?? ['read']),
            'expires_at' => $v['expires_at'] ?? null,
            'is_active' => true,
            'created_by' => $request->user()?->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => ['id' => $id, 'name' => trim($v['name']), 'key_prefix' => $prefix, 'plain_key' => $plain],
        ], 201);
    }

    public function destroyApiKey(Request $request, int $id): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $deleted = DB::table('org_api_keys')->where('id', $id)->where('tenant_id', $tid)->delete();
        abort_unless($deleted > 0, 404, 'API key not found.');

        return response()->json(['status' => 'success', 'message' => 'API key revoked.']);
    }

    public function storeWebhook(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $v = $request->validate([
            'url' => ['required', 'url:https', 'max:500'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', 'max:80'],
        ]);

        $host = (string) parse_url($v['url'], PHP_URL_HOST);
        $ip = $host !== '' ? gethostbyname($host) : '';
        abort_if(
            $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) && ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE),
            422,
            'Webhook URL must not point to a private or reserved network address.'
        );

        $secret = 'whsec_'.Str::random(32);
        $id = DB::table('org_webhooks')->insertGetId([
            'tenant_id' => $tid,
            'url' => $v['url'],
            'events' => json_encode(array_values(array_unique($v['events']))),
            'signing_secret_encrypted' => Crypt::encryptString($secret),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => ['id' => $id, 'url' => $v['url'], 'events' => $v['events'], 'signing_secret' => $secret],
        ], 201);
    }

    public function destroyWebhook(Request $request, int $id): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $deleted = DB::table('org_webhooks')->where('id', $id)->where('tenant_id', $tid)->delete();
        abort_unless($deleted > 0, 404, 'Webhook not found.');

        return response()->json(['status' => 'success', 'message' => 'Webhook deleted.']);
    }

    // -------------------------------------------------------------------------
    // #15 Workspace Full Data Export & Compliance Archive
    // -------------------------------------------------------------------------

    private function buildTenantSnapshot(int $tid): array
    {
        $snapshot = [
            'exported_at' => now()->toIso8601String(),
            'tenant_id' => $tid,
            'tenant' => DB::table('tenants')->where('id', $tid)->first(),
            'outlets' => DB::table('outlets')->where('tenant_id', $tid)->get(),
            'users' => DB::table('users')->where('tenant_id', $tid)->select(['id', 'name', 'email', 'role', 'outlet_id', 'is_active', 'created_at'])->get(),
            'modules' => Schema::hasTable('tenant_modules') ? DB::table('tenant_modules')->where('tenant_id', $tid)->get() : [],
        ];

        foreach (['departments', 'employees', 'customers', 'suppliers', 'roles'] as $tbl) {
            if (Schema::hasTable($tbl) && Schema::hasColumn($tbl, 'tenant_id')) {
                $snapshot[$tbl] = DB::table($tbl)->where('tenant_id', $tid)->limit(2000)->get();
            }
        }

        return $snapshot;
    }

    public function listExports(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);

        return response()->json([
            'status' => 'success',
            'data' => DB::table('tenant_data_exports')->where('tenant_id', $tid)->orderByDesc('id')->limit(50)->get(),
        ]);
    }

    public function createExport(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $snap = $this->buildTenantSnapshot($tid);
        $count = 0;
        foreach (['outlets', 'users', 'modules', 'departments', 'employees', 'customers', 'suppliers', 'roles'] as $k) {
            $count += is_countable($snap[$k] ?? []) ? count($snap[$k]) : 0;
        }

        $ref = 'EXP-'.now()->format('Ymd').'-'.strtoupper(Str::random(5));
        $id = DB::table('tenant_data_exports')->insertGetId([
            'tenant_id' => $tid,
            'reference' => $ref,
            'format' => 'json',
            'status' => 'ready',
            'record_count' => $count,
            'requested_by' => $request->user()?->id,
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('tenant_data_exports')->where('id', $id)->where('tenant_id', $tid)->first()], 201);
    }

    public function downloadExport(Request $request, int $id): Response
    {
        $tid = $this->requireTenantId($request);
        $row = DB::table('tenant_data_exports')->where('id', $id)->where('tenant_id', $tid)->first();
        abort_unless($row, 404, 'Export archive not found.');

        $json = json_encode($this->buildTenantSnapshot($tid), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?: '{}';

        return response($json, 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$row->reference}.json\"",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
