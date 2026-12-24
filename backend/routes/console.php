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

// Answers from TTN for the e-invoices sent to El Fatoora (does nothing until configured).
\Illuminate\Support\Facades\Schedule::command('einvoices:refresh')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Monthly shares of prepaid expenses and deferred income (catches up missed days).
\Illuminate\Support\Facades\Schedule::command('deferrals:post')
    ->timezone('Africa/Tunis')
    ->dailyAt('00:15')
    ->withoutOverlapping()
    ->onOneServer();

// Closing report of the cash register for days that are over (catches up missed days).
\Illuminate\Support\Facades\Schedule::command('pos:close-days')
    ->timezone('Africa/Tunis')
    ->dailyAt('00:05')
    ->withoutOverlapping()
    ->onOneServer();

// Scanned papers: read (one at a time, the model is slow) and booked when clear.
\Illuminate\Support\Facades\Schedule::command('scans:read')
    ->everyTenSeconds()
    ->withoutOverlapping(30)
    ->onOneServer()
    ->runInBackground();
