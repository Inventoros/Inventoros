<?php

declare(strict_types=1);

namespace App\Support;

use Cron\CronExpression;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the background machinery is actually running.
 *
 * A scheduled closure records a heartbeat every minute. On shared hosting
 * nothing else tells an admin that the cron job was never added, or that
 * queued mail and webhooks are piling up, so the dashboard shows the
 * warnings() returned here.
 *
 * It also records how each scheduled task ended (the listeners below, wired
 * in AppServiceProvider), so a task that keeps failing is reported too.
 */
class SchedulerHealth
{
    public const HEARTBEAT_KEY = 'inventoros:scheduler:heartbeat';

    public const HEARTBEAT_EVENT = 'inventoros:scheduler-heartbeat';

    /**
     * The PHP version the scheduler last ran with. On shared hosting the cron
     * PHP is often another binary or version than the web PHP, and the
     * scheduler runs updates (see UpdateController::update()).
     */
    public const PHP_VERSION_KEY = 'inventoros:scheduler:php-version';

    /**
     * The OS user (uid) the scheduler last ran as. A cron entry of another
     * user than the web server's cannot read the files the web server keeps
     * for the updates it hands over.
     */
    public const PROCESS_USER_KEY = 'inventoros:scheduler:process-user';

    /** The scheduler runs every minute; allow for a few missed runs. */
    public const STALE_AFTER_MINUTES = 10;

    /** A job that has waited this long is not being processed. */
    public const BACKLOG_AFTER_MINUTES = 15;

    /** Failed jobs within this window are reported. */
    public const FAILED_WITHIN_HOURS = 24;

    /** Each task's outcome record is kept under this prefix. */
    public const TASK_KEY_PREFIX = 'inventoros:scheduler:task:';

    /** The keys of the tasks with an outcome record. */
    public const TASKS_KEY = 'inventoros:scheduler:tasks';

    /** Consecutive failures after which a task is reported. */
    public const FAILING_AFTER = 3;

    /**
     * Tasks whose failure ScheduledTaskFinished already recorded, so the
     * ScheduledTaskFailed that follows a non-zero exit is not counted twice.
     *
     * @var \WeakMap<Event, true>|null
     */
    private static ?\WeakMap $recordedByFinish = null;

    public function taskStarting(ScheduledTaskStarting $event): void
    {
        unset($this->recorded()[$event->task]);
    }

    /**
     * A task that ran in the foreground. Its exit code tells whether it
     * failed: ScheduledTaskFailed alone would miss a command that exits
     * non-zero without throwing. A background task reports later, and a run
     * skipped because the previous one still held the overlap lock (Laravel
     * reports it finished, with the previous run's exit code) did not run.
     */
    public function taskFinished(ScheduledTaskFinished $event): void
    {
        if ($event->task->runInBackground || $event->task->skippedBecauseOverlapping) {
            return;
        }

        $this->recorded()[$event->task] = true;
        $this->recordTaskOutcome($event->task, (int) $event->task->exitCode === 0);
    }

    public function backgroundTaskFinished(ScheduledBackgroundTaskFinished $event): void
    {
        $this->recordTaskOutcome($event->task, (int) $event->task->exitCode === 0);
    }

    /**
     * A task that threw (or could not be started). One that exited non-zero
     * was already recorded when it finished.
     */
    public function taskFailed(ScheduledTaskFailed $event): void
    {
        // Skipped because its last run still held the overlap lock: it did
        // not run, whatever exit code the event still carries.
        if ($event->task->skippedBecauseOverlapping) {
            return;
        }

        if (isset($this->recorded()[$event->task])) {
            unset($this->recorded()[$event->task]);

            return;
        }

        $this->recordTaskOutcome($event->task, false);
    }

