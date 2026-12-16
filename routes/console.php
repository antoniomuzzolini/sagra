<?php

use Illuminate\Support\Facades\Schedule;

// reminded_at on each signup keeps this idempotent across runs.
Schedule::command('shifts:send-reminders')->hourly();

// Signs of life of the scheduler and the worker, read by /health.
Schedule::command('fieste:heartbeat')->everyMinute();
