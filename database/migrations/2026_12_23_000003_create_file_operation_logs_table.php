<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_operation_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('batch_id')->index();
            $table->uuid('file_uuid')->index();
            $table->string('original_name');
            $table->unsignedBigInteger('size');
            $table->string('action', 16);
            $table->string('reason', 16)->nullable();
            $table->unsignedTinyInteger('status_id');
            $table->unsignedTinyInteger('attempt')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->text('details')->nullable();
            $table->char('uniq_key', 32)->unique();
            $table->timestamps();

            $table->foreign('status_id')->references('id')->on('operation_statuses');
            $table->index(['status_id', 'next_attempt_at']);
            $table->index(['status_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_operation_logs');
    }
};
