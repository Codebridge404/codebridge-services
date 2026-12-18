<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-17
 * Task: Financial-Phase-1 - Core Double-Entry General Ledger Service
 */

namespace App\Services\Finance;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FinanceLedgerService
{
    public static function ensureDefaultSettings(string $tenantId): object
    {
        $now = now();
        DB::table('finance_settings')->insertOrIgnore([
            'tenant_id' => (int) $tenantId,
            'fiscal_year_start_month' => 1,
            'base_currency' => 'USD',
            'exchange_rate_khr' => 4100.00,
            'vat_rate' => 10.00,
            'ptoi_rate' => 1.00,
            'wht_rate' => 15.00,
            'approval_threshold' => 1000.00,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return DB::table('finance_settings')->where('tenant_id', (int) $tenantId)->first();
    }

    public static function importGdtCoaPreset(string $tenantId): int
    {
        $presets = [
            ['1010', 'Cash on Hand', 'សាច់ប្រាក់ក្នុងដៃ', 'asset', 'debit'],
            ['1020', 'Cash at Bank (ABA / Bakong)', 'សាច់ប្រាក់នៅធនាគារ', 'asset', 'debit'],
            ['1100', 'Accounts Receivable', 'គណនីត្រូវទទួល', 'asset', 'debit'],
            ['1200', 'Merchandise Inventory', 'សន្និធិទំនិញ', 'asset', 'debit'],
            ['1300', 'Input VAT Receivable', 'អាករលើតម្លៃបន្ថែមធាតុចូល', 'asset', 'debit'],
            ['1500', 'Property, Equipment & POS Hardware', 'សម្ភារៈ និងឧបករណ៍', 'asset', 'debit'],
            ['1590', 'Accumulated Depreciation', 'រំលស់បង្គរ', 'asset', 'credit'],
            ['2010', 'Accounts Payable', 'គណនីត្រូវសង', 'liability', 'credit'],
            ['2100', 'Output VAT Payable', 'អាករលើតម្លៃបន្ថែមធាតុចេញ', 'liability', 'credit'],
            ['2110', 'Salary Tax & WHT Payable', 'ពន្ធលើប្រាក់បៀវត្សត្រូវបង់', 'liability', 'credit'],
            ['2120', 'NSSF Payable', 'ប.ស.ស ត្រូវបង់', 'liability', 'credit'],
            ['2200', 'Salaries & Wages Payable', 'ប្រាក់បៀវត្សត្រូវបើក', 'liability', 'credit'],
            ['3000', 'Owner Equity / Share Capital', 'ដើមទុនម្ចាស់ក្រុមហ៊ុន', 'equity', 'credit'],
            ['3100', 'Retained Earnings', 'ប្រាក់ចំណេញរក្សាទុក', 'equity', 'credit'],
            ['4000', 'POS Retail & Sales Revenue', 'ចំណូលពីការលក់', 'revenue', 'credit'],
            ['4100', 'Service & Other Revenue', 'ចំណូលសេវាកម្ម និងផ្សេងៗ', 'revenue', 'credit'],
            ['4200', 'Foreign Exchange Gain', 'ចំណេញពីអត្រាប្តូរប្រាក់', 'revenue', 'credit'],
            ['5000', 'Cost of Goods Sold (COGS)', 'ថ្លៃដើមទំនិញលក់', 'expense', 'debit'],
            ['6010', 'Salaries & Wages Expense', 'ចំណាយប្រាក់បៀវត្ស', 'expense', 'debit'],
            ['6020', 'NSSF Employer Expense', 'ចំណាយ ប.ស.ស និយោជក', 'expense', 'debit'],
            ['6100', 'Software & SaaS Subscriptions', 'ចំណាយកម្មវិធី និង SaaS', 'expense', 'debit'],
            ['6200', 'Meetings & Facility Expense', 'ចំណាយប្រជុំ និងសម្ភារៈបរិក្ខារ', 'expense', 'debit'],
            ['6300', 'Operating & General Expenses', 'ចំណាយប្រតិបត្តិការទូទៅ', 'expense', 'debit'],
            ['6400', 'Depreciation Expense', 'ចំណាយរំលស់', 'expense', 'debit'],
            ['6500', 'Foreign Exchange Loss', 'ខាតពីអត្រាប្តូរប្រាក់', 'expense', 'debit'],
        ];

        $now = now();
        $inserted = 0;
        foreach ($presets as [$code, $name, $nameKm, $type, $normal]) {
            $ok = DB::table('finance_accounts')->insertOrIgnore([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => (int) $tenantId,
                'code' => $code,
                'name' => $name,
                'name_km' => $nameKm,
                'type' => $type,
                'normal_balance' => $normal,
                'currency' => 'USD',
                'is_system' => true,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if ($ok) {
                $inserted++;
            }
        }

        return $inserted;
    }

    public static function getAccountIdByCode(string $tenantId, string $code): int
    {
        $row = DB::table('finance_accounts')->where('tenant_id', (int) $tenantId)->where('code', $code)->first();
        if (! $row) {
            self::importGdtCoaPreset($tenantId);
            $row = DB::table('finance_accounts')->where('tenant_id', (int) $tenantId)->where('code', $code)->first();
        }
        if (! $row) {
            throw ValidationException::withMessages(['account' => "Required COA account {$code} not found."]);
        }

        return (int) $row->id;
    }

    public static function assertOwned(string $table, ?int $id, string $tenantId, string $label = 'Record'): void
    {
        if ($id === null || $id <= 0) {
            return;
        }
        abort_unless(Schema::hasTable($table), 422, "{$label} table is unavailable.");
        abort_unless(Schema::hasColumn($table, 'tenant_id'), 422, "{$label} is not tenant-scoped.");
        $exists = DB::table($table)->where('id', $id)->where('tenant_id', (int) $tenantId)->exists();
        abort_unless($exists, 422, "{$label} does not belong to this organization.");
    }

    public static function assertPeriodOpen(string $tenantId, string $entryDate): void
    {
        $d = Carbon::parse($entryDate);
        $now = now();
        DB::table('finance_periods')->insertOrIgnore([
            'tenant_id' => (int) $tenantId,
            'year' => $d->year,
            'month' => $d->month,
            'start_date' => $d->copy()->startOfMonth()->toDateString(),
            'end_date' => $d->copy()->endOfMonth()->toDateString(),
            'status' => 'open',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $row = DB::table('finance_periods')
            ->where('tenant_id', (int) $tenantId)
            ->where('year', $d->year)
            ->where('month', $d->month)
            ->lockForUpdate()
            ->first(['status']);

        if ($row && $row->status === 'closed') {
            throw ValidationException::withMessages([
                'entry_date' => "Accounting period {$d->format('Y-m')} is closed and locked.",
            ]);
        }
    }

    public static function recordAudit(
        string $tenantId,
        string $action,
        ?string $entityType = null,
        ?string $entityId = null,
        array $payload = [],
        ?int $userId = null,
        ?string $userName = null
    ): void {
        DB::table('finance_audit_logs')->insert([
            'tenant_id' => (int) $tenantId,
            'user_id' => $userId,
            'user_name' => $userName,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'payload' => empty($payload) ? null : json_encode($payload),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Atomically create (and optionally post) a balanced double-entry journal voucher.
     *
     * @param  array<int, array{account_id:int, debit:float|int|string, credit:float|int|string, description?:string|null, outlet_id?:int|null}>  $lines
     */
    public static function createJournal(
        string $tenantId,
        array $header,
        array $lines,
        bool $postImmediately = false,
        ?int $actorId = null,
        ?string $actorName = null
    ): object {
        if (count($lines) < 2) {
            throw ValidationException::withMessages(['lines' => 'A journal voucher requires at least 2 lines.']);
        }

        $totalDebit = 0.0;
        $totalCredit = 0.0;
        $normalizedLines = [];
        foreach ($lines as $idx => $line) {
            $rawDebit = (float) ($line['debit'] ?? 0);
            $rawCredit = (float) ($line['credit'] ?? 0);
            if ($rawDebit < 0 || $rawCredit < 0) {
                throw ValidationException::withMessages(["lines.{$idx}" => 'Debit and credit amounts cannot be negative.']);
            }
            $debit = round($rawDebit, 2);
            $credit = round($rawCredit, 2);
            if ($debit <= 0 && $credit <= 0) {
                throw ValidationException::withMessages(["lines.{$idx}" => 'Each journal line must have a debit or credit amount.']);
            }
            if ($debit > 0 && $credit > 0) {
                throw ValidationException::withMessages(["lines.{$idx}" => 'A journal line cannot have both debit and credit.']);
            }
            $totalDebit += $debit;
            $totalCredit += $credit;
            $normalizedLines[] = [
                'account_id' => (int) $line['account_id'],
                'debit' => $debit,
                'credit' => $credit,
                'description' => $line['description'] ?? null,
                'outlet_id' => $line['outlet_id'] ?? ($header['outlet_id'] ?? null),
            ];
        }

        $totalDebit = round($totalDebit, 2);
        $totalCredit = round($totalCredit, 2);

        if ($totalDebit <= 0 || $totalDebit !== $totalCredit) {
            throw ValidationException::withMessages([
                'lines' => "Unbalanced journal entry: total debit ({$totalDebit}) must equal total credit ({$totalCredit}).",
            ]);
        }

        $entryDate = Carbon::parse((string) ($header['entry_date'] ?? now()->toDateString()))->toDateString();
        $idempotencyKey = ! empty($header['idempotency_key']) ? (string) $header['idempotency_key'] : null;

        return DB::transaction(function () use ($tenantId, $header, $normalizedLines, $totalDebit, $totalCredit, $entryDate, $postImmediately, $actorId, $actorName, $idempotencyKey) {
            self::assertPeriodOpen($tenantId, $entryDate);
            if ($idempotencyKey) {
                $existing = DB::table('finance_journals')
                    ->where('tenant_id', (int) $tenantId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    return $existing;
                }
            }

            // Verify all account IDs belong strictly to this tenant
            $accountIds = array_values(array_unique(array_column($normalizedLines, 'account_id')));
            $validCount = DB::table('finance_accounts')
                ->where('tenant_id', (int) $tenantId)
                ->whereIn('id', $accountIds)
                ->count();
            if ($validCount !== count($accountIds)) {
                throw ValidationException::withMessages(['lines' => 'One or more accounts do not belong to this organization.']);
            }

            $now = now();
            $settings = self::ensureDefaultSettings($tenantId);
            if (! empty($header['voucher_number'])) {
                $voucherNo = (string) $header['voucher_number'];
            } else {
                $prefix = 'JV-'.Carbon::parse($entryDate)->format('Ym').'-';
                $voucherNo = $prefix.strtoupper(Str::random(6));
                for ($attempt = 0; $attempt < 5; $attempt++) {
                    if (! DB::table('finance_journals')->where('tenant_id', (int) $tenantId)->where('voucher_number', $voucherNo)->exists()) {
                        break;
                    }
                    $voucherNo = $prefix.strtoupper(Str::random(6));
                }
            }

            $journalId = DB::table('finance_journals')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => (int) $tenantId,
                'outlet_id' => $header['outlet_id'] ?? null,
                'voucher_number' => $voucherNo,
                'entry_date' => $entryDate,
                'reference' => $header['reference'] ?? null,
                'description' => trim((string) ($header['description'] ?? 'Journal Voucher')),
                'currency' => strtoupper((string) ($header['currency'] ?? $settings->base_currency ?? 'USD')),
                'exchange_rate' => (float) ($header['exchange_rate'] ?? $settings->exchange_rate_khr ?? 4100.0),
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
                'status' => $postImmediately ? 'posted' : 'draft',
                'source_type' => (string) ($header['source_type'] ?? 'manual'),
                'source_id' => isset($header['source_id']) ? (string) $header['source_id'] : null,
                'idempotency_key' => $idempotencyKey,
                'reversal_of_id' => $header['reversal_of_id'] ?? null,
                'created_by' => $actorId,
                'posted_by' => $postImmediately ? $actorId : null,
                'posted_at' => $postImmediately ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($normalizedLines as $nl) {
                DB::table('finance_journal_lines')->insert([
                    'tenant_id' => (int) $tenantId,
                    'journal_id' => $journalId,
                    'account_id' => $nl['account_id'],
                    'description' => $nl['description'],
                    'debit' => $nl['debit'],
                    'credit' => $nl['credit'],
                    'outlet_id' => $nl['outlet_id'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            self::recordAudit(
                $tenantId,
                $postImmediately ? 'finance.journal.posted' : 'finance.journal.created',
                'finance_journals',
                (string) $journalId,
                ['voucher_number' => $voucherNo, 'total' => $totalDebit],
                $actorId,
                $actorName
            );

            return DB::table('finance_journals')->where('id', $journalId)->where('tenant_id', (int) $tenantId)->first();
        });
    }

    public static function reverseJournal(string $tenantId, int $journalId, string $reason, ?int $actorId = null, ?string $actorName = null): object
    {
        return DB::transaction(function () use ($tenantId, $journalId, $reason, $actorId, $actorName) {
            $orig = DB::table('finance_journals')
                ->where('id', $journalId)
                ->where('tenant_id', (int) $tenantId)
                ->lockForUpdate()
                ->first();

            if (! $orig) {
                abort(404, 'Journal voucher not found.');
            }
            if ($orig->status !== 'posted') {
                throw ValidationException::withMessages(['status' => 'Only posted journals can be reversed.']);
            }

            self::assertPeriodOpen($tenantId, now()->toDateString());

            $origLines = DB::table('finance_journal_lines')
                ->where('journal_id', $journalId)
                ->where('tenant_id', (int) $tenantId)
                ->get();

            $revLines = [];
            foreach ($origLines as $l) {
                $revLines[] = [
                    'account_id' => (int) $l->account_id,
                    'debit' => (float) $l->credit,
                    'credit' => (float) $l->debit,
                    'description' => 'Reversal: '.($l->description ?: $orig->voucher_number),
                    'outlet_id' => $l->outlet_id,
                ];
            }

            $reversal = self::createJournal($tenantId, [
                'entry_date' => now()->toDateString(),
                'reference' => $orig->voucher_number,
                'description' => "Reversal of {$orig->voucher_number}: {$reason}",
                'currency' => $orig->currency,
                'exchange_rate' => $orig->exchange_rate,
                'source_type' => 'reversal',
                'source_id' => (string) $orig->id,
                'reversal_of_id' => $orig->id,
                'outlet_id' => $orig->outlet_id,
            ], $revLines, true, $actorId, $actorName);

            DB::table('finance_journals')->where('id', $journalId)->where('tenant_id', (int) $tenantId)->update([
                'status' => 'reversed',
                'updated_at' => now(),
            ]);

            return $reversal;
        });
    }

    public static function renderInvoiceHtml(object $invoice, iterable $lines): string
    {
        $e = static fn ($v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $fmt = static fn ($v): string => number_format((float) ($v ?? 0), 2);
        $cur = $e($invoice->currency ?: 'USD');
        $rowsHtml = '';
        foreach ($lines as $l) {
            $rowsHtml .= '<tr><td>'.$e($l->description).'</td><td class="num">'.$fmt($l->quantity).'</td><td class="num">'.$fmt($l->unit_price).'</td><td class="num">'.$fmt($l->line_total).'</td></tr>';
        }
        $balance = max(0, (float) $invoice->grand_total - (float) $invoice->paid_amount);

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8" />
<title>Invoice {$e($invoice->invoice_number)}</title>
<style>
  body { font-family: Arial, sans-serif; color: #0f172a; margin: 32px; }
  .top { display: flex; justify-content: space-between; border-bottom: 2px solid #0f172a; padding-bottom: 12px; margin-bottom: 20px; }
  h1 { margin: 0; font-size: 22px; }
  .sub { font-size: 12px; color: #475569; margin-top: 4px; }
  table { width: 100%; border-collapse: collapse; margin-top: 16px; font-size: 12px; }
  th, td { border-bottom: 1px solid #e2e8f0; padding: 8px 10px; text-align: left; }
  th { background: #f8fafc; font-size: 11px; text-transform: uppercase; color: #475569; }
  .num { text-align: right; font-family: monospace; }
  .summary { margin-top: 16px; margin-left: auto; width: 280px; font-size: 12px; }
  .summary div { display: flex; justify-content: space-between; padding: 4px 0; }
  .due { font-size: 15px; font-weight: 800; border-top: 2px solid #0f172a; padding-top: 8px; margin-top: 6px; }
</style>
</head>
<body>
  <div class="top">
    <div>
      <h1>INVOICE / វិក្កយបត្រ</h1>
      <div class="sub">No: {$e($invoice->invoice_number)} • Status: {$e(strtoupper($invoice->status))}</div>
    </div>
    <div style="text-align:right;font-size:12px;">
      <strong>Bill To:</strong> {$e($invoice->customer_name)}<br/>
      {$e($invoice->customer_email)}<br/>
      Issue: {$e($invoice->issue_date)} | Due: {$e($invoice->due_date)}
    </div>
  </div>
  <table>
    <thead><tr><th>Description / បរិយាយ</th><th class="num">Qty</th><th class="num">Unit Price</th><th class="num">Total ({$cur})</th></tr></thead>
    <tbody>{$rowsHtml}</tbody>
  </table>
  <div class="summary">
    <div><span>Subtotal</span><span>{$cur} {$fmt($invoice->subtotal)}</span></div>
    <div><span>Tax ({$fmt($invoice->tax_rate)}%)</span><span>{$cur} {$fmt($invoice->tax_total)}</span></div>
    <div><span>Paid</span><span>{$cur} {$fmt($invoice->paid_amount)}</span></div>
    <div class="due"><span>Balance Due</span><span>{$cur} {$fmt($balance)}</span></div>
  </div>
</body>
</html>
HTML;
    }
}
