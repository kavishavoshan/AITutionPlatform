<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// AIT-024: reject stale pending files, remove rejected, unreferenced and
// orphaned private file objects.
Schedule::command('academic-files:prune-orphans')->hourly()->withoutOverlapping();

// AIT-025: budget reservations never settled by a worker become uncertain.
Schedule::command('ai:reconcile-reservations')->everyFifteenMinutes()->withoutOverlapping();
