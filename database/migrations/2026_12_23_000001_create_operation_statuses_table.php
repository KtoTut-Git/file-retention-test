<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operation_statuses', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('code', 32)->unique();
        });

        // Ids must match App\Enums\OperationStatus.
        DB::table('operation_statuses')->insert([
            ['id' => 1, 'code' => 'in_process'],
            ['id' => 2, 'code' => 'done'],
            ['id' => 3, 'code' => 'error'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('operation_statuses');
    }
};
