<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-02
 * Task: Dynamic Client Tiers Table & Widen tenants.client_tier
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_tiers', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('code', 60)->unique();
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->unsignedInteger('default_max_outlets')->default(1);
            $table->unsignedInteger('default_max_registers')->default(2);
            $table->unsignedInteger('default_max_users')->default(5);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        if (Schema::hasTable('tenants') && Schema::hasColumn('tenants', 'client_tier')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->string('client_tier', 60)->default('business_runner')->change();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('client_tiers');
    }
};
