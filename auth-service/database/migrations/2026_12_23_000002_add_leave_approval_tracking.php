<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hrm_leave_requests', function (Blueprint $table) {
            $table->foreignId('first_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('first_approved_at')->nullable();
            $table->string('first_approval_role', 50)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('hrm_leave_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('first_approved_by');
            $table->dropColumn(['first_approved_at', 'first_approval_role']);
        });
    }
};
