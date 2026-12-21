<?php

namespace App\Services\Finance;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

final class PosShiftPosting
{
    // Both callers hold a transaction until the journal and any link are saved.
    public static function post(int $tenant, int $id, object $actor): array
    {
        $shift = DB::table('shifts')->where('tenant_id', $tenant)->where('id', $id)->lockForUpdate()->first();
        abort_unless($shift, 404, 'Shift not found.');
        abort_unless($shift->status === 'closed', 422, 'Close the shift before posting.');
        $postedAt = $shift->closed_at ?? $shift->opened_at;
        abort_unless($postedAt, 422, 'Missing shift date.');
        $date = Carbon::parse($postedAt)->toDateString();

        $sales = DB::table('sales')->where('tenant_id', $tenant)->where('shift_id', $id)->where('status', 'completed');
        $totals = (clone $sales)->selectRaw('SUM(grand_total) as gross, SUM(tax_total) as tax')->first();
        $gross = round((float) $totals->gross, 2);
        $tax = round((float) $totals->tax, 2);
        $tips = DB::table('pos_tips')->where('tenant_id', $tenant)
            ->where(fn ($q) => $q
                ->where(fn ($tip) => $tip->whereNull('sale_id')->where('shift_id', $id))
                ->orWhere(fn ($tip) => $tip->whereIn('sale_id', $sales->select('id'))
                    ->where(fn ($scope) => $scope->whereNull('shift_id')->orWhere('shift_id', $id))))
            ->selectRaw('SUM(tip_amount) as tips, SUM(service_charge) as service')->first();
        $gratuity = round((float) $tips->tips, 2);
        $service = round((float) $tips->service, 2);
        $extra = round($gratuity + $service, 2);
        $journal = null;
        if ($gross + $extra > 0) {
            $key = "t{$tenant}:pos_shift:{$id}";
            $journal = DB::table('finance_journals')->where('tenant_id', $tenant)
                ->whereIn('idempotency_key', [$key, "pos-shift-link-{$tenant}-{$id}"])->lockForUpdate()->first();
            if (! $journal) {
                $journal = self::journal($tenant, $shift, $actor, $date, $key, $gross, $tax, $gratuity, $service);
            }
            abort_unless($journal->status === 'posted', 422, 'Review the existing shift journal before posting.');
        }

        return [$shift, $gross, $tax, $extra, $journal];
    }

    public static function lines(int $tenant, float $gross, float $tax, float $tips, float $service): array
    {
        abort_if($gross < $tax || min($gross, $tax, $tips, $service) < 0, 422, 'Invalid shift totals.');
        $lines = [];
        foreach ([
            ['1010', 'Receipts', round($gross + $tips + $service, 2)],
            ['4000', 'Net sales', -round($gross - $tax, 2)],
            ['2100', 'Output VAT', -$tax],
            ['2200', 'Staff tips payable', -$tips],
            ['4100', 'Service charges', -$service],
        ] as [$code, $description, $amount]) {
            if ($amount != 0) {
                $lines[] = ['account_id' => FinanceLedgerService::getAccountIdByCode((string) $tenant, $code),
                    'debit' => max(0, $amount), 'credit' => max(0, -$amount), 'description' => $description];
            }
        }

        return $lines;
    }

    private static function journal(int $tenant, object $shift, object $actor, string $date, string $key,
        float $gross, float $tax, float $tips, float $service): object
    {
        return FinanceLedgerService::createJournal((string) $tenant, [
            'entry_date' => $date, 'reference' => "POS-SHIFT-{$shift->id}",
            'description' => "POS Shift #{$shift->id} Auto-Post", 'outlet_id' => $shift->outlet_id,
            'source_type' => 'pos_shift', 'source_id' => (string) $shift->id, 'idempotency_key' => $key,
        ], self::lines($tenant, $gross, $tax, $tips, $service), true, $actor->id, $actor->name);
    }
}
