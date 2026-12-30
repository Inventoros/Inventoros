<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Update\UpdateSecurityEvents;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Reads the failed_jobs table for the failed jobs page.
 *
 * The table is shared by every organization and a payload holds mail
 * addresses, bodies and serialized commands, so what leaves this class is a
 * summary: never the payload, and only the first line of the exception with
 * addresses, query values and server paths taken out.
 */
final class FailedJobs
{
    public const PER_PAGE = 50;

    private const NAME_LENGTH = 200;

    private const ERROR_LENGTH = 300;

    /**
     * Only a database store can be listed. Other drivers keep failed jobs
     * elsewhere and are handled with `php artisan queue:retry`.
     */
    public function supported(): bool
    {
        return in_array(config('queue.failed.driver'), ['database', 'database-uuids'], true);
    }

    /**
     * Days a failed job is kept before the nightly prune deletes it.
     */
    public function retentionDays(): int
    {
        return (int) ceil(((int) config('queue.failed.prune_hours', 720)) / 24);
    }

    /**
     * Failed jobs, newest first.
     */
    public function page(): LengthAwarePaginator
    {
        return $this->query()->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->through(fn (object $row) => $this->summary($row));
    }

    /**
     * @return array{uuid: string, name: string|null, connection: string, queue: string, failed_at: string, error: string, retryable: bool}|null
     */
    public function find(string $id): ?array
    {
        $row = $this->query()->where($this->key(), $id)->first();

        return $row === null ? null : $this->summary($row);
    }

    /**
     * Every job that is in the store now and can be retried. Jobs that fail
     * while these are being retried are left for the next run.
     *
     * @return iterable<int, array{uuid: string, name: string|null}>
     */
    public function retryable(): iterable
    {
        $newest = (int) $this->query()->max('id');

        foreach ($this->query()->where('id', '<=', $newest)->lazyById(100) as $row) {
            $job = $this->summary($row);

            if ($job['retryable']) {
                yield $job;
            }
        }
    }

    private function query(): Builder
    {
        return DB::connection(config('queue.failed.database'))
            ->table((string) config('queue.failed.table', 'failed_jobs'));
    }

    /**
     * The column queue:retry and queue:forget know a job by.
     */
    private function key(): string
    {
        return config('queue.failed.driver') === 'database' ? 'id' : 'uuid';
    }

    /**
     * @return array{uuid: string, name: string|null, connection: string, queue: string, failed_at: string, error: string, retryable: bool}
     */
    private function summary(object $row): array
    {
        $payload = json_decode((string) $row->payload, true);
        $payload = is_array($payload) ? $payload : [];
        $name = $payload['displayName'] ?? null;

        return [
            'uuid' => (string) $row->{$this->key()},
            'name' => is_string($name) && $name !== '' ? mb_substr($name, 0, self::NAME_LENGTH) : null,
            'connection' => (string) $row->connection,
            'queue' => (string) $row->queue,
            'failed_at' => Carbon::parse($row->failed_at, config('app.timezone'))->toIso8601String(),
            'error' => $this->firstLine((string) $row->exception),
            'retryable' => $this->classExists($payload['data']['commandName'] ?? null),
        ];
    }

    private function classExists(mixed $class): bool
    {
        if (! is_string($class) || $class === '') {
            return false;
        }

        try {
            return class_exists($class);
        } catch (\Throwable) {
            // A plugin class whose parent or interface is gone.
            return false;
        }
    }

    /**
     * The first line of an exception, safe to show: a database error quotes
     * the query with its values, and mail and HTTP errors quote addresses and
     * links with their tokens.
     */
    private function firstLine(string $exception): string
    {
        $line = mb_scrub(strtok($exception, "\r\n") ?: '');
        $line = (string) preg_replace('/\s*\((?:Connection|SQL): .*$/u', '', $line);
        $line = (string) preg_replace('#(https?://)[^/\s"\']*@#i', '$1', $line);
        $line = (string) preg_replace('#(https?://[^\s"\'?\#]+)[?\#][^\s"\')]*#i', '$1', $line);
        $line = (string) preg_replace('/[^\s"\'<>()\[\],;:=\/]+@[^\s"\'<>()\[\],;:=\/]+\.\p{L}{2,}/u', '[email]', $line);
        $line = UpdateSecurityEvents::withoutServerPaths($line, storage_path(), base_path());

        return mb_substr(trim($line), 0, self::ERROR_LENGTH);
    }
}
