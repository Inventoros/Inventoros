<?php

declare(strict_types=1);

namespace App\Services\Update;

use App\Domains\Stock\Models\InventoryResetRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The background jobs still running when an update or restore puts the site
 * into maintenance mode.
 *
 * Maintenance mode stops queue workers taking new jobs, but a job already
 * running (an import, an export, an inventory reset) would go on writing
 * while the backup is taken and the code and schema are replaced. The
 * updater waits for these (waitUntilIdle()) and refuses when they do not
 * finish in time.
 *
 * A job counts as running while its row in a database queue's table is
 * reserved, for at most that connection's retry_after: a reservation left by
 * a killed worker is older, and the queue hands such a job out again anyway.
 * An inventory reset run counts while it is in `running` and was updated
 * within the inventory-resets connection's retry_after. Queues on other
 * drivers (Redis, SQS) keep their jobs elsewhere and cannot be counted; see
 * uncountedConnections().
 */
final class BackgroundWork
{
    /** How often the jobs are counted again while waiting. */
    public const POLL_SECONDS = 5;

    /** The queue connection inventory resets run on (config/queue.php). */
    public const RESET_CONNECTION = 'inventory-resets';

    /** retry_after of the inventory-resets connection when it is not configured. */
    private const RESET_RETRY_AFTER = 1200;

    /** @var \Closure(int): void */
    private \Closure $sleep;

    /**
     * @param  (\Closure(int): void)|null  $sleep  Waits the given number of seconds; replaced in tests.
     */
    public function __construct(?\Closure $sleep = null)
    {
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /**
     * Count the running jobs every POLL_SECONDS until there are none or
     * $seconds have passed (0: count once).
     *
     * @param  (callable(int): void)|null  $onWait  Told the count once, when the wait begins.
     * @return int The jobs still running; 0 when the work is done.
     */
    public function waitUntilIdle(int $seconds, ?callable $onWait = null): int
    {
        $waited = 0;
        $announced = false;

        while (true) {
            $running = $this->runningCount();

            if ($running === 0 || $waited >= $seconds) {
                return $running;
            }

            if (! $announced && $onWait !== null) {
                $onWait($running);
                $announced = true;
            }

            $step = min(self::POLL_SECONDS, $seconds - $waited);
            ($this->sleep)($step);
            $waited += $step;
        }
    }

    /**
     * Jobs reserved on the database queues within their retry_after, plus
     * inventory reset runs that are running and recent. A reset run's job is
     * counted once, not as a job and a run.
     */
    public function runningCount(): int
    {
        $jobs = 0;
        $resetJobs = 0;

        foreach ($this->databaseQueueTables() as $group) {
            $counts = $this->reservedJobs($group);
            $jobs += array_sum($counts);
            $resetJobs += $counts[$group['reset_queue'] ?? "\0"] ?? 0;
        }

        return $jobs + max(0, $this->runningResets() - $resetJobs);
    }

    /**
     * The default queue connection when its jobs cannot be counted (any
     * driver but database, sync and null).
     *
     * @return list<array{connection: string, driver: string}>
     */
    public function uncountedConnections(): array
    {
        $default = (string) config('queue.default');
        $driver = (string) config("queue.connections.{$default}.driver", '');

        if (in_array($driver, ['database', 'sync', 'null'], true)) {
            return [];
        }

        return [['connection' => $default, 'driver' => $driver === '' ? 'unknown' : $driver]];
    }

    /**
     * The database-driver connections of config/queue.php grouped by the
     * table they share, with each queue's longest retry_after.
     *
     * @return list<array{database: string|null, table: string, queues: array<string, int>, reset_queue: string|null}>
     */
    private function databaseQueueTables(): array
    {
        $groups = [];

        foreach ((array) config('queue.connections', []) as $name => $connection) {
            if (! is_array($connection) || ($connection['driver'] ?? null) !== 'database') {
                continue;
            }

            $database = $connection['connection'] ?? null;
            $database = is_string($database) && $database !== '' ? $database : (string) config('database.default');
            $table = (string) ($connection['table'] ?? 'jobs');
            $queue = (string) ($connection['queue'] ?? 'default');
            $retryAfter = max(1, (int) ($connection['retry_after'] ?? 90));
            $key = $database.'|'.$table;

            $groups[$key] ??= ['database' => $database, 'table' => $table, 'queues' => [], 'reset_queue' => null];
            $groups[$key]['queues'][$queue] = max($groups[$key]['queues'][$queue] ?? 0, $retryAfter);

            if ($name === self::RESET_CONNECTION) {
                $groups[$key]['reset_queue'] = $queue;
            }
        }

        return array_values($groups);
    }

    /**
     * Reserved jobs in one queue table by queue: each named queue within its
     * own retry_after, any other queue within the longest one.
     *
     * @param  array{database: string|null, table: string, queues: array<string, int>, reset_queue: string|null}  $group
     * @return array<string, int>
     */
    private function reservedJobs(array $group): array
    {
        try {
            if (! Schema::connection($group['database'])->hasTable($group['table'])) {
                return [];
            }

            $now = now()->getTimestamp();
            $counts = [];

            foreach ($group['queues'] as $queue => $retryAfter) {
                $counts[$queue] = DB::connection($group['database'])->table($group['table'])
                    ->where('queue', $queue)
                    ->where('reserved_at', '>', $now - $retryAfter)
                    ->count();
            }

            $counts["\0other"] = DB::connection($group['database'])->table($group['table'])
                ->whereNotIn('queue', array_map('strval', array_keys($group['queues'])))
                ->where('reserved_at', '>', $now - max($group['queues']))
                ->count();

            return $counts;
        } catch (\Throwable $e) {
            Log::warning('Could not count the running background jobs', ['component' => 'update_service', 'table' => $group['table'], 'error' => $e->getMessage()]);

            return [];
        }
    }

    private function runningResets(): int
    {
        try {
            $retryAfter = (int) config('queue.connections.'.self::RESET_CONNECTION.'.retry_after', self::RESET_RETRY_AFTER);

            return InventoryResetRun::query()
                ->where('status', 'running')
                ->where('updated_at', '>', now()->subSeconds(max(1, $retryAfter)))
                ->count();
        } catch (\Throwable $e) {
            Log::warning('Could not count the running inventory resets', ['component' => 'update_service', 'error' => $e->getMessage()]);

            return 0;
        }
    }
}
