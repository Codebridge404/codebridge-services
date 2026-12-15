<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meeting_room_issues', fn (Blueprint $table) => $table->unsignedBigInteger('reported_by')->nullable()->change());
    }

    public function down(): void
    {
        if (DB::table('meeting_room_issues')->whereNull('reported_by')->doesntExist()) {
            Schema::table('meeting_room_issues', fn (Blueprint $table) => $table->unsignedBigInteger('reported_by')->nullable(false)->change());
        }
    }
};
