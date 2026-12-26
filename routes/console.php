<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('attendance:recalculate --days=1')->dailyAt('01:00');
Schedule::command('documents:sweep')->dailyAt('02:00');
Schedule::command('uploads:reconcile-storage')->dailyAt('03:00');
Schedule::command('uploads:gc --apply')->weeklyOn(0, '04:30')->withoutOverlapping();
Schedule::command('weekly-plans:remind')->dailyAt('07:30');
Schedule::command('meetings:send-reminders')->everyFiveMinutes();
Schedule::command('activities:send-reminders')->everyFiveMinutes();

// Drain queued jobs (proposal emails, attendance calcs) each minute —
// replaces a persistent queue:work daemon when a worker can't run.
Schedule::command('queue:work --stop-when-empty')->everyMinute()->withoutOverlapping();
