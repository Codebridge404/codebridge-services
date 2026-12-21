<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_provider_accounts', fn (Blueprint $table) => $table->text('webhook_secret_encrypted')->nullable());

        // Old gateway forms put encrypted signing secrets in the RSA column.
        // Leave actual PEM keys and unreadable legacy values untouched.
        DB::table('payment_provider_accounts')->whereNotNull('rsa_private_key_encrypted')->eachById(function ($row) {
            try {
                $value = Crypt::decryptString($row->rsa_private_key_encrypted);
            } catch (DecryptException) {
                return;
            }
            if (! str_contains($value, '-----BEGIN') && ! str_starts_with($value, 's:')) {
                DB::table('payment_provider_accounts')->where('id', $row->id)->update([
                    'webhook_secret_encrypted' => $row->rsa_private_key_encrypted,
                    'rsa_private_key_encrypted' => null,
                ]);
            }
        });
    }

    public function down(): void
    {
        if (DB::table('payment_provider_accounts')->whereNotNull('webhook_secret_encrypted')->whereNotNull('rsa_private_key_encrypted')->exists()) {
            throw new RuntimeException('Cannot merge signing secrets with existing RSA keys.');
        }
        DB::table('payment_provider_accounts')->whereNotNull('webhook_secret_encrypted')
            ->update(['rsa_private_key_encrypted' => DB::raw('webhook_secret_encrypted')]);
        Schema::table('payment_provider_accounts', fn (Blueprint $table) => $table->dropColumn('webhook_secret_encrypted'));
    }
};
