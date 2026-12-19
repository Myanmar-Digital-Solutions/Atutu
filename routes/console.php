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

// Runs whether or not recording is switched on: retention is a promise about captures
// that already exist, so a platform opting out must not leave people's voice files
// sitting past their window.
Schedule::command('calls:prune-recordings')->hourly()->withoutOverlapping();

// A seat nobody claimed is a phantom until this passes: the next person in line keeps pairing
// against an app that was closed minutes ago. Faster than the TTL so a queue self-heals.
Schedule::command('mate:expire-queue')->everyTwoMinutes()->withoutOverlapping();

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

// Ticks the live window so a streamed event's banner flips the moment it goes
// on air or ends; the two-minute look-back window must see each minute's tick.
Schedule::command('bookings:live-transitions')->everyMinute()->withoutOverlapping();

Schedule::command('wallet:expire')->everyMinute()->withoutOverlapping();

Schedule::command('locations:expire')->everyMinute()->withoutOverlapping();

Schedule::command('taxi:sweep')->everyMinute()->withoutOverlapping();

Schedule::command('savings:process')->everyTenMinutes()->withoutOverlapping();

Schedule::command('memberships:expire')->hourly()->withoutOverlapping();
Schedule::command('memberships:renew')->hourlyAt(10)->withoutOverlapping();
Schedule::command('memberships:remind')->dailyAt('08:15')->withoutOverlapping();

/*
 * City Rewards points expire at the end of the equivalent month one year after they
 * were earned, so the close only has to run once a day; the batch carries its own
 * `expires_at` and the command never guesses at it.
 */
Schedule::command('rewards:expire-points')->dailyAt('01:20')->withoutOverlapping();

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

// Reconcile moves the day on; verify proves the result still nets to zero. A
// failing run exits non-zero, which is the alarm — so it runs even though it
// changes nothing itself.
Schedule::command('ledger:verify --json')->dailyAt('03:10')->withoutOverlapping();

// The books beside the money ledger — loyalty points, game rewards, pawn loans,
// COD cash — keep their own columns by design; this is the standing proof that
// they still agree with their own histories. Non-zero exit is the alarm.
Schedule::command('books:verify --json')->dailyAt('03:20')->withoutOverlapping();

// Books follows the money: the wallet feed is mirrored hourly so a merchant's
// ledger is never a day behind, and due dates are swept once a day.
Schedule::command('books:sync')->hourlyAt(35)->withoutOverlapping();
Schedule::command('books:mark-overdue')->dailyAt('00:20')->withoutOverlapping();
// Chasing a debt only makes sense once the day knows which debts are late, so
// the reminders run after the overdue sweep rather than beside it.
Schedule::command('books:send-reminders')->dailyAt('07:30')->withoutOverlapping();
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

// A scan export is a passport or a land deed wearing a download link. Its row stops being
// readable at `expires_at`, so the sweep runs hourly rather than nightly — the sooner the
// bytes go, the shorter the window where a lost disk means a lost identity.
Schedule::command('docscan:prune-exports')->hourlyAt(41)->withoutOverlapping();

Schedule::command('weather:monitor')->everyFifteenMinutes()->withoutOverlapping();

Schedule::command('trip-alerts:expire')->everyTenMinutes()->withoutOverlapping();

Schedule::command('cinema:showtime-reminders')->everyThirtyMinutes()->withoutOverlapping();

// A partner feed publishes a card once, and the hub is judged on being ready before
// the night. Twice a day is enough to catch a late change without fetching all day.
Schedule::command('live:import-fixtures')->cron('25 5,17 * * *')->withoutOverlapping();

Schedule::command('lost-found:expire')->everyTenMinutes()->withoutOverlapping();

// Each source says how often it may be polled; --due runs the ones whose clock is
// up. Nothing here is published — collecting only fills the approval queue.
Schedule::command('harvest:run --due')->hourlyAt(47)->withoutOverlapping(55);

// World gold is a multiplication, not a report, so it is recomputed right after the
// harvest that may have changed the spot ounce or the dollar rate. Idempotent: a run
// whose inputs have not moved writes nothing.
Schedule::command('prices:derive')->hourlyAt(52)->withoutOverlapping(6);

// Proposal history is kept for the audit trail, then retired; decided rows stay.
Schedule::command('harvest:prune')->weeklyOn(1, '3:30')->withoutOverlapping();

// Every pass is bounded by grabit.limits.pump_seconds, so a tick that overruns simply
// leaves the file on the queue: the next one resumes at the offset already written
// rather than starting the download again. The mutex expires in five minutes, which is
// longer than any pass can take and short enough that a killed worker is forgotten.
Schedule::command('grabit:pump --limit=2')->everyMinute()->withoutOverlapping(5);

// A stored copy is temporary: retention expires, a dead worker's claim is released, and
// part files nothing points at are deleted.
Schedule::command('grabit:sweep')->hourlyAt(35)->withoutOverlapping();

// The command refuses to spend AI calls while atutu.ai_layout.enabled is off.
Schedule::command('ai:layouts:generate --queue')->hourly()->withoutOverlapping();

// Workspace scheduled tasks carry only their next run time, so the dispatcher is
// polled every minute; a due task is caught up rather than kept waiting for an
// hourly window it was never pinned to.
Schedule::command('workflow:dispatch-scheduled-tasks')->everyMinute()->withoutOverlapping();

Schedule::command('sanctum:prune-expired --hours=48')->daily();

Schedule::command('queue:prune-failed --hours=168')->daily();

// Paid storage: a window renews before it ends, a lapsed window closes and the policy
// then decides what the bytes already there mean, and the gauge is re-derived nightly
// from the rows that own the bytes rather than trusted from cache.
Schedule::command('cloud:renew')->hourlyAt(20)->withoutOverlapping();
Schedule::command('cloud:expire')->hourlyAt(40)->withoutOverlapping();
Schedule::command('cloud:remind')->dailyAt('08:20')->withoutOverlapping();
Schedule::command('cloud:enforce --limit=300')->hourlyAt(55)->withoutOverlapping();
Schedule::command('cloud:reconcile --limit=2000')->dailyAt('03:10')->withoutOverlapping();
// A deleted account has no one left to empty its locker, so this pass reports what is still
// held and leaves the deletion to an operator who has read the report.
Schedule::command('cloud:reclaim')->weeklyOn(1, '04:10')->withoutOverlapping();

// Borrowing is a promise on a calendar: members are reminded two days before their fortnight
// is collected, and a chapter written the night before should appear at dawn without an editor
// at a keyboard. Ten minutes is finer than either promise needs, and the same pass closes the
// loans nobody renewed.
Schedule::command('ebooks:settle-rentals --limit=120')->everyTenMinutes()->withoutOverlapping();

// A conversation deleted for its last member takes its messages and calls with it, but the
// inbox rows written for them are never touched, so they stay behind promising a screen that
// is now empty. Sweep once a night; the pass only deletes what it can prove has no target.
Schedule::command('notifications:prune-dangling')->dailyAt('04:30')->withoutOverlapping();
