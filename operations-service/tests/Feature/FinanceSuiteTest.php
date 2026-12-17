<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-17
 * Task: Financial-Phase-6 - Automated Double-Entry, Security & Integration Test Suite
 */

namespace Tests\Feature;

use App\Services\Finance\FinanceLedgerService;
use App\Support\SafeCsv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FinanceSuiteTest extends TestCase
{
    use RefreshDatabase;

    public function test_gdt_coa_preset_is_idempotent_and_tenant_scoped(): void
    {
        $first = FinanceLedgerService::importGdtCoaPreset('10');
        $second = FinanceLedgerService::importGdtCoaPreset('10');
        $otherTenant = FinanceLedgerService::importGdtCoaPreset('20');

        $this->assertSame(25, $first);
        $this->assertSame(0, $second);
        $this->assertSame(25, $otherTenant);
        $this->assertSame(25, DB::table('finance_accounts')->where('tenant_id', 10)->count());
        $this->assertSame(25, DB::table('finance_accounts')->where('tenant_id', 20)->count());
    }

    public function test_journal_enforces_balance_period_lock_tenant_isolation_and_reversal(): void
    {
        FinanceLedgerService::importGdtCoaPreset('10');
        FinanceLedgerService::importGdtCoaPreset('20');

        $cash10 = FinanceLedgerService::getAccountIdByCode('10', '1010');
        $rev10 = FinanceLedgerService::getAccountIdByCode('10', '4000');
        $rev20 = FinanceLedgerService::getAccountIdByCode('20', '4000');

        // Unbalanced entry must fail
        try {
            FinanceLedgerService::createJournal('10', ['entry_date' => '2026-12-01', 'description' => 'Unbalanced'], [
                ['account_id' => $cash10, 'debit' => 100, 'credit' => 0],
                ['account_id' => $rev10, 'debit' => 0, 'credit' => 90],
            ], true);
            $this->fail('Expected unbalanced journal to throw ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines', $e->errors());
        }

        // Cross-tenant account must fail
        try {
            FinanceLedgerService::createJournal('10', ['entry_date' => '2026-12-01', 'description' => 'Cross-tenant'], [
                ['account_id' => $cash10, 'debit' => 50, 'credit' => 0],
                ['account_id' => $rev20, 'debit' => 0, 'credit' => 50],
            ], true);
            $this->fail('Expected cross-tenant account to throw ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines', $e->errors());
        }

        // Valid balanced entry + idempotency
        $j1 = FinanceLedgerService::createJournal('10', [
            'entry_date' => '2026-12-01',
            'description' => 'Opening Sales',
            'idempotency_key' => 't10:test:1',
        ], [
            ['account_id' => $cash10, 'debit' => 250.50, 'credit' => 0],
            ['account_id' => $rev10, 'debit' => 0, 'credit' => 250.50],
        ], true, 1, 'Tester');

        $jDup = FinanceLedgerService::createJournal('10', [
            'entry_date' => '2026-12-01',
            'description' => 'Opening Sales',
            'idempotency_key' => 't10:test:1',
        ], [
            ['account_id' => $cash10, 'debit' => 250.50, 'credit' => 0],
            ['account_id' => $rev10, 'debit' => 0, 'credit' => 250.50],
        ], true, 1, 'Tester');

        $this->assertSame($j1->id, $jDup->id);
        $this->assertSame('posted', $j1->status);

        // Reversal must post opposite entry and mark original reversed
        $rev = FinanceLedgerService::reverseJournal('10', (int) $j1->id, 'Duplicate entry', 1, 'Tester');
        $this->assertSame('posted', $rev->status);
        $this->assertSame($j1->id, $rev->reversal_of_id);
        $this->assertSame('reversed', DB::table('finance_journals')->find($j1->id)->status);

        // Closed period lock must reject posting
        DB::table('finance_periods')->insert([
            'tenant_id' => 10,
            'year' => 2026,
            'month' => 11,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'status' => 'closed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            FinanceLedgerService::createJournal('10', ['entry_date' => '2026-11-15', 'description' => 'Closed period'], [
                ['account_id' => $cash10, 'debit' => 10, 'credit' => 0],
                ['account_id' => $rev10, 'debit' => 0, 'credit' => 10],
            ], true);
            $this->fail('Expected closed period to reject posting.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('entry_date', $e->errors());
        }
    }

    public function test_invoice_html_escapes_xss_and_safe_csv_neutralizes_formulas(): void
    {
        $invoice = (object) [
            'invoice_number' => 'INV-202612-ABC',
            'status' => 'sent',
            'customer_name' => '<script>alert(1)</script>ACME',
            'customer_email' => 'a@b.com',
            'issue_date' => '2026-12-01',
            'due_date' => '2026-12-15',
            'currency' => 'USD',
            'subtotal' => 100,
            'tax_rate' => 10,
            'tax_total' => 10,
            'grand_total' => 110,
            'paid_amount' => 25,
        ];
        $lines = [(object) ['description' => '<b>Consulting</b>', 'quantity' => 1, 'unit_price' => 100, 'line_total' => 100]];
        $html = FinanceLedgerService::renderInvoiceHtml($invoice, $lines);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('85.00', $html);

        $stream = fopen('php://temp', 'r+');
        SafeCsv::write($stream, ['=CMD|calc', '+SUM(1,2)', 'Normal', '123.45']);
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        $this->assertStringContainsString("'=CMD|calc", $csv);
        $this->assertStringContainsString("'+SUM(1,2)", $csv);
    }

    public function test_finance_suite_routes_require_authentication_and_tiered_rbac(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/finance/'));

        $this->assertGreaterThanOrEqual(35, $routes->count());

        foreach ($routes as $route) {
            $mw = $route->gatherMiddleware();
            $this->assertContains('auth:sanctum', $mw, "Route {$route->uri()} missing auth:sanctum");
            $this->assertContains('module:finance', $mw, "Route {$route->uri()} missing module:finance");
        }

        $closeRoute = $routes->first(fn ($r) => $r->uri() === 'api/v1/finance/periods/close');
        $this->assertNotNull($closeRoute);
        $closeRole = collect($closeRoute->gatherMiddleware())->first(fn ($m) => str_starts_with($m, 'role:'));
        $this->assertStringNotContainsString('supervisor', (string) $closeRole);
        $this->assertStringNotContainsString('accountant', (string) $closeRole);
    }
}
