<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_held_carts', function (Blueprint $table) {
            $table->string('id', 64);
            $table->string('scope', 128);
            $table->json('payload');
            $table->dateTime('expires_at');
            $table->primary(['scope', 'id']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_held_carts');
    }
};
