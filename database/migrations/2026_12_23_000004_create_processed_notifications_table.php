<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Consumer idempotency: a message_id that is already here is acknowledged without being handled again.
        Schema::create('processed_notifications', function (Blueprint $table) {
            $table->string('message_id', 64)->primary();
            $table->timestamp('processed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('processed_notifications');
    }
};
