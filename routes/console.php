<?php

use App\Services\Licensing\LicenseState;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Activity-trail partitions must exist before their month starts (rows of a month
// without one land in the default partition). Daily and idempotent, months ahead.
// Runs even without a valid license: a missed month could never get its partition.
Schedule::command('audit:change-log-partitions')->dailyAt('03:10')->onOneServer()->withoutOverlapping();

// Idle access sessions expire (D74, V7.38). Security housekeeping, so it runs even
// without a valid license: a locked installation still signs idle users out.
Schedule::command('identity:expire-idle-sessions')->everyFiveMinutes()->onOneServer()->withoutOverlapping();

// Everything else is background work a locked installation does not do (design 09 §3).
Schedule::when(fn (): bool => app(LicenseState::class)->allowsOperation())->group(function (): void {
    // Access to a building counts until its last day; this ends the grant and its placements after it.
    Schedule::command('tenancy:expire-access-grants')->hourly()->onOneServer()->withoutOverlapping();

    // Reminders about unpaid bills, at an hour people are awake. A missed day is made up for the next.
    Schedule::command('notifications:remind-customers')->dailyAt('10:00')->timezone('Asia/Dhaka')->onOneServer()->withoutOverlapping();

    // DB-IP publishes the City Lite database at the start of each month.
    Schedule::command('audit:geoip-update')->monthlyOn(3, '04:00')->onOneServer()->withoutOverlapping();
});
