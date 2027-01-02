<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('chacha:payout-webhooks:process --limit=100')->everyMinute()->withoutOverlapping();
Schedule::command('chacha:franchise-compliance-reminders')->dailyAt('08:00')->withoutOverlapping();
Schedule::command('chacha:supplier-compliance-reminders')->dailyAt('08:15')->withoutOverlapping();
Schedule::command('chacha:rider-shifts:maintain --days=14')->everyThirtyMinutes()->withoutOverlapping();
Schedule::command('chacha:rider-insurance:expire')->dailyAt('00:20')->withoutOverlapping();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
