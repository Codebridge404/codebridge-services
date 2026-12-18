<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-17
 * Task: Financial-Phase-1 - COA (#5), Double-Entry Journals (#6), Settings & Period Locks (#12)
 */

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\Finance\FinanceLedgerService;
use App\Traits\ResolvesTenantContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FinanceGlController extends Controller
{
    use ResolvesTenantContext;

    private function requireScopedTenant(Request $request): string
    {
        $tid = $this->getTenantId($request, true);
        abort_if(! $tid || $tid === 'all', 403, 'A specific tenant context is required for accounting operations.');

        return (string) $tid;
    }

    // -------------------------------------------------------------------------
    // #5 Chart of Accounts (COA)
    // -------------------------------------------------------------------------

    public function listAccounts(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $type = $request->query('type');
        $q = trim((string) $request->query('q', ''));
        $escapedQ = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);

        $rows = DB::table('finance_accounts')
            ->where('tenant_id', (int) $tenantId)
            ->when($type, fn ($qr) => $qr->where('type', $type))
            ->when($q !== '', fn ($qr) => $qr->where(fn ($sub) => $sub->where('code', 'like', "%{$escapedQ}%")->orWhere('name', 'like', "%{$escapedQ}%")->orWhere('name_km', 'like', "%{$escapedQ}%")))
            ->orderBy('code')
            ->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function importGdtPreset(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $inserted = FinanceLedgerService::importGdtCoaPreset($tenantId);

        return response()->json([
            'status' => 'success',
            'inserted' => $inserted,
            'data' => DB::table('finance_accounts')->where('tenant_id', (int) $tenantId)->orderBy('code')->get(),
        ]);
    }

    public function storeAccount(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:30'],
            'name' => ['required', 'string', 'max:160'],
            'name_km' => ['nullable', 'string', 'max:160'],
            'type' => ['required', 'in:asset,liability,equity,revenue,expense'],
            'normal_balance' => ['sometimes', 'in:debit,credit'],
            'parent_id' => ['nullable', 'integer'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        if (! empty($validated['parent_id'])) {
            abort_unless(
                DB::table('finance_accounts')->where('id', $validated['parent_id'])->where('tenant_id', (int) $tenantId)->exists(),
                422,
                'Parent account does not belong to this organization.'
            );
        }

        $exists = DB::table('finance_accounts')->where('tenant_id', (int) $tenantId)->where('code', trim($validated['code']))->exists();
        if ($exists) {
            return response()->json(['status' => 'error', 'message' => 'Account code already exists.'], 422);
        }

        $defaultNormal = in_array($validated['type'], ['asset', 'expense'], true) ? 'debit' : 'credit';
        $now = now();
        $id = DB::table('finance_accounts')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => (int) $tenantId,
            'parent_id' => $validated['parent_id'] ?? null,
            'code' => trim($validated['code']),
            'name' => trim($validated['name']),
            'name_km' => $validated['name_km'] ?? null,
            'type' => $validated['type'],
            'normal_balance' => $validated['normal_balance'] ?? $defaultNormal,
            'currency' => 'USD',
            'is_system' => false,
            'is_active' => true,
            'description' => $validated['description'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('finance_accounts')->where('id', $id)->where('tenant_id', (int) $tenantId)->first()], 201);
    }

    public function updateAccount(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $acc = DB::table('finance_accounts')->where('id', $id)->where('tenant_id', (int) $tenantId)->first();
        if (! $acc) {
            return response()->json(['status' => 'error', 'message' => 'Account not found.'], 404);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'name_km' => ['nullable', 'string', 'max:160'],
            'is_active' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        DB::table('finance_accounts')->where('id', $id)->where('tenant_id', (int) $tenantId)->update(array_merge($validated, ['updated_at' => now()]));

        return response()->json(['status' => 'success', 'data' => DB::table('finance_accounts')->where('id', $id)->where('tenant_id', (int) $tenantId)->first()]);
    }

    public function destroyAccount(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $acc = DB::table('finance_accounts')->where('id', $id)->where('tenant_id', (int) $tenantId)->first();
        if (! $acc) {
            return response()->json(['status' => 'error', 'message' => 'Account not found.'], 404);
        }
        if ($acc->is_system) {
            return response()->json(['status' => 'error', 'message' => 'System COA accounts cannot be deleted.'], 422);
        }
        if (DB::table('finance_journal_lines')->where('account_id', $id)->exists()) {
            return response()->json(['status' => 'error', 'message' => 'Cannot delete an account with posted journal lines.'], 422);
        }

        DB::table('finance_accounts')->where('id', $id)->where('tenant_id', (int) $tenantId)->delete();

        return response()->json(['status' => 'success', 'message' => 'Account deleted.']);
    }

    // -------------------------------------------------------------------------
    // #6 Double-Entry Journal Vouchers
    // -------------------------------------------------------------------------

    public function listJournals(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $status = $request->query('status');
        $from = $request->query('from');
        $to = $request->query('to');

        $journals = DB::table('finance_journals')
            ->where('tenant_id', (int) $tenantId)
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($from, fn ($q) => $q->where('entry_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('entry_date', '<=', $to))
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        $ids = $journals->pluck('id')->all();
        $linesByJournal = empty($ids) ? collect() : DB::table('finance_journal_lines as l')
            ->join('finance_accounts as a', 'l.account_id', '=', 'a.id')
            ->where('l.tenant_id', (int) $tenantId)
            ->whereIn('l.journal_id', $ids)
            ->select(['l.*', 'a.code as account_code', 'a.name as account_name', 'a.name_km as account_name_km'])
            ->get()
            ->groupBy('journal_id');

        $data = $journals->map(function ($j) use ($linesByJournal) {
            $j->lines = $linesByJournal->get($j->id, collect())->values();

            return $j;
        });

        return response()->json(['status' => 'success', 'data' => $data]);
    }

    public function storeJournal(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'entry_date' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:120'],
            'description' => ['required', 'string', 'max:500'],
            'currency' => ['sometimes', 'string', 'in:USD,KHR'],
            'outlet_id' => ['nullable', 'integer'],
            'post_immediately' => ['sometimes', 'boolean'],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.account_id' => ['required', 'integer'],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.description' => ['nullable', 'string', 'max:300'],
        ]);

        FinanceLedgerService::assertOwned('outlets', isset($validated['outlet_id']) ? (int) $validated['outlet_id'] : null, $tenantId, 'Outlet');

        $actor = $request->user();
        $settings = FinanceLedgerService::ensureDefaultSettings($tenantId);
        $sumDebit = round(array_sum(array_map(fn ($l) => (float) ($l['debit'] ?? 0), $validated['lines'])), 2);
        $threshold = (float) ($settings->approval_threshold ?? 1000);
        $wantsPost = (bool) ($validated['post_immediately'] ?? false);
        $postNow = $wantsPost && $sumDebit < $threshold;

        $journal = DB::transaction(function () use ($tenantId, $validated, $postNow, $wantsPost, $sumDebit, $actor) {
            $journal = FinanceLedgerService::createJournal(
                $tenantId,
                $validated,
                $validated['lines'],
                $postNow,
                $actor?->id,
                $actor?->name
            );

            if ($wantsPost && ! $postNow && $actor?->id && $journal->status === 'draft') {
                $existingApproval = DB::table('finance_approvals')
                    ->where('tenant_id', (int) $tenantId)
                    ->where('entity_type', 'journal')
                    ->where('entity_id', (int) $journal->id)
                    ->whereIn('status', ['pending', 'approved'])
                    ->exists();

                if (! $existingApproval) {
                    DB::table('finance_approvals')->insert([
                        'uuid' => (string) Str::uuid(),
                        'tenant_id' => (int) $tenantId,
                        'entity_type' => 'journal',
                        'entity_id' => $journal->id,
                        'amount' => $sumDebit,
                        'reason' => "Journal {$journal->voucher_number} exceeds approval threshold",
                        'status' => 'pending',
                        'requested_by' => $actor->id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            return $journal;
        });

        return response()->json(['status' => 'success', 'data' => $journal], 201);
    }

    public function postJournal(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $actor = $request->user();

        $journal = DB::transaction(function () use ($tenantId, $id, $actor) {
            $j = DB::table('finance_journals')->where('id', $id)->where('tenant_id', (int) $tenantId)->lockForUpdate()->first();
            abort_unless($j, 404, 'Journal voucher not found.');
            abort_if($j->status !== 'draft', 422, 'Only draft journals can be posted.');

            $settings = FinanceLedgerService::ensureDefaultSettings($tenantId);
            if ((float) $j->total_debit >= (float) ($settings->approval_threshold ?? 1000)) {
                $approved = DB::table('finance_approvals')
                    ->where('tenant_id', (int) $tenantId)
                    ->where('entity_type', 'journal')
                    ->where('entity_id', $j->id)
                    ->where('status', 'approved')
                    ->exists();
                abort_unless($approved, 403, 'Journal exceeds approval threshold and requires director approval.');
            }

            FinanceLedgerService::assertPeriodOpen($tenantId, (string) $j->entry_date);

            $sums = DB::table('finance_journal_lines')
                ->where('journal_id', $id)
                ->selectRaw('SUM(debit) as d, SUM(credit) as c')
                ->first();
            abort_if(round((float) ($sums->d ?? 0), 2) !== round((float) ($sums->c ?? 0), 2), 422, 'Journal is not balanced.');

            DB::table('finance_journals')->where('id', $id)->where('tenant_id', (int) $tenantId)->update([
                'status' => 'posted',
                'posted_by' => $actor?->id,
                'posted_at' => now(),
                'updated_at' => now(),
            ]);

            FinanceLedgerService::recordAudit($tenantId, 'finance.journal.posted', 'finance_journals', (string) $id, ['voucher_number' => $j->voucher_number], $actor?->id, $actor?->name);

            return DB::table('finance_journals')->where('id', $id)->where('tenant_id', (int) $tenantId)->first();
        });

        return response()->json(['status' => 'success', 'data' => $journal]);
    }

    public function reverseJournal(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:300']]);
        $actor = $request->user();

        $reversal = FinanceLedgerService::reverseJournal($tenantId, $id, $validated['reason'], $actor?->id, $actor?->name);

        return response()->json(['status' => 'success', 'data' => $reversal], 201);
    }

    // -------------------------------------------------------------------------
    // #12 Settings & Fiscal Period Locks
    // -------------------------------------------------------------------------

    public function getSettings(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);

        return response()->json(['status' => 'success', 'data' => FinanceLedgerService::ensureDefaultSettings($tenantId)]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'fiscal_year_start_month' => ['sometimes', 'integer', 'min:1', 'max:12'],
            'base_currency' => ['sometimes', 'in:USD,KHR'],
            'exchange_rate_khr' => ['sometimes', 'numeric', 'min:100'],
            'vat_rate' => ['sometimes', 'numeric', 'min:0', 'max:50'],
            'ptoi_rate' => ['sometimes', 'numeric', 'min:0', 'max:30'],
            'wht_rate' => ['sometimes', 'numeric', 'min:0', 'max:50'],
            'approval_threshold' => ['sometimes', 'numeric', 'min:0'],
        ]);

        FinanceLedgerService::ensureDefaultSettings($tenantId);
        DB::table('finance_settings')->where('tenant_id', (int) $tenantId)->update(array_merge($validated, ['updated_at' => now()]));
        FinanceLedgerService::recordAudit($tenantId, 'finance.settings.updated', 'finance_settings', $tenantId, $validated, $request->user()?->id, $request->user()?->name);

        return response()->json(['status' => 'success', 'data' => FinanceLedgerService::ensureDefaultSettings($tenantId)]);
    }

    public function listPeriods(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $year = (int) ($request->query('year') ?: now()->year);

        $rows = DB::table('finance_periods')
            ->where('tenant_id', (int) $tenantId)
            ->where('year', $year)
            ->orderBy('month')
            ->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function closePeriod(Request $request): JsonResponse
    {
        return $this->setPeriodStatus($request, 'closed');
    }

    public function reopenPeriod(Request $request): JsonResponse
    {
        return $this->setPeriodStatus($request, 'open');
    }

    private function setPeriodStatus(Request $request, string $status): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2040'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        $start = Carbon::create($validated['year'], $validated['month'], 1)->toDateString();
        $end = Carbon::create($validated['year'], $validated['month'], 1)->endOfMonth()->toDateString();
        $now = now();
        $actor = $request->user();

        DB::table('finance_periods')->insertOrIgnore([
            'tenant_id' => (int) $tenantId,
            'year' => $validated['year'],
            'month' => $validated['month'],
            'start_date' => $start,
            'end_date' => $end,
            'status' => 'open',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('finance_periods')
            ->where('tenant_id', (int) $tenantId)
            ->where('year', $validated['year'])
            ->where('month', $validated['month'])
            ->update([
                'start_date' => $start,
                'end_date' => $end,
                'status' => $status,
                'closed_by' => $status === 'closed' ? $actor?->id : null,
                'closed_at' => $status === 'closed' ? $now : null,
                'updated_at' => $now,
            ]);

        FinanceLedgerService::recordAudit($tenantId, "finance.period.{$status}", 'finance_periods', "{$validated['year']}-{$validated['month']}", $validated, $actor?->id, $actor?->name);

        return response()->json([
            'status' => 'success',
            'data' => DB::table('finance_periods')
                ->where('tenant_id', (int) $tenantId)
                ->where('year', $validated['year'])
                ->where('month', $validated['month'])
                ->first(),
        ]);
    }
}
