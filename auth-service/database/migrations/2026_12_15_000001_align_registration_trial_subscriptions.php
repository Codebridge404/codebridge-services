<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('tenant_subscriptions')
            ->where('status', 'pending')
            ->where('notes', '14-day free trial period.')
            ->whereNull('trial_ends_at')
            ->whereNotNull('expires_at')
            ->whereIn('tenant_id', DB::table('tenants')->select('id')->where('status', 'trial'))
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')->from('subscription_payments')
                    ->whereColumn('subscription_payments.tenant_subscription_id', 'tenant_subscriptions.id');
            })
            ->update(['status' => 'trial', 'trial_ends_at' => DB::raw('expires_at'), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Converted rows remain valid trials after a rollback. Do not reset live billing state.
    }
};
