<?php

declare(strict_types=1);

namespace App\Services\Update;

use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * The durable record of a running update or restore, and the run lock that
 * tells a running one from one whose process was killed.
 *
 * The record (storage/app/update-state.json) is written before maintenance
 * mode starts, updated at every phase and removed once the site is
 * consistent again. A record that outlives its process is what
 * `php artisan app:update --recover` and the Recover button act on:
 *
 *     {
 *         "format": 1,
 *         "operation": "update" | "restore",
 *         "phase": "requested" | "maintenance" | "backup" | "install" | "migrate"
 *                  | "optimize" | "complete" | "rollback" | "restore",
 *         "backup_path": "/abs/path/backup_....zip" | null,
 *         "from_version": "3.1.0",
 *         "to_version": "3.1.1" | null,
 *         "started_at": "2026-12-25T10:00:00+00:00",
 *         "updated_at": "2026-12-25T10:03:00+00:00"
 *     }
 *
 * It is always written to a new file and renamed into place, so a reader
 * never sees half a record. It never holds the maintenance bypass secret.
 *
 * An update handed to the scheduler (request()) is recorded in phase
 * `requested`, with `requested_by` (the user id) and `requested_at`, before
 * anything runs. Its bypass secret, which `down --secret` needs in plain
 * text, waits in temp/update-request.secret (mode 0600, left out of
 * backups) until the scheduler has put the site into maintenance mode.
 *
 * Beside it, for the Updates page to poll (GET admin/update/status):
 *
 * - update-result.json (next to the record) holds how the last update,
 *   restore or recovery ended: operation, success, message, error, from and
 *   to version, started_at and finished_at. Written the same way as the
 *   record, kept until the next run ends, never holding the secret.
 * - update-progress.log (next to the run lock, under temp/) holds the
 *   progress lines of the current or last run, one timestamped line each,
 *   emptied when a run begins.
 *
 * Both are written without the server's install and storage paths, since
 * the page shows them as they are.
 *
 * The run lock is an flock() on storage/app/temp/update.lock, held for as
 * long as an update, restore or recovery runs. The operating system drops
 * it when the process dies, and unlike the cache lock no cache:clear can
 * remove it. It lives under temp/ because backups leave that folder out (an
 * exclusively locked file cannot be read on Windows).
 */
class UpdateState
{
    public const FORMAT = 1;

    protected string $path;

    /** The phase of an update handed to the scheduler and not started yet. */
    public const REQUESTED = 'requested';

    /** Progress lines the status shows. */
    public const PROGRESS_LINES = 50;

    /** Longest message kept in a result or a progress line. */
    private const MESSAGE_LENGTH = 2000;

    protected string $lockPath;

    protected string $resultPath;

    protected string $progressPath;

    protected string $secretPath;

    /** @var resource|null */
    private $lock = null;

    public function __construct(?string $path = null, ?string $lockPath = null)
    {
        $this->path = $path ?? (string) config('update.state_file', storage_path('app/update-state.json'));
        $this->lockPath = $lockPath ?? (string) config('update.lock_file', storage_path('app/temp/update.lock'));
        $this->resultPath = dirname($this->path).'/update-result.json';
        $this->progressPath = dirname($this->lockPath).'/update-progress.log';
        $this->secretPath = dirname($this->lockPath).'/update-request.secret';
    }

