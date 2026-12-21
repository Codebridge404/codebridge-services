<?php

namespace App\Services\Pos;

use App\Services\Finance\FinanceLedgerService;
use App\Services\Finance\PosShiftPosting;
use Illuminate\Support\Facades\DB;

final class SaleVoid
{
    // Caller holds the sale lock and commits the void and approval together.
    public function reverse(object $sale, object $actor, string $reason): void
    {
        $tenant = (int) $sale->tenant_id;
        $id = $sale->id;
        $scope = ['tenant_id' => $tenant, 'sale_id' => $id];
        abort_if(DB::table('refunds')->where($scope)->exists(), 422, 'A refunded sale cannot be voided.');
        $payments = DB::table('payments')->where($scope)->lockForUpdate()->get();
        abort_if($payments->whereIn('status', ['refunded', 'partially_refunded'])->isNotEmpty(), 422, 'Payment already refunded.');

        $this->reverseFinance($sale, $actor, $reason);
        $this->restoreInventory($sale, $actor->id);
        $this->restoreCustomerBalances($sale, $payments, $actor->id);
        DB::table('payments')->where($scope)->whereIn('status', ['created', 'paid', 'pending', 'completed', 'authorized'])
            ->update(['status' => 'voided', 'updated_at' => now()]);
        DB::table('restaurant_tables')->where('tenant_id', $tenant)->where('active_sale_id', $id)
            ->update(['active_sale_id' => null, 'status' => 'vacant', 'updated_at' => now()]);
        if (DB::table('kds_tickets')->where($scope)->whereIn('status', ['pending', 'preparing', 'ready'])
            ->update(['status' => 'cancelled', 'updated_at' => now()])) {
            KitchenUpdates::notify($tenant, $sale->outlet_id);
        }
    }

