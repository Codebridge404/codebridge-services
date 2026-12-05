<?php

use App\Support\SchemaGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('outlets') && ! SchemaGuard::hasColumn('outlets', 'uuid')) {
            Schema::table('outlets', function (Blueprint $table) {
                $table->uuid('uuid')->nullable()->index()->after('id');
            });
        }

        if (Schema::hasTable('sales')) {
            if (! SchemaGuard::hasColumn('sales', 'internal_reference')) {
                Schema::table('sales', function (Blueprint $table) {
                    $table->string('internal_reference', 64)->nullable()->unique()->after('receipt_number');
                });
            }

            // Replace global receipt_number uniqueness with tenant + outlet scoped uniqueness
            try {
                Schema::table('sales', function (Blueprint $table) {
                    $table->dropUnique(['receipt_number']);
                });
            } catch (\Throwable $e) {
                // Index may already have been dropped or renamed in this environment
            }

            if (SchemaGuard::hasColumn('sales', 'tenant_id')) {
                try {
                    Schema::table('sales', function (Blueprint $table) {
                        $table->unique(['tenant_id', 'outlet_id', 'receipt_number'], 'uq_sales_tenant_outlet_receipt_number');
                    });
                } catch (\Throwable $e) {
                    // Composite unique index already exists
                }
            }
        }

        if (! Schema::hasTable('receipt_sequences')) {
            Schema::create('receipt_sequences', function (Blueprint $table) {
                $table->id();
                $table->string('tenant_key', 64);
                $table->unsignedBigInteger('outlet_id');
                $table->unsignedBigInteger('last_number')->default(0);
                $table->timestamps();

                $table->unique(['tenant_key', 'outlet_id'], 'uq_receipt_sequences_tenant_outlet');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('receipt_sequences');

        if (Schema::hasTable('sales')) {
            try {
                Schema::table('sales', function (Blueprint $table) {
                    $table->dropUnique('uq_sales_tenant_outlet_receipt_number');
                });
            } catch (\Throwable $e) {
            }

            if (SchemaGuard::hasColumn('sales', 'internal_reference')) {
                Schema::table('sales', function (Blueprint $table) {
                    $table->dropColumn('internal_reference');
                });
            }
        }
    }
};
