<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-05
 * Task: Unified Cross-Module User Notifications Table
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_notifications')) {
            return;
        }

        Schema::create('user_notifications', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('target_role', 64)->nullable()->index();
            $table->string('category', 32)->default('system')->index();
            $table->string('severity', 16)->default('info');
            $table->string('title', 200);
            $table->text('message');
            $table->string('action_url', 255)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('read_at')->nullable()->index();
            $table->timestamps();

            $table->index(['tenant_id', 'user_id', 'read_at'], 'idx_user_notif_tenant_user_read');
            $table->index(['category', 'created_at'], 'idx_user_notif_cat_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_notifications');
    }
};
