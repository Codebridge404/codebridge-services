<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-05
 * Task: Meeting Management Phases 2-4 Schema (Catering, Video Bridge, Feedback, Cost Center, Visitor Passes, Multi-Branch)
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('meetings')) {
            Schema::table('meetings', function (Blueprint $table) {
                if (! Schema::hasColumn('meetings', 'catering_budget')) {
                    $table->decimal('catering_budget', 12, 2)->default(0);
                }
                if (! Schema::hasColumn('meetings', 'catering_items_json')) {
                    $table->json('catering_items_json')->nullable();
                }
                if (! Schema::hasColumn('meetings', 'video_provider')) {
                    $table->string('video_provider', 32)->nullable();
                }
                if (! Schema::hasColumn('meetings', 'cost_center')) {
                    $table->string('cost_center', 120)->nullable();
                }
                if (! Schema::hasColumn('meetings', 'expense_synced_at')) {
                    $table->timestamp('expense_synced_at')->nullable();
                }
                if (! Schema::hasColumn('meetings', 'outlet_id')) {
                    $table->unsignedBigInteger('outlet_id')->nullable()->index();
                }
                if (! Schema::hasColumn('meetings', 'timezone')) {
                    $table->string('timezone', 64)->default('UTC');
                }
            });
        }

        if (Schema::hasTable('meeting_rooms')) {
            Schema::table('meeting_rooms', function (Blueprint $table) {
                if (! Schema::hasColumn('meeting_rooms', 'outlet_id')) {
                    $table->unsignedBigInteger('outlet_id')->nullable()->index();
                }
                if (! Schema::hasColumn('meeting_rooms', 'timezone')) {
                    $table->string('timezone', 64)->default('UTC');
                }
            });
        }

        if (! Schema::hasTable('meeting_feedback')) {
            Schema::create('meeting_feedback', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->nullable()->index();
                $table->unsignedBigInteger('meeting_id')->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('attendee_name', 160)->nullable();
                $table->unsignedTinyInteger('rating');
                $table->unsignedTinyInteger('room_rating')->nullable();
                $table->unsignedTinyInteger('av_rating')->nullable();
                $table->text('comments')->nullable();
                $table->timestamps();

                $table->index(['meeting_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('meeting_visitor_passes')) {
            Schema::create('meeting_visitor_passes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->nullable()->index();
                $table->unsignedBigInteger('meeting_id')->index();
                $table->string('visitor_name', 160);
                $table->string('visitor_email', 190)->nullable();
                $table->string('visitor_company', 160)->nullable();
                $table->string('visitor_phone', 64)->nullable();
                $table->string('pass_code', 64)->unique();
                $table->string('status', 32)->default('issued');
                $table->timestamp('checked_in_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('meeting_visitor_passes');
        Schema::dropIfExists('meeting_feedback');

        if (Schema::hasTable('meeting_rooms')) {
            Schema::table('meeting_rooms', function (Blueprint $table) {
                if (Schema::hasColumn('meeting_rooms', 'timezone')) {
                    $table->dropColumn('timezone');
                }
            });
        }

        if (Schema::hasTable('meetings')) {
            Schema::table('meetings', function (Blueprint $table) {
                $cols = array_filter([
                    'catering_budget',
                    'catering_items_json',
                    'video_provider',
                    'cost_center',
                    'expense_synced_at',
                    'outlet_id',
                    'timezone',
                ], fn ($col) => Schema::hasColumn('meetings', $col));

                if (! empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
