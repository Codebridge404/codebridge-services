<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: Organization-8-15 - Billing (#8), Branch Switch (#9), Domains (#11), Staff Transfer (#12), Multi-Store Policy (#13), API Keys/Webhooks (#14), Data Export (#15)
 */

namespace App\Http\Controllers\Organization;

use App\Http\Controllers\Controller;
use App\Http\Requests\Organization\UpdateApprovalRulesRequest;
use App\Models\Organization\Outlet;
use App\Services\OrganizationApprovalRules;
use App\Services\UserAuthorizationService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class OrganizationSuiteController extends Controller
{
    private const ALLOWED_API_SCOPES = [
        'read',
        'write',
        'outlets:read',
        'outlets:write',
        'staff:read',
        'staff:write',
        'billing:read',
        'orders:read',
        'orders:write',
        'inventory:read',
        'inventory:write',
        'customers:read',
        'customers:write',
        'webhooks:manage',
    ];

    private const ALLOWED_WEBHOOK_EVENTS = [
        'outlet.created',
        'outlet.updated',
        'outlet.deleted',
        'staff.created',
        'staff.updated',
        'staff.transferred',
        'billing.upgraded',
        'billing.invoice_paid',
        'domain.verified',
        'export.completed',
    ];

    private function requireTenantId(Request $request): int
    {
        $user = $request->user();
        abort_unless($user !== null, 401);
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

        $plan = DB::table('subscription_plans')->where('id', (int) $v['plan_id'])->where('is_active', true)->first();
        abort_unless($plan !== null, 404, 'Active subscription plan not found.');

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

            if ($status === 'paid' && Schema::hasTable('tenant_subscriptions')) {
                DB::table('tenant_subscriptions')->where('tenant_id', $tid)->where('status', 'active')->update([
                    'status' => 'superseded',
                    'updated_at' => now(),
                ]);
                DB::table('tenant_subscriptions')->insert([
                    'uuid' => (string) Str::uuid(),
                    'tenant_id' => $tid,
                    'plan_id' => $plan->id,
                    'plan_name' => (string) $plan->name,
                    'status' => 'active',
                    'agreed_price' => $price,
                    'price' => $price,
                    'currency' => strtoupper((string) ($plan->currency ?? 'USD')),
                    'billing_cycle' => (string) ($plan->billing_cycle ?? 'monthly'),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return DB::table('tenant_billing_invoices')->where('id', $id)->where('tenant_id', $tid)->first();
        });

        $this->recordAuditLog(
            'org.billing.plan_upgraded',
            'organization',
            'tenant_billing_invoices',
            (string) $invoice->id,
            ['plan_id' => $plan->id, 'amount' => $price, 'status' => $invoice->status],
            null,
            $actor?->id,
            $actor?->name,
            $tid
        );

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
            ->where('is_active', true)
            ->first();
        abort_unless($outlet !== null, 404, 'Active outlet not found in your organization.');

        $user = $request->user();
        $isSuperAdmin = UserAuthorizationService::isSuperAdmin($user);
        $tenantUser = DB::table('tenant_users')
            ->where('tenant_id', $tid)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->first();
        if (! $isSuperAdmin) {
            abort_unless($tenantUser !== null, 403, 'Active workspace membership required.');
        }

        $isAdmin = $isSuperAdmin
            || DB::table('user_roles as ur')
                ->join('roles as r', 'ur.role_id', '=', 'r.id')
                ->where('ur.user_id', $user->id)
                ->where('ur.tenant_id', $tid)
                ->where('ur.is_active', true)
                ->whereIn('r.slug', ['organization', 'organization_owner', 'owner', 'admin', 'tenant_admin'])
                ->exists();

        if (! $isAdmin) {
            if (! Schema::hasTable('tenant_user_outlets') || empty($outlet->uuid)) {
                abort(403, 'You are not assigned to this outlet.');
            }
            $assigned = DB::table('tenant_user_outlets')
                ->where('tenant_user_id', $tenantUser->id)
                ->where('outlet_uuid', $outlet->uuid)
                ->where('is_active', true)
                ->exists();
            abort_unless($assigned, 403, 'You are not assigned to this outlet.');
        }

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
        abort_if(
            $domain === 'codebridges.cloud' || str_ends_with($domain, '.codebridges.cloud'),
            422,
            'Reserved platform domain cannot be registered.'
        );
        abort_if(DB::table('tenant_domains')->where('domain', $domain)->exists(), 422, 'Domain is already registered.');

        try {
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
        } catch (UniqueConstraintViolationException) {
            abort(422, 'Domain is already registered.');
        }

        $actor = $request->user();
        $this->recordAuditLog('org.domain.added', 'organization', 'tenant_domains', (string) $id, ['domain' => $domain], null, $actor?->id, $actor?->name, $tid);

        return response()->json(['status' => 'success', 'data' => DB::table('tenant_domains')->where('id', $id)->where('tenant_id', $tid)->first()], 201);
    }

    public function verifyDomain(Request $request, int $id): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $row = DB::table('tenant_domains')->where('id', $id)->where('tenant_id', $tid)->first();
        abort_unless($row !== null, 404, 'Domain not found.');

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
                'ssl_status' => 'provisioning',
                'verified_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $actor = $request->user();
        $this->recordAuditLog('org.domain.verified', 'organization', 'tenant_domains', (string) $id, ['domain' => $row->domain, 'verified' => $matched], null, $actor?->id, $actor?->name, $tid);

        return response()->json([
            'status' => 'success',
            'verified' => $matched,
            'message' => $matched ? 'Domain CNAME verified; SSL certificate provisioning.' : "CNAME record pointing to {$row->cname_target} was not detected yet.",
            'data' => DB::table('tenant_domains')->where('id', $id)->where('tenant_id', $tid)->first(),
        ]);
    }

    public function destroyDomain(Request $request, int $id): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $deleted = DB::table('tenant_domains')->where('id', $id)->where('tenant_id', $tid)->delete();
        abort_unless($deleted > 0, 404, 'Domain not found.');

        $actor = $request->user();
        $this->recordAuditLog('org.domain.deleted', 'organization', 'tenant_domains', (string) $id, null, null, $actor?->id, $actor?->name, $tid);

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

        $targetOutlet = DB::table('outlets')->where('id', $id)->where('tenant_id', $tid)->where('is_active', true)->first();
        abort_unless($targetOutlet !== null, 404, 'Target outlet not found in your organization.');

        $tenantUser = DB::table('tenant_users as tu')
            ->join('users as u', 'tu.user_id', '=', 'u.id')
            ->where('tu.tenant_id', $tid)
            ->where('tu.user_id', (int) $v['user_id'])
            ->select(['tu.id as tenant_user_id', 'u.id as user_id', 'u.email'])
            ->first();
        abort_unless($tenantUser !== null, 404, 'Staff member not found in your organization.');

        $retain = (bool) ($v['retain_role'] ?? true);
        $allowedRoles = ['employee', 'cashier', 'inventory_clerk', 'accountant', 'supervisor', 'meeting_organizer'];
        $cleanRole = ! $retain && isset($v['new_role']) ? strtolower(trim((string) $v['new_role'])) : null;
        if ($cleanRole !== null && $cleanRole !== '') {
            abort_unless(in_array($cleanRole, $allowedRoles, true), 403, 'Target role is not permitted for cross-branch transfer.');
        }

        $actor = $request->user();

        $transfer = DB::transaction(function () use ($tid, $id, $v, $tenantUser, $targetOutlet, $retain, $cleanRole, $actor) {
            if (Schema::hasTable('tenant_user_outlets') && ! empty($targetOutlet->uuid)) {
                DB::table('tenant_user_outlets')
                    ->where('tenant_user_id', $tenantUser->tenant_user_id)
                    ->update(['is_active' => false, 'updated_at' => now()]);
                DB::table('tenant_user_outlets')->insertOrIgnore([
                    'tenant_user_id' => $tenantUser->tenant_user_id,
                    'outlet_uuid' => $targetOutlet->uuid,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('tenant_user_outlets')
                    ->where('tenant_user_id', $tenantUser->tenant_user_id)
                    ->where('outlet_uuid', $targetOutlet->uuid)
                    ->update(['is_active' => true, 'updated_at' => now()]);
            }

            if ($cleanRole !== null && $cleanRole !== '' && Schema::hasTable('roles') && Schema::hasTable('user_roles')) {
                $roleId = DB::table('roles')
                    ->where(fn ($q) => $q->where('tenant_id', $tid)->orWhereNull('tenant_id'))
                    ->where('slug', $cleanRole)
                    ->value('id');
                if ($roleId) {
                    DB::table('user_roles')->where('tenant_id', $tid)->where('user_id', $tenantUser->user_id)->update(['is_active' => false, 'updated_at' => now()]);
                    DB::table('user_roles')->insertOrIgnore([
                        'tenant_id' => $tid,
                        'user_id' => $tenantUser->user_id,
                        'role_id' => $roleId,
                        'is_active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    DB::table('user_roles')->where('tenant_id', $tid)->where('user_id', $tenantUser->user_id)->where('role_id', $roleId)->update(['is_active' => true, 'updated_at' => now()]);
                }
            }

            $fromOutletId = null;
            if (Schema::hasTable('employees') && Schema::hasColumn('employees', 'outlet_id')) {
                $empQuery = DB::table('employees')
                    ->where('tenant_id', $tid)
                    ->where(function ($q) use ($tenantUser) {
                        $q->where('user_id', $tenantUser->user_id);
                        if (filled($tenantUser->email)) {
                            $q->orWhere('email', $tenantUser->email);
                        }
                    });
                $fromOutletId = (clone $empQuery)->value('outlet_id');
                $empQuery->update(['outlet_id' => $id, 'updated_at' => now()]);
            }

            $trId = DB::table('org_staff_transfers')->insertGetId([
                'tenant_id' => $tid,
                'user_id' => $tenantUser->user_id,
                'from_outlet_id' => $fromOutletId,
                'to_outlet_id' => $id,
                'effective_date' => $v['effective_date'],
                'retain_role' => $retain,
                'new_role' => $retain ? null : $cleanRole,
                'notes' => $v['notes'] ?? null,
                'transferred_by' => $actor?->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table('org_staff_transfers')->where('id', $trId)->where('tenant_id', $tid)->first();
        });

        $this->recordAuditLog(
            'org.staff.transferred',
            'organization',
            'org_staff_transfers',
            (string) $transfer->id,
            ['user_id' => $tenantUser->user_id, 'to_outlet_id' => $id, 'effective_date' => $v['effective_date']],
            null,
            $actor?->id,
            $actor?->name,
            $tid
        );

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
        if (! array_intersect(['inventory-suite', 'inventory'], $active)) {
            $missing[] = 'inventory-suite';
        }
        if (! array_intersect(['staff-hrm', 'hrm'], $active)) {
            $missing[] = 'staff-hrm';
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
        $modules = ['inventory-suite', 'staff-hrm'];
        if (! empty($v['include_financial'])) {
            $modules[] = 'financial-management';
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

        $this->recordAuditLog(
            'org.policy.multi_store_activated',
            'organization',
            'tenant_modules',
            (string) $tid,
            ['modules' => $modules],
            null,
            $actor?->id,
            $actor?->name,
            $tid
        );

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
            'scopes.*' => ['string', 'max:60', Rule::in(self::ALLOWED_API_SCOPES)],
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

        $actor = $request->user();
        $this->recordAuditLog(
            'org.api_key.created',
            'organization',
            'org_api_keys',
            (string) $id,
            ['name' => trim($v['name']), 'key_prefix' => $prefix, 'scopes' => $v['scopes'] ?? ['read']],
            null,
            $actor?->id,
            $actor?->name,
            $tid
        );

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

        $actor = $request->user();
        $this->recordAuditLog('org.api_key.deleted', 'organization', 'org_api_keys', (string) $id, null, null, $actor?->id, $actor?->name, $tid);

        return response()->json(['status' => 'success', 'message' => 'API key revoked.']);
    }

    public function storeWebhook(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $v = $request->validate([
            'url' => ['required', 'url:https', 'max:500'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', 'max:80', Rule::in(self::ALLOWED_WEBHOOK_EVENTS)],
        ]);

        $host = trim((string) parse_url($v['url'], PHP_URL_HOST), '[]');
        $port = parse_url($v['url'], PHP_URL_PORT);
        abort_if($port !== null && (int) $port !== 443, 422, 'Webhook URL must use standard HTTPS port 443.');
        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } elseif ($host !== '') {
            foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $rec) {
                if (! empty($rec['ip'])) {
                    $ips[] = $rec['ip'];
                }
                if (! empty($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }
        abort_if(empty($ips), 422, 'Webhook hostname could not be resolved.');
        foreach ($ips as $ip) {
            abort_if(
                ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE),
                422,
                'Webhook URL must not point to a private or reserved network address.'
            );
        }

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

        $actor = $request->user();
        $this->recordAuditLog(
            'org.webhook.created',
            'organization',
            'org_webhooks',
            (string) $id,
            ['url' => $v['url'], 'events' => array_values(array_unique($v['events']))],
            null,
            $actor?->id,
            $actor?->name,
            $tid
        );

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

        $actor = $request->user();
        $this->recordAuditLog('org.webhook.deleted', 'organization', 'org_webhooks', (string) $id, null, null, $actor?->id, $actor?->name, $tid);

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
            'tenant' => DB::table('tenants')->where('id', $tid)->select(['id', 'uuid', 'name', 'slug', 'client_tier', 'status', 'created_at'])->first(),
            'outlets' => DB::table('outlets')->where('tenant_id', $tid)->select(['id', 'uuid', 'name', 'code', 'business_type', 'is_active', 'created_at'])->get(),
            'users' => DB::table('tenant_users as tu')
                ->join('users as u', 'tu.user_id', '=', 'u.id')
                ->where('tu.tenant_id', $tid)
                ->select(['u.id', 'u.name', 'u.email', 'tu.status', 'u.is_active', 'tu.joined_at'])
                ->get(),
            'modules' => Schema::hasTable('tenant_modules') ? DB::table('tenant_modules')->where('tenant_id', $tid)->select(['module_id', 'is_active', 'activated_at'])->get() : [],
        ];

        $allowCols = [
            'departments' => ['id', 'name', 'created_at'],
            'roles' => ['id', 'name', 'slug', 'is_system'],
        ];
        foreach ($allowCols as $tbl => $cols) {
            if (Schema::hasTable($tbl) && Schema::hasColumn($tbl, 'tenant_id')) {
                $existing = array_values(array_filter($cols, fn ($c) => Schema::hasColumn($tbl, $c)));
                if (! empty($existing)) {
                    $snapshot[$tbl] = DB::table($tbl)->where('tenant_id', $tid)->select($existing)->limit(2000)->get();
                }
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

        $json = json_encode($snap, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?: '{}';
        $filePath = "org-exports/tenant-{$tid}/export-{$id}.enc";
        Storage::disk('local')->put($filePath, Crypt::encryptString($json));
        if (Schema::hasColumn('tenant_data_exports', 'file_path')) {
            DB::table('tenant_data_exports')
                ->where('id', $id)
                ->where('tenant_id', $tid)
                ->update(['file_path' => $filePath, 'updated_at' => now()]);
        }

        $actor = $request->user();
        $this->recordAuditLog(
            'org.export.created',
            'organization',
            'tenant_data_exports',
            (string) $id,
            ['reference' => $ref, 'record_count' => $count],
            null,
            $actor?->id,
            $actor?->name,
            $tid
        );

        return response()->json(['status' => 'success', 'data' => DB::table('tenant_data_exports')->where('id', $id)->where('tenant_id', $tid)->first()], 201);
    }

    public function downloadExport(Request $request, int $id): Response
    {
        $tid = $this->requireTenantId($request);
        $row = DB::table('tenant_data_exports')->where('id', $id)->where('tenant_id', $tid)->first();
        abort_unless($row !== null, 404, 'Export archive not found.');

        $filePath = $row->file_path ?? null;
        if (! is_string($filePath) || $filePath === '' || ! Storage::disk('local')->exists($filePath)) {
            abort(410, 'Export archive file is no longer available.');
        }

        try {
            $json = Crypt::decryptString((string) Storage::disk('local')->get($filePath));
        } catch (\Throwable) {
            abort(410, 'Export archive could not be decrypted.');
        }

        return response($json, 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$row->reference}.json\"",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // -------------------------------------------------------------------------
    // #17 Organization Onboarding Progress Checklist
    // -------------------------------------------------------------------------

    public function onboardingStatus(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $tenant = DB::table('tenants')->where('id', $tid)->first();
        abort_unless($tenant !== null, 404, 'Tenant not found.');

        $outletsCount = DB::table('outlets')->where('tenant_id', $tid)->count();
        $staffCount = DB::table('tenant_users')->where('tenant_id', $tid)->where('status', 'active')->count();
        $hasInvitation = DB::table('user_invitations')->where('tenant_id', $tid)
            ->whereNull('accepted_at')->where('expires_at', '>', now())->exists();
        $modulesCount = DB::table('tenant_modules')->where('tenant_id', $tid)->where('is_active', true)->count();
        $hoursConfigured = Schema::hasTable('outlet_operating_hours')
            && DB::table('outlet_operating_hours')->where('tenant_id', $tid)->exists();
        $profileComplete = ! empty($tenant->name) && ! empty($tenant->currency) && (! empty($tenant->email) || ! empty($tenant->phone));

        $steps = [
            ['key' => 'company_profile', 'label' => 'Complete company profile & currency', 'completed' => $profileComplete, 'href' => '/organization/profile'],
            ['key' => 'first_outlet', 'label' => 'Create at least one branch/outlet', 'completed' => $outletsCount > 0, 'href' => '/organization/outlets'],
            ['key' => 'enable_modules', 'label' => 'Activate subscribed modules', 'completed' => $modulesCount > 0, 'href' => '/organization/modules'],
            ['key' => 'invite_staff', 'label' => 'Add or invite workspace staff', 'completed' => $staffCount > 1 || $hasInvitation, 'href' => '/organization/staff'],
            ['key' => 'operating_hours', 'label' => 'Configure branch operating hours', 'completed' => $hoursConfigured, 'href' => '/organization/outlets'],
        ];

        $completedCount = count(array_filter($steps, fn (array $s) => $s['completed']));
        $totalCount = count($steps);

        return response()->json([
            'status' => 'success',
            'data' => [
                'completed_count' => $completedCount,
                'total_count' => $totalCount,
                'completion_pct' => (int) round(($completedCount / $totalCount) * 100),
                'is_complete' => $completedCount === $totalCount,
                'steps' => $steps,
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // #18 Multi-Branch Operating Hours & Holiday Closure Calendar
    // -------------------------------------------------------------------------

    public function getOutletHours(Request $request, string $id): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $outlet = $this->findOwnedOutlet($tid, $id);

        $record = DB::table('outlet_operating_hours')
            ->where('tenant_id', $tid)
            ->where('outlet_id', $outlet->id)
            ->first();

        $defaultHours = [
            'mon' => ['is_open' => true, 'open_time' => '08:00', 'close_time' => '21:00'],
            'tue' => ['is_open' => true, 'open_time' => '08:00', 'close_time' => '21:00'],
            'wed' => ['is_open' => true, 'open_time' => '08:00', 'close_time' => '21:00'],
            'thu' => ['is_open' => true, 'open_time' => '08:00', 'close_time' => '21:00'],
            'fri' => ['is_open' => true, 'open_time' => '08:00', 'close_time' => '21:00'],
            'sat' => ['is_open' => true, 'open_time' => '08:00', 'close_time' => '21:00'],
            'sun' => ['is_open' => true, 'open_time' => '09:00', 'close_time' => '20:00'],
        ];

        return response()->json([
            'status' => 'success',
            'data' => [
                'outlet_id' => (int) $outlet->id,
                'outlet_uuid' => $outlet->uuid,
                'timezone' => $record?->timezone ?? 'Asia/Phnom_Penh',
                'weekly_hours' => $record ? (json_decode((string) $record->weekly_hours, true) ?: $defaultHours) : $defaultHours,
                'holiday_closures' => $record && $record->holiday_closures ? (json_decode((string) $record->holiday_closures, true) ?: []) : [],
            ],
        ]);
    }

    public function updateOutletHours(Request $request, string $id): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $outlet = $this->findOwnedOutlet($tid, $id);
        $this->authorize('update', $outlet);

        $validated = $request->validate([
            'timezone' => ['required', 'string', 'timezone', 'max:64'],
            'weekly_hours' => ['required', 'array'],
            'weekly_hours.*.is_open' => ['required', 'boolean'],
            'weekly_hours.*.open_time' => ['nullable', 'date_format:H:i'],
            'weekly_hours.*.close_time' => ['nullable', 'date_format:H:i'],
            'holiday_closures' => ['nullable', 'array', 'max:100'],
            'holiday_closures.*.date' => ['required', 'date_format:Y-m-d'],
            'holiday_closures.*.name' => ['required', 'string', 'max:120'],
            'holiday_closures.*.is_closed' => ['nullable', 'boolean'],
        ]);

        $days = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
        $weeklyHours = [];
        foreach ($days as $day) {
            if (! isset($validated['weekly_hours'][$day])) {
                return response()->json(['status' => 'error', 'message' => "Missing weekly_hours entry for {$day}."], 422);
            }
            $weeklyHours[$day] = [
                'is_open' => (bool) $validated['weekly_hours'][$day]['is_open'],
                'open_time' => $validated['weekly_hours'][$day]['open_time'] ?? '08:00',
                'close_time' => $validated['weekly_hours'][$day]['close_time'] ?? '21:00',
            ];
        }

        $actor = $request->user();
        DB::table('outlet_operating_hours')->updateOrInsert(
            ['tenant_id' => $tid, 'outlet_id' => $outlet->id],
            [
                'timezone' => $validated['timezone'],
                'weekly_hours' => json_encode($weeklyHours),
                'holiday_closures' => json_encode($validated['holiday_closures'] ?? []),
                'updated_by' => $actor?->id,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        $this->recordAuditLog('org.outlet_hours.updated', 'organization', 'outlet_operating_hours', (string) $outlet->id, ['timezone' => $validated['timezone']], null, $actor?->id, $actor?->name, $tid);

        return $this->getOutletHours($request, $id);
    }

    // -------------------------------------------------------------------------
    // #19 Unified Multi-Step Approval Workflow Rules Matrix
    // -------------------------------------------------------------------------

    public function getApprovalRules(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $rules = app(OrganizationApprovalRules::class)->saved($tid);

        return response()->json([
            'status' => 'success',
            'configured' => $rules !== [],
            'data' => $rules ?: OrganizationApprovalRules::SUGGESTED,
        ]);
    }

    public function updateApprovalRules(UpdateApprovalRulesRequest $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $validated = $request->validated();

        $rules = array_map(fn (array $r) => [
            'domain' => $r['domain'],
            'min_amount' => round((float) $r['min_amount'], 2),
            'required_role' => $r['required_role'],
            'require_dual_approval' => (bool) ($r['require_dual_approval'] ?? false),
        ], $validated['rules']);

        $actor = $request->user();
        DB::table('organization_approval_rules')->updateOrInsert(
            ['tenant_id' => $tid],
            [
                'rules_json' => json_encode($rules),
                'updated_by' => $actor?->id,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        $this->recordAuditLog('org.approval_rules.updated', 'organization', 'organization_approval_rules', (string) $tid, ['count' => count($rules)], null, $actor?->id, $actor?->name, $tid);

        return response()->json(['status' => 'success', 'data' => $rules]);
    }

    // -------------------------------------------------------------------------
    // #20 Branded Document Template Builder
    // -------------------------------------------------------------------------

    public function getDocumentTemplates(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $record = DB::table('organization_document_templates')->where('tenant_id', $tid)->first();

        $defaults = [
            'letterhead_title' => null,
            'footer_text' => 'Thank you for your business!',
            'tax_id_label' => 'VAT TIN',
            'language' => 'bilingual',
            'paper_size' => '80mm',
            'show_logo' => true,
            'show_qr_code' => true,
        ];

        return response()->json([
            'status' => 'success',
            'data' => $record ? array_merge($defaults, json_decode((string) $record->templates_json, true) ?: []) : $defaults,
        ]);
    }

    public function updateDocumentTemplates(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $validated = $request->validate([
            'letterhead_title' => ['nullable', 'string', 'max:160'],
            'footer_text' => ['nullable', 'string', 'max:500'],
            'tax_id_label' => ['nullable', 'string', 'max:60'],
            'language' => ['required', 'in:en,km,bilingual'],
            'paper_size' => ['required', 'in:58mm,80mm,a4'],
            'show_logo' => ['nullable', 'boolean'],
            'show_qr_code' => ['nullable', 'boolean'],
        ]);

        $actor = $request->user();
        DB::table('organization_document_templates')->updateOrInsert(
            ['tenant_id' => $tid],
            [
                'templates_json' => json_encode($validated),
                'updated_by' => $actor?->id,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        $this->recordAuditLog('org.document_templates.updated', 'organization', 'organization_document_templates', (string) $tid, ['language' => $validated['language'], 'paper_size' => $validated['paper_size']], null, $actor?->id, $actor?->name, $tid);

        return response()->json(['status' => 'success', 'data' => $validated]);
    }

    // -------------------------------------------------------------------------
    // #21 Automated Scheduled Executive Reports & Email Digest
    // -------------------------------------------------------------------------

    public function listScheduledReports(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $rows = DB::table('organization_scheduled_reports')
            ->where('tenant_id', $tid)
            ->orderByDesc('id')
            ->get()
            ->map(function ($row) {
                $row->recipients = json_decode((string) $row->recipients, true) ?: [];
                $row->outlet_ids = $row->outlet_ids ? (json_decode((string) $row->outlet_ids, true) ?: []) : [];
                $row->is_active = (bool) $row->is_active;

                return $row;
            });

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function storeScheduledReport(Request $request): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:160', 'not_regex:/[\r\n]/'],
            'report_type' => ['required', 'in:executive_kpi,sales_summary,inventory_alerts,staff_attendance'],
            'frequency' => ['required', 'in:daily,weekly,monthly'],
            'day_of_week' => ['nullable', 'integer', 'min:0', 'max:6'],
            'send_time' => ['nullable', 'date_format:H:i'],
            'recipients' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'recipients.*' => ['required', 'email:rfc'],
            'outlet_ids' => ['nullable', 'array', 'list'],
            'outlet_ids.*' => ['integer', 'min:1', 'distinct'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        if (! empty($validated['outlet_ids'])) {
            $ownedCount = DB::table('outlets')->where('tenant_id', $tid)->whereIn('id', $validated['outlet_ids'])->count();
            if ($ownedCount !== count(array_unique($validated['outlet_ids']))) {
                return response()->json(['status' => 'error', 'message' => 'One or more outlets do not belong to this workspace.'], 422);
            }
        }

        $actor = $request->user();
        $id = DB::table('organization_scheduled_reports')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tid,
            'name' => $validated['name'],
            'report_type' => $validated['report_type'],
            'frequency' => $validated['frequency'],
            'day_of_week' => $validated['frequency'] === 'weekly' ? ($validated['day_of_week'] ?? 1) : null,
            'send_time' => $validated['send_time'] ?? '08:00',
            'recipients' => json_encode(array_values(array_unique($validated['recipients']))),
            'outlet_ids' => ! empty($validated['outlet_ids']) ? json_encode(array_map('intval', $validated['outlet_ids'])) : null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'created_by' => $actor?->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->recordAuditLog('org.scheduled_report.created', 'organization', 'organization_scheduled_reports', (string) $id, ['report_type' => $validated['report_type']], null, $actor?->id, $actor?->name, $tid);

        $row = DB::table('organization_scheduled_reports')->where('tenant_id', $tid)->where('id', $id)->first();
        $row->recipients = json_decode((string) $row->recipients, true) ?: [];
        $row->outlet_ids = $row->outlet_ids ? (json_decode((string) $row->outlet_ids, true) ?: []) : [];
        $row->is_active = (bool) $row->is_active;

        return response()->json(['status' => 'success', 'data' => $row], 201);
    }

    public function destroyScheduledReport(Request $request, string $id): JsonResponse
    {
        $tid = $this->requireTenantId($request);
        $query = DB::table('organization_scheduled_reports')->where('tenant_id', $tid);
        $row = ctype_digit($id) ? $query->where('id', (int) $id)->first() : $query->where('uuid', $id)->first();
        abort_unless($row !== null, 404, 'Scheduled report not found.');

        DB::table('organization_scheduled_reports')->where('tenant_id', $tid)->where('id', $row->id)->delete();

        $actor = $request->user();
        $this->recordAuditLog('org.scheduled_report.deleted', 'organization', 'organization_scheduled_reports', (string) $row->id, ['name' => $row->name], null, $actor?->id, $actor?->name, $tid);

        return response()->json(['status' => 'success', 'message' => 'Scheduled report deleted.']);
    }

    private function findOwnedOutlet(int $tenantId, string $identifier): Outlet
    {
        $query = Outlet::query()->where('tenant_id', $tenantId);
        $outlet = ctype_digit($identifier)
            ? $query->where('id', (int) $identifier)->first()
            : $query->where('uuid', $identifier)->first();
        abort_unless($outlet !== null, 404, 'Outlet not found in this workspace.');

        return $outlet;
    }
}
