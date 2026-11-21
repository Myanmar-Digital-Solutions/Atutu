<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Models live under app/Modules, not the default app/Models discovery path.
Schedule::command('model:prune', ['--path' => 'app/Modules'])->daily();

Schedule::command('health:heartbeat')->everyMinute()->withoutOverlapping();

Schedule::command('calls:expire-stale')->everyMinute()->withoutOverlapping();

Schedule::command('jobs:maintain')->dailyAt('07:30')->withoutOverlapping();

Schedule::command('hire:expire')->everyMinute()->withoutOverlapping();

Schedule::command('hire:session-reminders')->everyFifteenMinutes()->withoutOverlapping();

Schedule::command('hire:auto-approve')->hourly()->withoutOverlapping();

Schedule::command('hire:payment-reminders')->hourly()->withoutOverlapping();

Schedule::command('hire:reconcile-ratings')->daily()->withoutOverlapping();

Schedule::command('hire:reconcile-commissions')->daily()->withoutOverlapping();

Schedule::command('moments:purge-deleted')->daily()->withoutOverlapping();

Schedule::command('ads:settle')->everyFiveMinutes()->withoutOverlapping();

// Play bonuses queue when platform revenue cannot cover them; this drains that backlog.
Schedule::command('shorts:pay-bonuses')->everyTenMinutes()->withoutOverlapping();

Schedule::command('donations:process-recurring')->everyFifteenMinutes()->withoutOverlapping();

Schedule::command('bookings:settle')->everyTenMinutes()->withoutOverlapping();

Schedule::command('wallet:expire')->everyMinute()->withoutOverlapping();

Schedule::command('locations:expire')->everyMinute()->withoutOverlapping();

Schedule::command('taxi:sweep')->everyMinute()->withoutOverlapping();

Schedule::command('savings:process')->everyTenMinutes()->withoutOverlapping();

Schedule::command('memberships:expire')->hourly()->withoutOverlapping();
Schedule::command('memberships:renew')->hourlyAt(10)->withoutOverlapping();
Schedule::command('memberships:remind')->dailyAt('08:15')->withoutOverlapping();

Schedule::command('mingalarpar:expire')->hourly()->withoutOverlapping();
Schedule::command('mingalarpar:market:maintain')->everyMinute()->withoutOverlapping();

Schedule::command('marketplace:expire')->hourly()->withoutOverlapping();

Schedule::command('pointbid:expire')->everyMinute()->withoutOverlapping();

Schedule::command('trade:close-tenders')->everyMinute()->withoutOverlapping();
Schedule::command('trade:open-tenders')->everyMinute()->withoutOverlapping();
Schedule::command('trade:expire-agreements')->hourly()->withoutOverlapping();
Schedule::command('trade:reconcile --json')->dailyAt('02:15')->withoutOverlapping();
Schedule::command('trade:verify-audit')->dailyAt('02:30')->withoutOverlapping();
Schedule::command('trade:expire-verifications')->dailyAt('02:45')->withoutOverlapping();

Schedule::command('shop:release-abandoned-orders')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('shop:retry-vendor-payouts')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('payments:retry-settlement')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('ledger:reconcile --json')->dailyAt('03:00')->withoutOverlapping();

// Books follows the money: the wallet feed is mirrored hourly so a merchant's
// ledger is never a day behind, and due dates are swept once a day.
Schedule::command('books:sync')->hourlyAt(35)->withoutOverlapping();
Schedule::command('books:mark-overdue')->dailyAt('00:20')->withoutOverlapping();
// Recurring billing runs after the overdue sweep, so a document it raises today
// is dated and numbered alongside the ones the day just closed.
Schedule::command('books:run-recurring')->dailyAt('00:35')->withoutOverlapping();

// Desk measures the promises it made: a breach an hour old is a breach the
// dashboard should already be showing, so the pass runs often rather than nightly.
Schedule::command('desk:sla-sweep')->everyTenMinutes()->withoutOverlapping();

Schedule::command('business-accounts:renew')->hourlyAt(5)->withoutOverlapping();
Schedule::command('business-accounts:expire')->hourlyAt(20)->withoutOverlapping();
Schedule::command('business-accounts:remind')->dailyAt('08:00')->withoutOverlapping();
Schedule::command('business-broadcasts:dispatch')->everyMinute()->withoutOverlapping();

Schedule::command('webhooks:retry-failed')->everyTenMinutes()->withoutOverlapping();

Schedule::command('outbox:relay')->everyMinute()->withoutOverlapping();

Schedule::command('media:scan-pending')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('devices:prune-locations')->daily()->withoutOverlapping();

Schedule::command('weather:monitor')->everyFifteenMinutes()->withoutOverlapping();

Schedule::command('trip-alerts:expire')->everyTenMinutes()->withoutOverlapping();

Schedule::command('cinema:showtime-reminders')->everyThirtyMinutes()->withoutOverlapping();

// A partner feed publishes a card once, and the hub is judged on being ready before
// the night. Twice a day is enough to catch a late change without fetching all day.
Schedule::command('live:import-fixtures')->cron('25 5,17 * * *')->withoutOverlapping();

Schedule::command('lost-found:expire')->everyTenMinutes()->withoutOverlapping();

// The command refuses to spend AI calls while atutu.ai_layout.enabled is off.
Schedule::command('ai:layouts:generate --queue')->hourly()->withoutOverlapping();

Schedule::command('sanctum:prune-expired --hours=48')->daily();

Schedule::command('queue:prune-failed --hours=168')->daily();
