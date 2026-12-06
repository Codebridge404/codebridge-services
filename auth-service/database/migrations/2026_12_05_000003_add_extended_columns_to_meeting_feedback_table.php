<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-05
 * Task: Extend existing meeting_feedback table with tenant_id, user_id, room_rating, av_rating
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('meeting_feedback')) {
            Schema::table('meeting_feedback', function (Blueprint $table) {
                if (! Schema::hasColumn('meeting_feedback', 'tenant_id')) {
                    $table->unsignedBigInteger('tenant_id')->nullable()->index();
                }
                if (! Schema::hasColumn('meeting_feedback', 'user_id')) {
                    $table->unsignedBigInteger('user_id')->nullable()->index();
                }
                if (! Schema::hasColumn('meeting_feedback', 'attendee_name')) {
                    $table->string('attendee_name', 160)->nullable();
                }
                if (! Schema::hasColumn('meeting_feedback', 'room_rating')) {
                    $table->unsignedTinyInteger('room_rating')->nullable();
                }
                if (! Schema::hasColumn('meeting_feedback', 'av_rating')) {
                    $table->unsignedTinyInteger('av_rating')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('meeting_feedback')) {
            Schema::table('meeting_feedback', function (Blueprint $table) {
                $cols = array_filter(
                    ['tenant_id', 'user_id', 'attendee_name', 'room_rating', 'av_rating'],
                    fn ($col) => Schema::hasColumn('meeting_feedback', $col)
                );
                if (! empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
