<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: Organization-8-15 - Billing Invoices, Domains, Staff Transfers, Org API Keys/Webhooks & Data Exports
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('tenant_billing_invoices')) {
            Schema::create('tenant_billing_invoices', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('plan_id')->nullable();
                $table->string('invoice_number', 60);
                $table->string('plan_name', 150)->nullable();
                $table->decimal('amount', 14, 2)->default(0);
                $table->string('currency', 10)->default('USD');
                $table->string('payment_method', 40)->default('khqr'); // khqr, card, bank
                $table->string('status', 20)->default('pending'); // pending, paid, void
                $table->timestamp('paid_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'invoice_number'], 'tbi_tenant_inv_uq');
            });
        }

        if (! Schema::hasTable('tenant_domains')) {
            Schema::create('tenant_domains', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->string('domain', 253)->unique();
                $table->string('cname_target', 253)->default('cname.codebridges.cloud');
                $table->string('verification_token', 80);
                $table->boolean('is_verified')->default(false);
                $table->string('ssl_status', 20)->default('pending'); // pending, provisioning, active, failed
                $table->timestamp('verified_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('org_staff_transfers')) {
            Schema::create('org_staff_transfers', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('user_id')->index();
                $table->unsignedBigInteger('from_outlet_id')->nullable();
                $table->unsignedBigInteger('to_outlet_id')->index();
                $table->date('effective_date');
                $table->boolean('retain_role')->default(true);
                $table->string('new_role', 60)->nullable();
                $table->string('notes', 300)->nullable();
                $table->unsignedBigInteger('transferred_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('org_api_keys')) {
            Schema::create('org_api_keys', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->string('name', 120);
                $table->string('key_prefix', 20);
                $table->string('key_hash', 64)->unique();
                $table->json('scopes')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('org_webhooks')) {
            Schema::create('org_webhooks', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->string('url', 500);
                $table->json('events');
                $table->text('signing_secret_encrypted');
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('tenant_data_exports')) {
            Schema::create('tenant_data_exports', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->string('reference', 60);
                $table->string('format', 20)->default('json'); // json, zip
                $table->string('status', 20)->default('ready'); // pending, ready, failed
                $table->unsignedInteger('record_count')->default(0);
                $table->unsignedBigInteger('requested_by')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'reference'], 'tde_tenant_ref_uq');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_data_exports');
        Schema::dropIfExists('org_webhooks');
        Schema::dropIfExists('org_api_keys');
        Schema::dropIfExists('org_staff_transfers');
        Schema::dropIfExists('tenant_domains');
        Schema::dropIfExists('tenant_billing_invoices');
    }
};
