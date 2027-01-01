<?php

declare(strict_types=1);

namespace App\Support;

use App\Jobs\ProcessOrderImportJob;
use App\Jobs\ProcessProductImportJob;
use App\Services\Update\UpdateSecurityEvents;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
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

    /** Retryable jobs counted at most; more are shown as "1000+". */
    public const COUNT_LIMIT = 1000;

    /** Rows read at most while counting, retryable or not. */
    public const SCAN_LIMIT = self::COUNT_LIMIT * 5;

    private const NAME_LENGTH = 200;

    private const ERROR_LENGTH = 300;

    /** Framework jobs that carry a mailable, notification or listener. */
    private const WRAPPERS = [SendQueuedMailable::class, SendQueuedNotifications::class, CallQueuedListener::class];

    /** Imports delete their uploaded file when they fail, so a retry has nothing to read. */
    private const UPLOAD_IMPORTS = [ProcessOrderImportJob::class, ProcessProductImportJob::class];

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
     * @return array{uuid: string, name: string|null, connection: string, queue: string, failed_at: string, error: string, retryable: bool, reason: string|null}|null
     */
    public function find(string $id): ?array
    {
        // PostgreSQL fails the query when a bigint is compared with text, or
        // with a number past the bigint range (18 digits always fit).
        if ($this->key() === 'id' && (! ctype_digit($id) || strlen($id) > 18)) {
            return null;
        }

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

    /**
     * How many jobs in the store can be retried, counting no further than
     * $limit and reading no more than $scan rows: each one means decoding
     * its payload. "complete" is false when the rows ran out first.
     *
     * @return array{count: int, complete: bool}
     */
    public function retryableCount(int $limit = PHP_INT_MAX, int $scan = PHP_INT_MAX): array
    {
        $count = 0;
        $read = 0;

        foreach ($this->query()->select(['id', 'payload'])->lazyById(500) as $row) {
            if ($read++ >= $scan) {
                return ['count' => $count, 'complete' => false];
            }

            if ($this->refusal($this->payload($row)) === null && ++$count >= $limit) {
                break;
            }
        }

        return ['count' => $count, 'complete' => true];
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
     * @return array{uuid: string, name: string|null, connection: string, queue: string, failed_at: string, error: string, retryable: bool, reason: string|null}
     */
    private function summary(object $row): array
    {
        $payload = $this->payload($row);
        $name = $payload['displayName'] ?? null;
        $reason = $this->refusal($payload);

        return [
            'uuid' => (string) $row->{$this->key()},
            'name' => is_string($name) && $name !== '' ? mb_substr($this->withoutAddresses($name), 0, self::NAME_LENGTH) : null,
            'connection' => (string) $row->connection,
            'queue' => (string) $row->queue,
            'failed_at' => Carbon::parse($row->failed_at, config('app.timezone'))->toIso8601String(),
            'error' => $this->firstLine((string) $row->exception),
            'retryable' => $reason === null,
            'reason' => $reason,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(object $row): array
    {
        $payload = json_decode((string) $row->payload, true);

        return is_array($payload) ? $payload : [];
    }

    /**
     * Why a job cannot be retried, or null when it can.
     *
     * @param  array<string, mixed>  $payload
     * @return 'missing_class'|'import_upload_gone'|null
     */
    private function refusal(array $payload): ?string
    {
        $class = $payload['data']['commandName'] ?? null;

        if (in_array($class, self::UPLOAD_IMPORTS, true)) {
            return 'import_upload_gone';
        }

        // A wrapper is named after what it carries, which must exist too.
        $exists = $this->classExists($class)
            && (! in_array($class, self::WRAPPERS, true) || $this->classExists($payload['displayName'] ?? null));

        return $exists ? null : 'missing_class';
    }

    private function withoutAddresses(string $text): string
    {
        return (string) preg_replace('/[^\s"\'<>()\[\],;:=\/]+@[^\s"\'<>()\[\],;:=\/]+\.\p{L}{2,}/u', '[email]', $text);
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
        // Links keep their scheme and host: user names, passwords, paths and
        // query strings can all carry a secret.
        $line = (string) preg_replace('#\b([a-z][a-z0-9+.-]*://)(?:[^/\s"\'@]*@)?([^/\s"\'?\#)]*)[^\s"\')]*#i', '$1$2', $line);
        $line = $this->withoutAddresses($line);
        $line = UpdateSecurityEvents::withoutServerPaths($line, storage_path(), base_path());

        return mb_substr(trim($line), 0, self::ERROR_LENGTH);
    }
}
