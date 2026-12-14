<?php

use App\Support\SchedulerHealth;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Shared hosting has no supervisor: ONE cron entry runs `php artisan schedule:run` every minute,
 * and the scheduler runs everything else, including the queue worker (P3-07). See DEPLOYMENT_GUIDE.md.
 */

// Heartbeat shown on the admin dashboard (warns when older than 5 minutes).
Schedule::call(fn () => SchedulerHealth::beat())
    ->everyMinute()
    ->name('scheduler-heartbeat');

// Failed jobs are kept a week for inspection.
Schedule::command('queue:prune-failed --hours=168')->daily();

// Subscriptions (P3-08): expire first, then remind about trials ending.
Schedule::command('subscriptions:expire')->dailyAt('00:15')->onOneServer()->withoutOverlapping();
Schedule::command('subscriptions:trial-reminders')->dailyAt('09:00')->onOneServer()->withoutOverlapping();

// Overdue invoice reminders to customers (P3-08).
Schedule::command('invoices:payment-reminders')->dailyAt('10:00')->onOneServer()->withoutOverlapping();

// G3-02: last month's statements of account, for companies that opted in (off by default).
Schedule::command('statements:send-monthly')->monthlyOn(1, '08:00')->onOneServer()->withoutOverlapping();

// G4-05: CHIP payments whose callback was missed, and purchase expiry.
Schedule::command('payments:sync-chip')->everyTenMinutes()->onOneServer()->withoutOverlapping();

// P2-12: nightly stock integrity check (reports drift, changes nothing).
Schedule::command('inventory:verify')->dailyAt('02:30')->onOneServer()->withoutOverlapping();

// Queue worker LAST: it can run for up to 55 seconds and the scheduler runs tasks in order.
// It drains queued mail/notifications and exits before the next minute's run.
Schedule::command('queue:work --stop-when-empty --tries=3 --max-time=55')
    ->everyMinute()
    ->withoutOverlapping(5);
