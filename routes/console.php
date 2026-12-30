<?php

use App\Domains\Stock\Models\InventoryResetRun;
use App\Services\UpdateService;
use App\Support\SchedulerHealth;
use Illuminate\Foundation\Inspiring;
use Illuminate\Queue\Failed\PrunableFailedJobProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('inventory:check-reorder-points')->dailyAt('06:00');
Schedule::command('inventory:replenish-variants')->dailyAt('06:10')->withoutOverlapping(30);

// Dedicated, durable queue: atomically enqueued with its operation record,
// independent of a site's ordinary Redis/SQS/synchronous queue configuration.
Schedule::command('queue:work inventory-resets --queue=inventory-resets --stop-when-empty --max-time=50 --timeout=900 --tries=1')
    ->everyMinute()->withoutOverlapping(30)->runInBackground()
    ->when(fn (): bool => InventoryResetRun::whereIn('status', ['pending', 'running'])->exists());

// Drain the database queue (mail, webhooks) on hosts with no queue worker.
// Failed jobs are tried three times, waiting 1, 5 and 15 minutes between
// attempts. Each run stops taking new jobs after 50 seconds, then finishes its current
// job (which may take up to 600 seconds). withoutOverlapping prevents another
// scheduled worker starting meanwhile; its lock lapses after 15 minutes so a
// killed worker does not stop the queue for a day (a second worker meanwhile
// is safe: each job is reserved by one worker). See config/queue.php
// `run_via_scheduler`.
Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3 --backoff=60,300,900')
    ->everyMinute()
    ->withoutOverlapping(15)
    ->when(fn (): bool => (bool) config('queue.run_via_scheduler'));

// Heartbeat for the dashboard's "scheduler is not running" warning.
Schedule::call(fn () => app(SchedulerHealth::class)->beat())
    ->everyMinute()
    ->name(SchedulerHealth::HEARTBEAT_EVENT);

// The overlap locks below lapse after 30 to 120 minutes (Laravel's default is
// 24 hours), so a task killed mid-run is skipped for a while, not for a day.

// Scheduled cycle counts: turn every due schedule into a draft stock audit.
// Hourly, so a schedule's run time is honoured to within the hour.
Schedule::command('inventory:run-cycle-counts')->hourly()->withoutOverlapping(60);

// Scheduled saved-report emails. Schedules are set to the minute in the
// organization's time zone; each run sends whatever has come due since the
// last one and claims it, so overlapping runs never double-send.
Schedule::command('reports:send-scheduled')->everyFifteenMinutes()->withoutOverlapping(60);

// Stock reservations past their expiry stopped counting when they expired;
// release them so their owners hear about it (stock_reservation_released).
Schedule::command('reservations:release-expired')->everyFiveMinutes()->withoutOverlapping(30);

// Safety net: fulfil any backorder whose stock is now available, in case a
// stock-increase path did not reconcile it directly (stock_adjusted hook).
Schedule::command('inventory:reconcile-backorders')->everyFifteenMinutes()->withoutOverlapping(60);

// Carrier tracking poll for in-transit shipments (backstop for the EasyPost
// webhook). Rate-limited per organization inside the command.
Schedule::command('shipping:track')->everyThirtyMinutes()->withoutOverlapping(60);

// Exchange rates for purchase orders in a supplier's currency. Hourly, so
// each organization's chosen frequency (and back-off after a failure) is
// honoured to within the hour; identical requests are made once per run.
Schedule::command('exchange-rates:sync')->hourly()->withoutOverlapping(60);

// Retention pruning — see PruneActivityLogsCommand and
// PruneWebhookDeliveriesCommand for the rationale (PII, table-size
// runaway). Run nightly at off-peak times. Defaults are conservative:
// 365 days for activity logs, 30 days for non-failed webhook
// deliveries; operators can override per their compliance policy.
Schedule::command('activity-logs:prune')->dailyAt('03:00')->withoutOverlapping(120);
Schedule::command('webhooks:prune')->dailyAt('03:30')->withoutOverlapping(120);

// Queued export files past config('exports.retention_days'); capped per run
// (see PruneDataExportsCommand) so a backlog clears over several nights.
Schedule::command('exports:prune')->dailyAt('03:45')->withoutOverlapping(120);

// Failed jobs older than queue.failed.prune_hours (QUEUE_FAILED_PRUNE_HOURS,
// 30 days by default), where the failed job store can prune.
Schedule::command('queue:prune-failed', ['--hours' => (int) config('queue.failed.prune_hours', 720)])
    ->dailyAt('03:50')->withoutOverlapping(120)
    ->when(fn (): bool => app('queue.failer') instanceof PrunableFailedJobProvider);

// Expired rows of the database cache store (see PruneExpiredCacheRowsCommand).
Schedule::command('cache:prune-expired-rows')->dailyAt('03:55')->withoutOverlapping(120);

// Update downloads and extracted packages a crashed or interrupted update
// left in storage/app/temp (see CleanUpdateTempFilesCommand). A day old at
// least, so a running update's files are never touched.
Schedule::command('update:clean-temp --older-than=24')->dailyAt('04:00');

// Paid plugin licences: refresh each connected organization's signed
// entitlements from the marketplace once a day.
Schedule::command('marketplace:refresh-entitlements')->dailyAt('04:15')->withoutOverlapping(120);

// Scan station history: scans and closed sessions older than
// scanning.history_days (SCAN_HISTORY_DAYS, 180 by default). The core
// records the scans made (adjustments, transfers, shipments, audit counts)
// are untouched; open sessions are kept whatever their age.
Schedule::command('scan:prune-history', ['--days' => (int) config('scanning.history_days', 180)])
    ->dailyAt('04:20')->withoutOverlapping(120);

// An update started on the Updates page and handed to the scheduler (see
// UpdateController::update()): run in CLI PHP, with no web time limit or
// proxy timeout. In this process rather than a child one, so hosts that
// disable proc_open still run it; even in maintenance mode, since the update
// puts the site there itself; with no overlap lock, as the update's run lock
// guards it. Kept last: after an update nothing else should run in this
// process, which still holds the old code.
Schedule::call(fn (): bool => Artisan::call('app:update', ['--run-requested' => true]) === 0)
    ->everyMinute()
    ->evenInMaintenanceMode()
    ->name(UpdateService::RUN_REQUESTED_TASK);
