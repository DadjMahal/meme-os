<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Task W-033 (ADR-0023): close runs the bus never finished.
Schedule::command('sim:reap')->everyMinute()->withoutOverlapping();
