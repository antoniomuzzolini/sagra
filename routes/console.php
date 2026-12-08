<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// reminded_at on each signup keeps this idempotent across runs.
Schedule::command('shifts:send-reminders')->hourly();

// Signs of life of the scheduler and the worker, read by /health.
Schedule::command('fieste:heartbeat')->everyMinute();
