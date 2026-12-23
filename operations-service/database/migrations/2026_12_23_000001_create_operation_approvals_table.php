<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operation_approvals', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->string('domain', 32);
            $table->char('action_hash', 64);
            $table->unsignedBigInteger('first_approver');
            $table->unsignedBigInteger('second_approver')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operation_approvals');
    }
};
