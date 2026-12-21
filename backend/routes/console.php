<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| Scheduled jobs — run by the `scheduler` container (`php artisan schedule:work`).
| The scan is idempotent (every alert has a dedupe key), so running it hourly
| keeps alerts fresh without duplicates. It also refreshes overdue instalments.
*/
\Illuminate\Support\Facades\Schedule::command('notifications:scan')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();
