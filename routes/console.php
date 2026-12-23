<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Every 10 seconds so that a scheduled manual deletion runs at most ~10 s after its Undo window ends.
Schedule::command('files:process')->everyTenSeconds()->withoutOverlapping(10);
