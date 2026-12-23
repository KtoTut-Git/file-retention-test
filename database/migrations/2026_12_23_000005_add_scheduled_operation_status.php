<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Must match App\Enums\OperationStatus::Scheduled.
        DB::table('operation_statuses')->insert(['id' => 4, 'code' => 'scheduled']);
    }

    public function down(): void
    {
        DB::table('operation_statuses')->where('id', 4)->delete();
    }
};