    /**
     * Record a run of a scheduled task: a success clears its failures, a
     * failure adds one. Best effort: it must never stop the scheduler.
     *
     * Tasks are told apart by their mutex name, so scheduled closures need
     * a name(): unnamed ones would share one record.
     */
    public function recordTaskOutcome(Event $task, bool $succeeded): void
    {
        try {
            $key = self::TASK_KEY_PREFIX.sha1($task->mutexName());
            $now = now()->getTimestamp();
            $record = Cache::get($key);

            if (! is_array($record)) {
                $record = ['failures' => 0, 'first_failure' => null, 'last_success' => null, 'last_failure' => null];
            }

            $record['name'] = $this->taskName($task);
            $record['interval'] = $this->intervalSeconds($task);

            if ($succeeded) {
                $record['failures'] = 0;
                $record['first_failure'] = null;
                $record['last_success'] = $now;
            } else {
                $record['failures'] = (int) ($record['failures'] ?? 0) + 1;
                $record['first_failure'] ??= $now;
                $record['last_failure'] = $now;
            }

            Cache::forever($key, $record);

            $tasks = Cache::get(self::TASKS_KEY);
            $tasks = is_array($tasks) ? $tasks : [];
            if (! in_array($key, $tasks, true)) {
                $tasks[] = $key;
                Cache::forever(self::TASKS_KEY, $tasks);
            }
        } catch (\Throwable $e) {
            Log::warning('Could not record the outcome of a scheduled task', ['error' => $e->getMessage()]);
        }
    }

    /**
     * @return \WeakMap<Event, true>
     */
    private function recorded(): \WeakMap
    {
        return self::$recordedByFinish ??= new \WeakMap;
    }

    /**
     * The task as an admin knows it: the artisan command without the PHP
     * binary, or the name given to a scheduled closure.
     */
    private function taskName(Event $task): string
    {
        if ($task instanceof CallbackEvent) {
            $name = $task->description ?: 'Closure';
        } else {
            $name = (string) preg_replace('/^.*?["\']?artisan["\']?\s+/', '', (string) $task->command, 1);
        }

        return mb_substr(trim($name), 0, 200);
    }

    /**
     * Seconds between two runs of the task (at least a minute).
     */
    private function intervalSeconds(Event $task): int
    {
        try {
            $cron = new CronExpression($task->expression);
            $next = $cron->getNextRunDate(now()->toDateTimeImmutable());
            $after = $cron->getNextRunDate($next);

            return max(60, $after->getTimestamp() - $next->getTimestamp());
        } catch (\Throwable) {
            return 86400;
        }
    }

    public function beat(): void
    {
        Cache::forever(self::HEARTBEAT_KEY, now()->getTimestamp());
        Cache::forever(self::PHP_VERSION_KEY, self::phpVersion());

        $user = $this->processUser();
        $user === null ? Cache::forget(self::PROCESS_USER_KEY) : Cache::forever(self::PROCESS_USER_KEY, $user);
    }

    /**
     * The OS user the scheduler ran as at its last heartbeat; null when it
     * is not known.
     */
    public function schedulerProcessUser(): ?string
    {
        $user = Cache::get(self::PROCESS_USER_KEY);

        return is_string($user) && $user !== '' ? $user : null;
    }

    /**
     * This process's effective OS user id; null where PHP cannot tell
     * (no posix extension, or Windows).
     */
    public function processUser(): ?string
    {
        return function_exists('posix_geteuid') ? (string) posix_geteuid() : null;
    }

    /**
     * The PHP version (major.minor.release) the scheduler ran with at its
     * last heartbeat; null before the first one.
     */
    public function schedulerPhpVersion(): ?string
    {
        $version = Cache::get(self::PHP_VERSION_KEY);

        return is_string($version) && $version !== '' ? $version : null;
    }

    /**
     * This process's PHP version, major.minor.release.
     */
    public static function phpVersion(): string
    {
        return PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'.'.PHP_RELEASE_VERSION;
    }

    public function lastHeartbeat(): ?Carbon
    {
        $timestamp = Cache::get(self::HEARTBEAT_KEY);

        return is_numeric($timestamp) ? Carbon::createFromTimestamp((int) $timestamp) : null;
    }

