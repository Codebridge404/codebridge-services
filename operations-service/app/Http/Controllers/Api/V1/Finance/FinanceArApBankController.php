<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: Financial-Phase-2, BE-85, BE-88, BE-90, BE-91 - AR Invoices (#7), AP Vendor Bills (#8), Bank Statement Import & Matching (#10)
 */

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\Finance\FinanceLedgerService;
use App\Traits\ResolvesTenantContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FinanceArApBankController extends Controller
{
    use ResolvesTenantContext;

    private function requireScopedTenant(Request $request): string
    {
        $tid = $this->getTenantId($request, true);
        abort_if(! $tid || $tid === 'all', 403, 'A specific tenant context is required for accounting operations.');

        return (string) $tid;
    }

    // -------------------------------------------------------------------------
    // #7 Accounts Receivable (Customer Invoices)
    // -------------------------------------------------------------------------

    public function listInvoices(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $status = $request->query('status');
        $q = trim((string) $request->query('q', ''));
        $escapedQ = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);

        $rows = DB::table('finance_invoices')
            ->where('tenant_id', (int) $tenantId)
            ->when($status, fn ($qr) => $qr->where('status', $status))
            ->when($q !== '', fn ($qr) => $qr->where(fn ($sub) => $sub
                ->where('invoice_number', 'like', "%{$escapedQ}%")
                ->orWhere('customer_name', 'like', "%{$escapedQ}%")))
            ->orderByDesc('issue_date')
            ->orderByDesc('id')
            ->limit(150)
            ->get();

        $ids = $rows->pluck('id')->all();
        $lines = empty($ids) ? collect() : DB::table('finance_invoice_lines')
            ->whereIn('invoice_id', $ids)
            ->get()
            ->groupBy('invoice_id');

        $today = now()->toDateString();
        $data = $rows->map(function ($inv) use ($lines, $today) {
            $inv->lines = $lines->get($inv->id, collect())->values();
            $inv->balance_due = round(max(0, (float) $inv->grand_total - (float) $inv->paid_amount), 2);
            $inv->is_overdue = in_array($inv->status, ['sent', 'partial'], true) && $inv->due_date < $today && $inv->balance_due > 0;

            return $inv;
        });

        return response()->json(['status' => 'success', 'data' => $data]);
    }

    public function storeInvoice(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'customer_id' => ['nullable', 'integer'],
            'customer_name' => ['required', 'string', 'max:180'],
            'customer_email' => ['nullable', 'email', 'max:180'],
            'outlet_id' => ['nullable', 'integer'],
            'issue_date' => ['required', 'date'],
            'due_date' => ['required', 'date', 'after_or_equal:issue_date'],
            'currency' => ['sometimes', 'in:USD,KHR'],
            'tax_rate' => ['sometimes', 'numeric', 'min:0', 'max:50'],
            'status' => ['sometimes', 'in:draft,sent'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.description' => ['required', 'string', 'max:300'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
        ]);

        FinanceLedgerService::assertOwned('customers', isset($validated['customer_id']) ? (int) $validated['customer_id'] : null, $tenantId, 'Customer');
        FinanceLedgerService::assertOwned('outlets', isset($validated['outlet_id']) ? (int) $validated['outlet_id'] : null, $tenantId, 'Outlet');

        $actor = $request->user();
        $invoice = DB::transaction(function () use ($tenantId, $validated, $actor) {
            $settings = FinanceLedgerService::ensureDefaultSettings($tenantId);
            $taxRate = round((float) ($validated['tax_rate'] ?? $settings->vat_rate ?? 0), 2);
            $subtotal = 0.0;
            $preparedLines = [];

            foreach ($validated['lines'] as $l) {
                $qty = round((float) $l['quantity'], 2);
                $price = round((float) $l['unit_price'], 2);
                $lineTotal = round($qty * $price, 2);
                $subtotal += $lineTotal;
                $preparedLines[] = [
                    'description' => trim($l['description']),
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'line_total' => $lineTotal,
                ];
            }

            $subtotal = round($subtotal, 2);
            $taxTotal = round($subtotal * ($taxRate / 100), 2);
            $grandTotal = round($subtotal + $taxTotal, 2);
            $status = $validated['status'] ?? 'draft';
            $issueDate = Carbon::parse($validated['issue_date'])->toDateString();
            $invNum = 'INV-'.Carbon::parse($issueDate)->format('Ym').'-'.strtoupper(Str::random(5));
            $now = now();

            $journalId = null;
            if ($status === 'sent' && $grandTotal > 0) {
                $arAcc = FinanceLedgerService::getAccountIdByCode($tenantId, '1100');
                $jLines = [
                    ['account_id' => $arAcc, 'debit' => $grandTotal, 'credit' => 0, 'description' => "AR {$invNum} - {$validated['customer_name']}"],
                ];
                if ($subtotal > 0) {
                    $revAcc = FinanceLedgerService::getAccountIdByCode($tenantId, '4100');
                    $jLines[] = ['account_id' => $revAcc, 'debit' => 0, 'credit' => $subtotal, 'description' => "Revenue {$invNum}"];
                }
                if ($taxTotal > 0) {
                    $vatAcc = FinanceLedgerService::getAccountIdByCode($tenantId, '2100');
                    $jLines[] = ['account_id' => $vatAcc, 'debit' => 0, 'credit' => $taxTotal, 'description' => "Output VAT {$invNum}"];
                }
                if (count($jLines) >= 2) {
                    $journal = FinanceLedgerService::createJournal($tenantId, [
                        'entry_date' => $issueDate,
                        'reference' => $invNum,
                        'description' => "Customer Invoice {$invNum} ({$validated['customer_name']})",
                        'currency' => $validated['currency'] ?? $settings->base_currency ?? 'USD',
                        'outlet_id' => $validated['outlet_id'] ?? null,
                        'source_type' => 'ar_invoice',
                        'idempotency_key' => "t{$tenantId}:inv:{$invNum}",
                    ], $jLines, true, $actor?->id, $actor?->name);
                    $journalId = $journal->id;
                }
            }

            $id = DB::table('finance_invoices')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => (int) $tenantId,
                'outlet_id' => $validated['outlet_id'] ?? null,
                'invoice_number' => $invNum,
                'customer_id' => $validated['customer_id'] ?? null,
                'customer_name' => trim($validated['customer_name']),
                'customer_email' => $validated['customer_email'] ?? null,
                'issue_date' => $issueDate,
                'due_date' => Carbon::parse($validated['due_date'])->toDateString(),
                'currency' => $validated['currency'] ?? $settings->base_currency ?? 'USD',
                'subtotal' => $subtotal,
                'tax_rate' => $taxRate,
                'tax_total' => $taxTotal,
                'grand_total' => $grandTotal,
                'paid_amount' => 0,
                'status' => $status,
                'journal_id' => $journalId,
                'notes' => $validated['notes'] ?? null,
                'created_by' => $actor?->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($preparedLines as $pl) {
                DB::table('finance_invoice_lines')->insert(array_merge($pl, [
                    'invoice_id' => $id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]));
            }

            FinanceLedgerService::recordAudit($tenantId, 'finance.invoice.created', 'finance_invoices', (string) $id, ['invoice_number' => $invNum, 'grand_total' => $grandTotal], $actor?->id, $actor?->name);

            return DB::table('finance_invoices')->where('id', $id)->where('tenant_id', (int) $tenantId)->first();
        });

        return response()->json(['status' => 'success', 'data' => $invoice], 201);
    }

    public function updateInvoice(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'status' => ['required', 'in:draft,sent,void'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $actor = $request->user();
        $updated = DB::transaction(function () use ($tenantId, $id, $validated, $actor) {
            $inv = DB::table('finance_invoices')->where('id', $id)->where('tenant_id', (int) $tenantId)->lockForUpdate()->first();
            abort_unless($inv, 404, 'Invoice not found.');

            if ($validated['status'] === 'void' && (float) $inv->paid_amount > 0) {
                abort(422, 'Cannot void an invoice that already has recorded payments.');
            }
            if ($inv->status === 'paid' || $inv->status === 'void') {
                abort(422, 'Paid or void invoices cannot be modified.');
            }
            if ($validated['status'] === 'draft' && $inv->status !== 'draft') {
                abort(422, 'Cannot revert a sent or partial invoice back to draft.');
            }

            $journalId = $inv->journal_id;
            $invGrand = round((float) $inv->grand_total, 2);
            $invSub = round((float) $inv->subtotal, 2);
            $invTax = round((float) $inv->tax_total, 2);
            if ($validated['status'] === 'sent' && ! $journalId && $invGrand > 0) {
                $arAcc = FinanceLedgerService::getAccountIdByCode($tenantId, '1100');
                $jLines = [
                    ['account_id' => $arAcc, 'debit' => $invGrand, 'credit' => 0, 'description' => "AR {$inv->invoice_number}"],
                ];
                if ($invSub > 0) {
                    $revAcc = FinanceLedgerService::getAccountIdByCode($tenantId, '4100');
                    $jLines[] = ['account_id' => $revAcc, 'debit' => 0, 'credit' => $invSub, 'description' => "Revenue {$inv->invoice_number}"];
                }
                if ($invTax > 0) {
                    $vatAcc = FinanceLedgerService::getAccountIdByCode($tenantId, '2100');
                    $jLines[] = ['account_id' => $vatAcc, 'debit' => 0, 'credit' => $invTax, 'description' => "Output VAT {$inv->invoice_number}"];
                }
                if (count($jLines) >= 2) {
                    $journal = FinanceLedgerService::createJournal($tenantId, [
                        'entry_date' => $inv->issue_date,
                        'reference' => $inv->invoice_number,
                        'description' => "Customer Invoice {$inv->invoice_number} ({$inv->customer_name})",
                        'currency' => $inv->currency,
                        'outlet_id' => $inv->outlet_id,
                        'source_type' => 'ar_invoice',
                        'source_id' => (string) $inv->id,
                        'idempotency_key' => "t{$tenantId}:inv:{$inv->id}:sent",
                    ], $jLines, true, $actor?->id, $actor?->name);
                    $journalId = $journal->id;
                }
            }

            if ($validated['status'] === 'void' && $journalId) {
                $j = DB::table('finance_journals')->where('id', $journalId)->where('tenant_id', (int) $tenantId)->first();
                if ($j && $j->status === 'posted') {
                    FinanceLedgerService::reverseJournal($tenantId, (int) $journalId, "Void invoice {$inv->invoice_number}", $actor?->id, $actor?->name);
                }
            }

            DB::table('finance_invoices')->where('id', $id)->where('tenant_id', (int) $tenantId)->update([
                'status' => $validated['status'],
                'journal_id' => $journalId,
                'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $inv->notes,
                'updated_at' => now(),
            ]);

            FinanceLedgerService::recordAudit($tenantId, "finance.invoice.{$validated['status']}", 'finance_invoices', (string) $id, ['invoice_number' => $inv->invoice_number], $actor?->id, $actor?->name);

            return DB::table('finance_invoices')->where('id', $id)->where('tenant_id', (int) $tenantId)->first();
        });

        return response()->json(['status' => 'success', 'data' => $updated]);
    }

    public function recordInvoicePayment(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_date' => ['required', 'date'],
            'account_code' => ['sometimes', 'string', 'max:30'],
            'reference' => ['nullable', 'string', 'max:120'],
        ]);

        $actor = $request->user();
        $result = DB::transaction(function () use ($tenantId, $id, $validated, $actor) {
            $inv = DB::table('finance_invoices')->where('id', $id)->where('tenant_id', (int) $tenantId)->lockForUpdate()->first();
            abort_unless($inv, 404, 'Invoice not found.');
            abort_if(! in_array($inv->status, ['sent', 'partial'], true) || empty($inv->journal_id), 422, 'Only sent or partial invoices with a posted AR journal can accept payments.');

            $remaining = round((float) $inv->grand_total - (float) $inv->paid_amount, 2);
            $amount = round((float) $validated['amount'], 2);
            abort_if($amount > $remaining + 0.001, 422, "Payment amount ({$amount}) exceeds remaining balance ({$remaining}).");

            $cashAcc = FinanceLedgerService::getAccountIdByCode($tenantId, $validated['account_code'] ?? '1020');
            $arAcc = FinanceLedgerService::getAccountIdByCode($tenantId, '1100');
            $payDate = Carbon::parse($validated['payment_date'])->toDateString();

            $journal = FinanceLedgerService::createJournal($tenantId, [
                'entry_date' => $payDate,
                'reference' => $validated['reference'] ?? $inv->invoice_number,
                'description' => "Payment received for {$inv->invoice_number} ({$inv->customer_name})",
                'currency' => $inv->currency,
                'outlet_id' => $inv->outlet_id,
                'source_type' => 'ar_payment',
                'source_id' => (string) $inv->id,
            ], [
                ['account_id' => $cashAcc, 'debit' => $amount, 'credit' => 0, 'description' => "Receipt {$inv->invoice_number}"],
                ['account_id' => $arAcc, 'debit' => 0, 'credit' => $amount, 'description' => "Clear AR {$inv->invoice_number}"],
            ], true, $actor?->id, $actor?->name);

            $newPaid = round((float) $inv->paid_amount + $amount, 2);
            $newStatus = $newPaid >= round((float) $inv->grand_total, 2) ? 'paid' : 'partial';

            DB::table('finance_invoices')->where('id', $id)->where('tenant_id', (int) $tenantId)->update([
                'paid_amount' => $newPaid,
                'status' => $newStatus,
                'updated_at' => now(),
            ]);

            FinanceLedgerService::recordAudit($tenantId, 'finance.invoice.payment', 'finance_invoices', (string) $id, ['amount' => $amount, 'journal_id' => $journal->id], $actor?->id, $actor?->name);

            return ['invoice' => DB::table('finance_invoices')->where('id', $id)->where('tenant_id', (int) $tenantId)->first(), 'journal' => $journal];
        });

        return response()->json(['status' => 'success', 'data' => $result]);
    }

    public function invoiceAging(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'as_of' => ['nullable', 'date'],
        ]);
        $asOf = Carbon::parse((string) (! empty($validated['as_of']) ? $validated['as_of'] : now()->toDateString()))->startOfDay();

        $rows = DB::table('finance_invoices')
            ->where('tenant_id', (int) $tenantId)
            ->whereIn('status', ['sent', 'partial'])
            ->get();

        $buckets = ['current' => 0.0, 'days_1_30' => 0.0, 'days_31_60' => 0.0, 'days_61_90' => 0.0, 'days_90_plus' => 0.0, 'total' => 0.0];
        foreach ($rows as $inv) {
            $bal = round(max(0, (float) $inv->grand_total - (float) $inv->paid_amount), 2);
            if ($bal <= 0) {
                continue;
            }
            $due = Carbon::parse($inv->due_date)->startOfDay();
            $days = $due->diffInDays($asOf, false);
            if ($days <= 0) {
                $buckets['current'] += $bal;
            } elseif ($days <= 30) {
                $buckets['days_1_30'] += $bal;
            } elseif ($days <= 60) {
                $buckets['days_31_60'] += $bal;
            } elseif ($days <= 90) {
                $buckets['days_61_90'] += $bal;
            } else {
                $buckets['days_90_plus'] += $bal;
            }
            $buckets['total'] += $bal;
        }

        return response()->json([
            'status' => 'success',
            'data' => array_map(fn ($v) => round($v, 2), $buckets),
            'as_of' => $asOf->toDateString(),
        ]);
    }

    public function invoiceHtml(Request $request, int $id): Response
    {
        $tenantId = $this->requireScopedTenant($request);
        $inv = DB::table('finance_invoices')->where('id', $id)->where('tenant_id', (int) $tenantId)->first();
        abort_unless($inv, 404, 'Invoice not found.');
        $lines = DB::table('finance_invoice_lines')->where('invoice_id', $id)->get();

        return response(FinanceLedgerService::renderInvoiceHtml($inv, $lines), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // -------------------------------------------------------------------------
    // #8 Accounts Payable (Vendor Bills)
    // -------------------------------------------------------------------------

    public function listBills(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $status = $request->query('status');
        $rows = DB::table('finance_bills')
            ->where('tenant_id', (int) $tenantId)
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderByDesc('bill_date')
            ->orderByDesc('id')
            ->limit(150)
            ->get();

        $ids = $rows->pluck('id')->all();
        $lines = empty($ids) ? collect() : DB::table('finance_bill_lines')->whereIn('bill_id', $ids)->get()->groupBy('bill_id');
        $today = now()->toDateString();

        $data = $rows->map(function ($b) use ($lines, $today) {
            $b->lines = $lines->get($b->id, collect())->values();
            $b->balance_due = round(max(0, (float) $b->grand_total - (float) $b->paid_amount), 2);
            $b->is_overdue = in_array($b->status, ['approved', 'partial'], true) && $b->due_date < $today && $b->balance_due > 0;

            return $b;
        });

        return response()->json(['status' => 'success', 'data' => $data]);
    }

    public function storeBill(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'supplier_id' => ['nullable', 'integer'],
            'supplier_name' => ['required', 'string', 'max:180'],
            'purchase_order_id' => ['nullable', 'integer'],
            'outlet_id' => ['nullable', 'integer'],
            'bill_date' => ['required', 'date'],
            'due_date' => ['required', 'date', 'after_or_equal:bill_date'],
            'currency' => ['sometimes', 'in:USD,KHR'],
            'tax_total' => ['sometimes', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.description' => ['required', 'string', 'max:300'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
        ]);

        FinanceLedgerService::assertOwned('suppliers', isset($validated['supplier_id']) ? (int) $validated['supplier_id'] : null, $tenantId, 'Supplier');
        FinanceLedgerService::assertOwned('purchase_orders', isset($validated['purchase_order_id']) ? (int) $validated['purchase_order_id'] : null, $tenantId, 'Purchase order');
        FinanceLedgerService::assertOwned('outlets', isset($validated['outlet_id']) ? (int) $validated['outlet_id'] : null, $tenantId, 'Outlet');

        $actor = $request->user();
        $bill = DB::transaction(function () use ($tenantId, $validated, $actor) {
            $settings = FinanceLedgerService::ensureDefaultSettings($tenantId);
            $subtotal = 0.0;
            $prepared = [];
            foreach ($validated['lines'] as $l) {
                $qty = round((float) $l['quantity'], 2);
                $price = round((float) $l['unit_price'], 2);
                $lt = round($qty * $price, 2);
                $subtotal += $lt;
                $prepared[] = ['description' => trim($l['description']), 'quantity' => $qty, 'unit_price' => $price, 'line_total' => $lt];
            }
            $subtotal = round($subtotal, 2);
            $taxTotal = round((float) ($validated['tax_total'] ?? 0), 2);
            $grandTotal = round($subtotal + $taxTotal, 2);
            $billDate = Carbon::parse($validated['bill_date'])->toDateString();
            $billNum = 'BILL-'.Carbon::parse($billDate)->format('Ym').'-'.strtoupper(Str::random(5));
            $now = now();

            $id = DB::table('finance_bills')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => (int) $tenantId,
                'outlet_id' => $validated['outlet_id'] ?? null,
                'bill_number' => $billNum,
                'supplier_id' => $validated['supplier_id'] ?? null,
                'supplier_name' => trim($validated['supplier_name']),
                'purchase_order_id' => $validated['purchase_order_id'] ?? null,
                'bill_date' => $billDate,
                'due_date' => Carbon::parse($validated['due_date'])->toDateString(),
                'currency' => $validated['currency'] ?? $settings->base_currency ?? 'USD',
                'subtotal' => $subtotal,
                'tax_total' => $taxTotal,
                'grand_total' => $grandTotal,
                'paid_amount' => 0,
                'status' => 'draft',
                'notes' => $validated['notes'] ?? null,
                'created_by' => $actor?->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($prepared as $pl) {
                DB::table('finance_bill_lines')->insert(array_merge($pl, ['bill_id' => $id, 'created_at' => $now, 'updated_at' => $now]));
            }

            if ($grandTotal >= (float) ($settings->approval_threshold ?? 1000) && $actor?->id) {
                DB::table('finance_approvals')->insert([
                    'uuid' => (string) Str::uuid(),
                    'tenant_id' => (int) $tenantId,
                    'entity_type' => 'bill',
                    'entity_id' => $id,
                    'amount' => $grandTotal,
                    'reason' => "Vendor bill {$billNum} exceeds approval threshold",
                    'status' => 'pending',
                    'requested_by' => $actor->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            FinanceLedgerService::recordAudit($tenantId, 'finance.bill.created', 'finance_bills', (string) $id, ['bill_number' => $billNum, 'grand_total' => $grandTotal], $actor?->id, $actor?->name);

            return DB::table('finance_bills')->where('id', $id)->where('tenant_id', (int) $tenantId)->first();
        });

        return response()->json(['status' => 'success', 'data' => $bill], 201);
    }

    public function updateBill(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'status' => ['required', 'in:draft,approved,void'],
        ]);

        $actor = $request->user();
        $updated = DB::transaction(function () use ($tenantId, $id, $validated, $actor) {
            $bill = DB::table('finance_bills')->where('id', $id)->where('tenant_id', (int) $tenantId)->lockForUpdate()->first();
            abort_unless($bill, 404, 'Vendor bill not found.');
            abort_if(in_array($bill->status, ['paid', 'void'], true), 422, 'Paid or void bills cannot be modified.');
            if ($validated['status'] === 'draft' && $bill->status !== 'draft') {
                abort(422, 'Cannot revert an approved or partial bill back to draft.');
            }

            if ($validated['status'] === 'void' && (float) $bill->paid_amount > 0) {
                abort(422, 'Cannot void a bill with recorded payments.');
            }

            if ($validated['status'] === 'approved') {
                abort_if($bill->created_by && $actor && (int) $bill->created_by === (int) $actor->id, 403, 'Maker-checker violation: you cannot approve your own vendor bill.');
                $settings = FinanceLedgerService::ensureDefaultSettings($tenantId);
                if ((float) $bill->grand_total >= (float) ($settings->approval_threshold ?? 1000)) {
                    $hasApproval = DB::table('finance_approvals')
                        ->where('tenant_id', (int) $tenantId)
                        ->where('entity_type', 'bill')
                        ->where('entity_id', $bill->id)
                        ->where('status', 'approved')
                        ->exists();
                    abort_unless($hasApproval, 403, 'This bill exceeds the approval threshold and requires an approved maker-checker request.');
                }
            }

            $journalId = $bill->journal_id;
            $billGrand = round((float) $bill->grand_total, 2);
            $billSub = round((float) $bill->subtotal, 2);
            $billTax = round((float) $bill->tax_total, 2);
            if ($validated['status'] === 'approved' && ! $journalId && $billGrand > 0) {
                $apAcc = FinanceLedgerService::getAccountIdByCode($tenantId, '2010');
                $jLines = [
                    ['account_id' => $apAcc, 'debit' => 0, 'credit' => $billGrand, 'description' => "AP {$bill->bill_number}"],
                ];
                if ($billSub > 0) {
                    $expAcc = FinanceLedgerService::getAccountIdByCode($tenantId, $bill->purchase_order_id ? '1200' : '6300');
                    $jLines[] = ['account_id' => $expAcc, 'debit' => $billSub, 'credit' => 0, 'description' => "Bill {$bill->bill_number} - {$bill->supplier_name}"];
                }
                if ($billTax > 0) {
                    $inVat = FinanceLedgerService::getAccountIdByCode($tenantId, '1300');
                    $jLines[] = ['account_id' => $inVat, 'debit' => $billTax, 'credit' => 0, 'description' => "Input VAT {$bill->bill_number}"];
                }
                if (count($jLines) >= 2) {
                    $journal = FinanceLedgerService::createJournal($tenantId, [
                        'entry_date' => $bill->bill_date,
                        'reference' => $bill->bill_number,
                        'description' => "Vendor Bill {$bill->bill_number} ({$bill->supplier_name})",
                        'currency' => $bill->currency,
                        'outlet_id' => $bill->outlet_id,
                        'source_type' => 'ap_bill',
                        'source_id' => (string) $bill->id,
                        'idempotency_key' => "t{$tenantId}:bill:{$bill->id}:approved",
                    ], $jLines, true, $actor?->id, $actor?->name);
                    $journalId = $journal->id;
                }
            }

            if ($validated['status'] === 'void' && $journalId) {
                $j = DB::table('finance_journals')->where('id', $journalId)->where('tenant_id', (int) $tenantId)->first();
                if ($j && $j->status === 'posted') {
                    FinanceLedgerService::reverseJournal($tenantId, (int) $journalId, "Void bill {$bill->bill_number}", $actor?->id, $actor?->name);
                }
            }

            DB::table('finance_bills')->where('id', $id)->where('tenant_id', (int) $tenantId)->update([
                'status' => $validated['status'],
                'journal_id' => $journalId,
                'updated_at' => now(),
            ]);

            FinanceLedgerService::recordAudit($tenantId, "finance.bill.{$validated['status']}", 'finance_bills', (string) $id, ['bill_number' => $bill->bill_number], $actor?->id, $actor?->name);

            return DB::table('finance_bills')->where('id', $id)->where('tenant_id', (int) $tenantId)->first();
        });

        return response()->json(['status' => 'success', 'data' => $updated]);
    }

    public function recordBillPayment(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_date' => ['required', 'date'],
            'account_code' => ['sometimes', 'string', 'max:30'],
            'reference' => ['nullable', 'string', 'max:120'],
        ]);

        $actor = $request->user();
        $result = DB::transaction(fn () => $this->settleBill($tenantId, $id, (float) $validated['amount'], Carbon::parse($validated['payment_date'])->toDateString(), $validated['account_code'] ?? '1020', $validated['reference'] ?? null, $actor?->id, $actor?->name));

        return response()->json(['status' => 'success', 'data' => $result]);
    }

    public function batchPayBills(Request $request): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'bill_ids' => ['required', 'array', 'min:1', 'max:50'],
            'bill_ids.*' => ['required', 'integer'],
            'payment_date' => ['required', 'date'],
            'account_code' => ['sometimes', 'string', 'max:30'],
        ]);

        $actor = $request->user();
        $payDate = Carbon::parse($validated['payment_date'])->toDateString();
        $accCode = $validated['account_code'] ?? '1020';

        $settled = DB::transaction(function () use ($tenantId, $validated, $payDate, $accCode, $actor) {
            $out = [];
            foreach (array_unique($validated['bill_ids']) as $billId) {
                $bill = DB::table('finance_bills')->where('id', $billId)->where('tenant_id', (int) $tenantId)->lockForUpdate()->first();
                if (! $bill || in_array($bill->status, ['paid', 'void', 'draft'], true)) {
                    continue;
                }
                $remaining = round((float) $bill->grand_total - (float) $bill->paid_amount, 2);
                if ($remaining > 0) {
                    $out[] = $this->settleBill($tenantId, (int) $billId, $remaining, $payDate, $accCode, 'BATCH-PAY', $actor?->id, $actor?->name);
                }
            }

            return $out;
        });

        return response()->json(['status' => 'success', 'count' => count($settled), 'data' => $settled]);
    }

    private function settleBill(string $tenantId, int $id, float $amount, string $payDate, string $accountCode, ?string $ref, ?int $actorId, ?string $actorName): array
    {
        $bill = DB::table('finance_bills')->where('id', $id)->where('tenant_id', (int) $tenantId)->lockForUpdate()->first();
        abort_unless($bill, 404, 'Vendor bill not found.');
        abort_if(in_array($bill->status, ['draft', 'void', 'paid'], true) || empty($bill->journal_id), 422, 'Only approved or partial bills with a posted AP journal can be paid.');

        $remaining = round((float) $bill->grand_total - (float) $bill->paid_amount, 2);
        $amount = round($amount, 2);
        abort_if($amount > $remaining + 0.001, 422, "Payment ({$amount}) exceeds remaining balance ({$remaining}).");

        $apAcc = FinanceLedgerService::getAccountIdByCode($tenantId, '2010');
        $cashAcc = FinanceLedgerService::getAccountIdByCode($tenantId, $accountCode);

        $journal = FinanceLedgerService::createJournal($tenantId, [
            'entry_date' => $payDate,
            'reference' => $ref ?? $bill->bill_number,
            'description' => "Bill payment {$bill->bill_number} ({$bill->supplier_name})",
            'currency' => $bill->currency,
            'outlet_id' => $bill->outlet_id,
            'source_type' => 'ap_payment',
            'source_id' => (string) $bill->id,
        ], [
            ['account_id' => $apAcc, 'debit' => $amount, 'credit' => 0, 'description' => "Settle AP {$bill->bill_number}"],
            ['account_id' => $cashAcc, 'debit' => 0, 'credit' => $amount, 'description' => "Disbursement {$bill->bill_number}"],
        ], true, $actorId, $actorName);

        $newPaid = round((float) $bill->paid_amount + $amount, 2);
        $newStatus = $newPaid >= round((float) $bill->grand_total, 2) ? 'paid' : 'partial';

        DB::table('finance_bills')->where('id', $id)->where('tenant_id', (int) $tenantId)->update([
            'paid_amount' => $newPaid,
            'status' => $newStatus,
            'updated_at' => now(),
        ]);

        FinanceLedgerService::recordAudit($tenantId, 'finance.bill.payment', 'finance_bills', (string) $id, ['amount' => $amount, 'journal_id' => $journal->id], $actorId, $actorName);

        return ['bill' => DB::table('finance_bills')->where('id', $id)->where('tenant_id', (int) $tenantId)->first(), 'journal' => $journal];
    }

    // -------------------------------------------------------------------------
    // #10 Bank Statement Import & Matching
    // -------------------------------------------------------------------------

    public function listBankStatements(Request $request, int $bankAccountId): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $rows = DB::table('finance_bank_statement_lines')
            ->where('tenant_id', (int) $tenantId)
            ->where('bank_account_id', $bankAccountId)
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->limit(250)
            ->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function importBankStatement(Request $request, int $bankAccountId): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'csv_content' => ['required', 'string', 'max:500000'],
        ]);

        $tenantIdInt = (int) $tenantId;
        $bank = DB::table('bank_accounts')->where('id', $bankAccountId)->where('tenant_id', $tenantIdInt)->first();
        abort_unless($bank, 404, 'Bank account not found.');

        $linkedAccountId = property_exists($bank, 'account_id') && ! empty($bank->account_id)
            ? (int) $bank->account_id
            : null;
        $bankGlAccountIds = $linkedAccountId !== null
            ? [$linkedAccountId]
            : DB::table('finance_accounts')
                ->where('tenant_id', $tenantIdInt)
                ->whereIn('code', ['1010', '1020'])
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

        $lines = preg_split('/\r\n|\r|\n/', trim($validated['csv_content'])) ?: [];
        $inserted = 0;
        $autoMatched = 0;
        $now = now();

        DB::transaction(function () use ($tenantIdInt, $bankAccountId, $bankGlAccountIds, $lines, &$inserted, &$autoMatched, $now) {
            foreach ($lines as $idx => $raw) {
                $raw = trim($raw);
                if ($raw === '') {
                    continue;
                }
                $cols = str_getcsv($raw, ',', '"', '');
                if ($idx === 0 && isset($cols[0]) && stripos($cols[0], 'date') !== false) {
                    continue;
                }
                if (count($cols) < 3) {
                    continue;
                }
                try {
                    $txDate = Carbon::parse(trim($cols[0]))->toDateString();
                } catch (\Throwable) {
                    continue;
                }
                $description = substr(trim($cols[1] ?? 'Bank Transaction'), 0, 400);
                $amount = round((float) str_replace([',', '$', ' '], '', (string) ($cols[2] ?? '0')), 2);
                $reference = isset($cols[3]) ? substr(trim($cols[3]), 0, 150) : null;
                if ($amount === 0.0) {
                    continue;
                }

                // Auto-match by linked bank/cash GL account, exact signed amount, +/- 3 days, excluding already-matched journals
                $absAmt = abs($amount);
                $match = empty($bankGlAccountIds) ? null : DB::table('finance_journals as j')
                    ->where('j.tenant_id', $tenantIdInt)
                    ->where('j.status', 'posted')
                    ->whereBetween('j.entry_date', [
                        Carbon::parse($txDate)->subDays(3)->toDateString(),
                        Carbon::parse($txDate)->addDays(3)->toDateString(),
                    ])
                    ->whereExists(function ($sub) use ($tenantIdInt, $bankGlAccountIds, $amount, $absAmt) {
                        $sub->select(DB::raw(1))
                            ->from('finance_journal_lines as l')
                            ->whereColumn('l.journal_id', 'j.id')
                            ->where('l.tenant_id', $tenantIdInt)
                            ->whereIn('l.account_id', $bankGlAccountIds);
                        if ($amount > 0) {
                            $sub->where('l.debit', $absAmt);
                        } else {
                            $sub->where('l.credit', $absAmt);
                        }
                    })
                    ->whereNotExists(function ($sub) use ($tenantIdInt) {
                        $sub->select(DB::raw(1))
                            ->from('finance_bank_statement_lines as bsl')
                            ->where('bsl.tenant_id', $tenantIdInt)
                            ->where('bsl.status', 'matched')
                            ->whereColumn('bsl.matched_journal_id', 'j.id');
                    })
                    ->select('j.id')
                    ->orderBy('j.entry_date')
                    ->orderBy('j.id')
                    ->first();

                DB::table('finance_bank_statement_lines')->insert([
                    'uuid' => (string) Str::uuid(),
                    'tenant_id' => $tenantIdInt,
                    'bank_account_id' => $bankAccountId,
                    'transaction_date' => $txDate,
                    'reference' => $reference,
                    'description' => $description,
                    'amount' => $amount,
                    'status' => $match ? 'matched' : 'unmatched',
                    'matched_journal_id' => $match?->id,
                    'matched_at' => $match ? $now : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $inserted++;
                if ($match) {
                    $autoMatched++;
                }
            }
        });

        FinanceLedgerService::recordAudit($tenantId, 'finance.bank.statement_imported', 'bank_accounts', (string) $bankAccountId, ['inserted' => $inserted, 'auto_matched' => $autoMatched], $request->user()?->id, $request->user()?->name);

        return response()->json(['status' => 'success', 'inserted' => $inserted, 'auto_matched' => $autoMatched], 201);
    }

    public function matchBankStatement(Request $request, int $lineId): JsonResponse
    {
        $tenantId = $this->requireScopedTenant($request);
        $validated = $request->validate([
            'journal_id' => ['nullable', 'integer'],
            'status' => ['required', 'in:matched,unmatched,excluded'],
        ]);

        $line = DB::table('finance_bank_statement_lines')->where('id', $lineId)->where('tenant_id', (int) $tenantId)->first();
        abort_unless($line, 404, 'Statement line not found.');

        if ($validated['status'] === 'matched' && ! empty($validated['journal_id'])) {
            abort_unless(
                DB::table('finance_journals')->where('id', $validated['journal_id'])->where('tenant_id', (int) $tenantId)->exists(),
                422,
                'Journal voucher does not belong to this organization.'
            );
        }

        DB::table('finance_bank_statement_lines')->where('id', $lineId)->where('tenant_id', (int) $tenantId)->update([
            'status' => $validated['status'],
            'matched_journal_id' => $validated['status'] === 'matched' ? ($validated['journal_id'] ?? null) : null,
            'matched_at' => $validated['status'] === 'matched' ? now() : null,
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => DB::table('finance_bank_statement_lines')->where('id', $lineId)->where('tenant_id', (int) $tenantId)->first()]);
    }
}