    private function restoreInventory(object $sale, int $actor): void
    {
        $lines = DB::table('sale_lines')->where('tenant_id', $sale->tenant_id)->where('sale_id', $sale->id)
            ->orderBy('product_id')->orderBy('variant_id')->lockForUpdate()->get();
        foreach ($lines as $line) {
            $scope = ['tenant_id' => $sale->tenant_id, 'outlet_id' => $sale->outlet_id,
                'product_id' => $line->product_id, 'variant_id' => $line->variant_id];
            $balance = DB::table('inventory_balances')->where($scope)->lockForUpdate()->first();
            if ($balance) {
                $onHand = round($balance->on_hand + $line->quantity, 4);
                DB::table('inventory_balances')->where('tenant_id', $sale->tenant_id)->where('id', $balance->id)
                    ->update(['on_hand' => $onHand, 'available' => $onHand - $balance->reserved, 'updated_at' => now()]);
            }
            // Checkout also records movements for items without a tracked balance.
            DB::table('inventory_movements')->insert($scope + [
                'quantity_change' => $line->quantity, 'movement_type' => 'return',
                'reference_type' => 'SaleVoid', 'reference_id' => (string) $sale->id, 'created_by' => $actor,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function restoreCustomerBalances(object $sale, $payments, int $actor): void
    {
        $scope = ['tenant_id' => $sale->tenant_id, 'sale_id' => $sale->id];
        $transactions = DB::table('pos_loyalty_transactions')->where($scope)->lockForUpdate()->get();
        $changes = $transactions->groupBy('customer_id')->map(fn ($rows) => -$rows->sum('points'))->all();
        $credit = $payments->where('tender_type', 'store_credit')->where('status', 'paid')->sum('amount');
        if ($sale->customer_id) {
            $changes[$sale->customer_id] ??= 0;
            // Checkout credits floor(grand_total) directly for non-credit tenders.
            if (! $credit && $payments->isNotEmpty() && ! $sale->parent_sale_id
                && ! $transactions->where('customer_id', $sale->customer_id)->where('points', '>', 0)->count()) {
                $changes[$sale->customer_id] -= (int) floor($sale->grand_total);
            }
        }
        ksort($changes);
        foreach ($changes as $customerId => $delta) {
            $customer = DB::table('customers')->where('tenant_id', $sale->tenant_id)->where('id', $customerId)->lockForUpdate()->first();
            abort_unless($customer, 422, 'Customer not available.');
            $points = $customer->loyalty_points + $delta;
            abort_if($points < 0, 422, 'Earned loyalty points have already been spent.');
            $updates = ['loyalty_points' => $points, 'updated_at' => now()];
            // Checkout skips the customer update on schemas without a credit balance.
            if ($customerId == $sale->customer_id && ! $sale->parent_sale_id
                && (! $credit || property_exists($customer, 'store_credit'))) {
                $updates['total_spent'] = max(0, $customer->total_spent - $sale->grand_total);
                if ($credit > 0) {
                    $updates['store_credit'] = $customer->store_credit + $credit;
                }
            }
            DB::table('customers')->where('tenant_id', $sale->tenant_id)->where('id', $customerId)->update($updates);
            if ($delta) {
                DB::table('pos_loyalty_transactions')->insert($scope + ['customer_id' => $customerId, 'type' => 'void',
                    'points' => $delta, 'balance_after' => $points, 'performed_by' => $actor, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        foreach (DB::table('pos_gift_card_transactions')->where($scope)->where('type', 'redeem')->lockForUpdate()->get() as $redeemed) {
            $card = DB::table('pos_gift_cards')->where('tenant_id', $sale->tenant_id)->where('id', $redeemed->gift_card_id)->lockForUpdate()->first();
            abort_unless($card, 422, 'Missing gift card.');
            $after = round($card->current_balance + $redeemed->amount, 2);
            DB::table('pos_gift_cards')->where('tenant_id', $sale->tenant_id)->where('id', $card->id)
                ->update(['current_balance' => $after, 'status' => $card->status === 'depleted' ? 'active' : $card->status, 'updated_at' => now()]);
            DB::table('pos_gift_card_transactions')->insert($scope + ['gift_card_id' => $card->id, 'type' => 'void',
                'amount' => $redeemed->amount, 'balance_before' => $card->current_balance, 'balance_after' => $after,
                'performed_by' => $actor, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function reverseFinance(object $sale, object $actor, string $reason): void
    {
        $tenant = (string) $sale->tenant_id;
        $journals = DB::table('finance_journals')->where('tenant_id', $tenant)->where('status', 'posted');
        foreach ((clone $journals)->whereIn('source_type', ['sale', 'pos_sale'])->where('source_id', $sale->id)->get() as $journal) {
            FinanceLedgerService::reverseJournal($tenant, $journal->id, $reason, $actor->id, $actor->name);
        }
        if (! $sale->shift_id) {
            return;
        }
        DB::table('shifts')->where('tenant_id', $tenant)->where('id', $sale->shift_id)->lockForUpdate()->first();
        $shiftJournal = $journals->where('source_type', 'pos_shift')->where('source_id', $sale->shift_id)->lockForUpdate()->first();
        if (! $shiftJournal) {
            return;
        }
        // Reverse only the voided share of the closed shift.
        $tips = DB::table('pos_tips')->where('tenant_id', $tenant)
            ->where(fn ($q) => $q->where('shift_id', $sale->shift_id)->orWhereNull('shift_id'))
            ->where('sale_id', $sale->id)->selectRaw('SUM(tip_amount) as tips, SUM(service_charge) as service')->first();
        // Historical shift journals omitted gratuities. Never reverse a line they did not post.
        $posted = DB::table('finance_journal_lines')->where('tenant_id', $tenant)
            ->where('journal_id', $shiftJournal->id)->where('credit', '>', 0)->pluck('description');
        $lines = PosShiftPosting::lines((int) $tenant, $sale->grand_total, $sale->tax_total,
            $posted->contains('Staff tips payable') ? (float) $tips->tips : 0,
            $posted->contains('Service charges') ? (float) $tips->service : 0);
        foreach ($lines as &$line) {
            [$line['debit'], $line['credit']] = [$line['credit'], $line['debit']];
        }
        unset($line);
        if ($lines) {
            FinanceLedgerService::createJournal($tenant, [
                'entry_date' => now()->toDateString(), 'reference' => "VOID-{$sale->id}",
                'description' => "Void sale #{$sale->id} from shift #{$sale->shift_id}", 'outlet_id' => $sale->outlet_id,
                'source_type' => 'pos_sale_void', 'source_id' => (string) $sale->id,
                'idempotency_key' => "t{$tenant}:pos_void:{$sale->id}",
            ], $lines, true, $actor->id, $actor->name);
        }
    }
}