    /**
     * Record an update handed to the scheduler (see the class comment),
     * replacing any earlier record.
     *
     * @throws RuntimeException When it cannot be written.
     */
    public function request(string $fromVersion, int|string|null $requestedBy): void
    {
        $now = now()->toIso8601String();

        $this->write([
            'format' => self::FORMAT,
            'operation' => 'update',
            'phase' => self::REQUESTED,
            'backup_path' => null,
            'from_version' => $fromVersion,
            'to_version' => null,
            'requested_by' => $requestedBy,
            'requested_at' => $now,
            'started_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Whether $record is an update waiting for the scheduler.
     *
     * @param  array<string, mixed>|null  $record
     */
    public static function isRequested(?array $record): bool
    {
        return ($record['phase'] ?? null) === self::REQUESTED;
    }

    /**
     * Keep the bypass secret of a requested update for the scheduler, in a
     * file only this user can read.
     *
     * @throws RuntimeException When it cannot be written.
     */
    public function storeRequestSecret(#[\SensitiveParameter] string $secret): void
    {
        $this->ensureDirectory($this->secretPath);
        $temporary = $this->secretPath.'.'.bin2hex(random_bytes(4)).'.tmp';

        // Created unreadable to others before the secret goes in.
        $previous = umask(0077);
        try {
            $written = @file_put_contents($temporary, $secret);
        } finally {
            umask($previous);
        }
        @chmod($temporary, 0600);

        if ($written === false || ! @rename($temporary, $this->secretPath)) {
            @unlink($temporary);

            throw new RuntimeException('Could not store the maintenance bypass secret for the scheduler in '.$this->secretPath.'.');
        }
    }

    /**
     * The bypass secret of the requested update; null when there is none.
     */
    public function requestSecret(): ?string
    {
        if (! is_file($this->secretPath)) {
            return null;
        }

        $secret = trim((string) @file_get_contents($this->secretPath));

        return $secret === '' ? null : $secret;
    }

    /**
     * Delete the bypass secret of a requested update. Best effort.
     */
    public function forgetRequestSecret(): void
    {
        if (is_file($this->secretPath) && ! @unlink($this->secretPath) && is_file($this->secretPath)) {
            Log::warning('Could not delete the maintenance bypass secret of a requested update', ['file' => $this->secretPath]);
        }
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * Record how an update, restore or recovery ended, replacing the result
     * of the one before.
     *
     * @param  array{success?: bool, message?: string, error?: string}  $result
     *
     * @throws RuntimeException When it cannot be written.
     */
    public function recordResult(string $operation, array $result, string $startedAt, ?string $fromVersion, ?string $toVersion): void
    {
        $error = $result['error'] ?? null;

        $this->writeJson($this->resultPath, [
            'format' => self::FORMAT,
            'operation' => $operation,
            'success' => (bool) ($result['success'] ?? false),
            'message' => self::shown((string) ($result['message'] ?? '')),
            'error' => is_string($error) ? self::shown($error) : null,
            'from_version' => $fromVersion,
            'to_version' => $toVersion,
            'started_at' => $startedAt,
            'finished_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * How the last update, restore or recovery ended; null when none has
     * ended since this was added, or the file cannot be read.
     *
     * @return array{operation: string, success: bool, message: string, error: string|null, from_version: string|null, to_version: string|null, started_at: string, finished_at: string}|null
     */
    public function lastResult(): ?array
    {
        if (! is_file($this->resultPath)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($this->resultPath), true);

        if (! is_array($data) || ! isset($data['operation'], $data['started_at'])) {
            return null;
        }

        unset($data['format']);

        return $data;
    }

    /**
     * Empty the progress log: a new run begins. Best effort.
     */
    public function startProgress(): void
    {
        $this->ensureDirectory($this->progressPath);

        if (@file_put_contents($this->progressPath, '') === false) {
            Log::warning('Could not empty the update progress log', ['file' => $this->progressPath]);
        }
    }

    /**
     * Add a progress line. Best effort: the run goes on without it.
     */
    public function appendProgress(string $message): void
    {
        $this->ensureDirectory($this->progressPath);
        $line = now()->toIso8601String()."\t".self::shown((string) preg_replace('/\s*[\r\n]+\s*/', ' ', $message))."\n";

        if (@file_put_contents($this->progressPath, $line, FILE_APPEND | LOCK_EX) === false) {
            Log::warning('Could not write to the update progress log', ['file' => $this->progressPath]);
        }
    }

    /**
     * The last PROGRESS_LINES progress lines, oldest first.
     *
     * @return list<array{at: string|null, message: string}>
     */
    public function progress(): array
    {
        if (! is_file($this->progressPath)) {
            return [];
        }

        $lines = @file($this->progressPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return [];
        }

        return array_map(function (string $line): array {
            $parts = explode("\t", $line, 2);

            return count($parts) === 2 ? ['at' => $parts[0], 'message' => $parts[1]] : ['at' => null, 'message' => $line];
        }, array_values(array_slice($lines, -self::PROGRESS_LINES)));
    }

    /**
     * A message as the Updates page may show it: without the server's
     * install and storage paths, and cut short.
     */
    private static function shown(string $message): string
    {
        $message = UpdateSecurityEvents::withoutServerPaths($message, storage_path(), base_path());

        // A split install's web root (public_html, say) lies outside the
        // install directory: it reads "public".
        $webRoot = rtrim(public_path(), '/\\');
        if ($webRoot !== '') {
            $message = str_replace([$webRoot, str_replace('\\', '/', $webRoot)], 'public', $message);
        }

        return mb_substr($message, 0, self::MESSAGE_LENGTH);
    }

    /**
     * The recorded operation, null when there is none. A file that cannot be
     * parsed comes back as ['corrupt' => true].
     *
     * @return array<string, mixed>|null
     */
    public function read(): ?array
    {
        if (! is_file($this->path)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($this->path), true);

        if (! is_array($data) || ! isset($data['operation'], $data['phase'])) {
            return ['corrupt' => true];
        }

        return $data;
    }

    /**
     * Start a new record (replacing any earlier one).
     *
     * @throws RuntimeException When it cannot be written.
     */
    public function begin(string $operation, string $phase, ?string $backupPath, string $fromVersion, ?string $toVersion): void
    {
        $now = now()->toIso8601String();

        $this->write([
            'format' => self::FORMAT,
            'operation' => $operation,
            'phase' => $phase,
            'backup_path' => $backupPath,
            'from_version' => $fromVersion,
            'to_version' => $toVersion,
            'started_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Move the record on to a new phase.
     *
     * @param  array<string, mixed>  $changes
     *
     * @throws RuntimeException When there is no record or it cannot be written.
     */
    public function advance(string $phase, array $changes = []): void
    {
        $current = $this->read();

        if ($current === null || isset($current['corrupt'])) {
            throw new RuntimeException('There is no update record to move on to the '.$phase.' phase.');
        }

        $this->write(array_merge($current, $changes, ['phase' => $phase, 'updated_at' => now()->toIso8601String()]));
    }

    /**
     * Put back a record read earlier.
     *
     * @param  array<string, mixed>  $record
     */
    public function replace(array $record): void
    {
        $this->write($record);
    }

    /**
     * Remove the record. False (and a warning in the log) when it is still
     * there afterwards.
     */
    public function clear(): bool
    {
        if (is_file($this->path) && ! @unlink($this->path) && is_file($this->path)) {
            Log::warning('Could not remove the update state file', ['file' => $this->path]);

            return false;
        }

        return true;
    }

    /**
     * Take the run lock. False only when another process holds it. When the
     * lock file cannot be opened or locked for any other reason (a
     * filesystem without flock() support), this goes ahead unguarded (true)
     * and holdsRunLock() says so.
     */
    public function acquireRunLock(): bool
    {
        if ($this->lock !== null) {
            return true;
        }

        $handle = $this->openLockFile();

        if ($handle === null) {
            Log::warning('Could not open the update run lock; relying on the cache lock alone', ['file' => $this->lockPath]);

            return true;
        }

        $wouldBlock = 0;
        if (! $this->lockFile($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($handle);

            if ($wouldBlock === 1) {
                return false;
            }

            Log::warning('Could not lock the update run lock file (the filesystem may not support locking); relying on the cache lock alone', ['file' => $this->lockPath]);

            return true;
        }

        $this->lock = $handle;

        return true;
    }

    public function holdsRunLock(): bool
    {
        return $this->lock !== null;
    }

    public function releaseRunLock(): void
    {
        if ($this->lock === null) {
            return;
        }

        $this->lockFile($this->lock, LOCK_UN);
        fclose($this->lock);
        $this->lock = null;
    }

    /**
     * Whether a live process (this one included) holds the run lock.
     */
    public function isRunning(): bool
    {
        if ($this->lock !== null) {
            return true;
        }

        $handle = $this->openLockFile();
        if ($handle === null) {
            return false;
        }

        $wouldBlock = 0;
        $free = $this->lockFile($handle, LOCK_EX | LOCK_NB, $wouldBlock);
        if ($free) {
            $this->lockFile($handle, LOCK_UN);
        }
        fclose($handle);

        // Only contention means a live holder; a filesystem that cannot
        // lock at all says nothing about one.
        return ! $free && $wouldBlock === 1;
    }

    /**
     * Whether the run lock could be taken just now: flock() works here and no
     * process holds it. Unlike ! isRunning(), false on a filesystem that
     * cannot lock, where a live run and a dead one look the same.
     */
    public function runLockIsFree(): bool
    {
        if ($this->lock !== null) {
            return false;
        }

        $handle = $this->openLockFile();
        if ($handle === null) {
            return false;
        }

        $free = $this->lockFile($handle, LOCK_EX | LOCK_NB);
        if ($free) {
            $this->lockFile($handle, LOCK_UN);
        }
        fclose($handle);

        return $free;
    }

    /**
     * flock(), overridable in tests.
     *
     * @param  resource  $handle
     */
    protected function lockFile($handle, int $operation, ?int &$wouldBlock = null): bool
    {
        return flock($handle, $operation, $wouldBlock);
    }

    /**
     * @return resource|null
     */
    private function openLockFile()
    {
        $directory = dirname($this->lockPath);
        if (! is_dir($directory)) {
            @mkdir($directory, 0755, true);
        }

        $handle = @fopen($this->lockPath, 'c');

        return $handle === false ? null : $handle;
    }

    /**
     * Write the record to a new file and rename it over the old one.
     *
     * @param  array<string, mixed>  $record
     *
     * @throws RuntimeException
     */
    private function write(array $record): void
    {
        $this->writeJson($this->path, $record);
    }

    /**
     * @param  array<string, mixed>  $record
     *
     * @throws RuntimeException
     */
    private function writeJson(string $path, array $record): void
    {
        $this->ensureDirectory($path);

        $temporary = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        if (@file_put_contents($temporary, $json."\n") === false) {
            throw new RuntimeException('Could not write the update state file '.$path.'.');
        }

        if (! @rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException('Could not write the update state file '.$path.'.');
        }
    }

    private function ensureDirectory(string $file): void
    {
        $directory = dirname($file);
        if (! is_dir($directory)) {
            @mkdir($directory, 0755, true);
        }
    }
}
