<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-07
 * Task: Per-Recipient Notification Read & Dismiss State Table
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_notification_states')) {
            return;
        }

        Schema::create('user_notification_states', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('notification_id')->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamps();

            $table->unique(['notification_id', 'user_id'], 'uq_user_notif_state_notif_user');
            $table->index(['user_id', 'dismissed_at', 'read_at'], 'idx_user_notif_state_user_dismiss_read');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_notification_states');
    }
};