    /**
     * @return array<int, array{type: string, last_run?: string|null, count?: int, task?: string}>
     */
    public function warnings(): array
    {
        $warnings = [];

        $last = $this->lastHeartbeat();
        if ($last === null || $last->lessThan(now()->subMinutes(self::STALE_AFTER_MINUTES))) {
            $warnings[] = ['type' => 'scheduler_stale', 'last_run' => $last?->toIso8601String()];
        }

        $backlog = $this->backlogCount();
        if ($backlog > 0) {
            $warnings[] = ['type' => 'queue_backlog', 'count' => $backlog];
        }

        $failed = $this->recentFailedCount();
        if ($failed > 0) {
            $warnings[] = ['type' => 'failed_jobs', 'count' => $failed];
        }

        return [...$warnings, ...$this->failingTasks()];
    }

    /**
     * Scheduled tasks that failed FAILING_AFTER times in a row, or have not
     * succeeded for three of their intervals and failed last time. A task
     * that has not failed for a day (or three intervals, if longer) is no
     * longer reported: it was removed from the schedule or is skipped.
     *
     * @return list<array{type: string, task: string, count: int, last_run: string|null}>
     */
    private function failingTasks(): array
    {
        try {
            $keys = Cache::get(self::TASKS_KEY);
            $now = now()->getTimestamp();
            $failing = [];

            foreach (is_array($keys) ? $keys : [] as $key) {
                $record = Cache::get((string) $key);
                $failures = is_array($record) ? (int) ($record['failures'] ?? 0) : 0;

                if ($failures < 1 || ! is_numeric($record['last_failure'] ?? null)) {
                    continue;
                }

                $interval = max(60, (int) ($record['interval'] ?? 86400));
                $lastFailure = (int) $record['last_failure'];

                if ($lastFailure < $now - max(3 * $interval, 86400)) {
                    continue;
                }

                $since = $record['last_success'] ?? $record['first_failure'] ?? $lastFailure;

                if ($failures >= self::FAILING_AFTER || (int) $since < $now - 3 * $interval) {
                    $failing[] = [
                        'type' => 'scheduled_task_failing',
                        'task' => (string) ($record['name'] ?? ''),
                        'count' => $failures,
                        'last_run' => Carbon::createFromTimestamp($lastFailure)->toIso8601String(),
                    ];
                }
            }

            return $failing;
        } catch (\Throwable $e) {
            Log::warning('Could not check scheduled tasks for the dashboard health warning', ['error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Jobs on the database queue that became available more than
     * BACKLOG_AFTER_MINUTES ago and are still there. Other drivers keep their
     * jobs elsewhere, so there is nothing to count.
     */
    private function backlogCount(): int
    {
        $default = (string) config('queue.default');
        $connection = (array) config("queue.connections.{$default}", []);

        if (($connection['driver'] ?? null) !== 'database') {
            return 0;
        }

        return $this->safeCount(function () use ($connection) {
            $db = $connection['connection'] ?? null;
            $table = (string) ($connection['table'] ?? 'jobs');

            if (! Schema::connection($db)->hasTable($table)) {
                return 0;
            }

            return DB::connection($db)->table($table)
                ->where('available_at', '<', now()->subMinutes(self::BACKLOG_AFTER_MINUTES)->getTimestamp())
                ->count();
        });
    }

    private function recentFailedCount(): int
    {
        $driver = (string) config('queue.failed.driver');

        if (! in_array($driver, ['database', 'database-uuids'], true)) {
            return 0;
        }

        return $this->safeCount(function () {
            $db = config('queue.failed.database');
            $table = (string) config('queue.failed.table', 'failed_jobs');

            if (! Schema::connection($db)->hasTable($table)) {
                return 0;
            }

            return DB::connection($db)->table($table)
                ->where('failed_at', '>=', now()->subHours(self::FAILED_WITHIN_HOURS))
                ->count();
        });
    }

    /**
     * A health check must never take the dashboard down with it.
     */
    private function safeCount(\Closure $count): int
    {
        try {
            return (int) $count();
        } catch (\Throwable $e) {
            Log::warning('Could not check the queue for the dashboard health warning', ['error' => $e->getMessage()]);

            return 0;
        }
    }
}
