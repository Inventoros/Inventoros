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
 *         "phase": "maintenance" | "backup" | "install" | "migrate" | "optimize"
 *                  | "complete" | "rollback" | "restore",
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

    protected string $lockPath;

    /** @var resource|null */
    private $lock = null;

    public function __construct(?string $path = null, ?string $lockPath = null)
    {
        $this->path = $path ?? (string) config('update.state_file', storage_path('app/update-state.json'));
        $this->lockPath = $lockPath ?? (string) config('update.lock_file', storage_path('app/temp/update.lock'));
    }

    public function path(): string
    {
        return $this->path;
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
        $directory = dirname($this->path);
        if (! is_dir($directory)) {
            @mkdir($directory, 0755, true);
        }

        $temporary = $this->path.'.'.bin2hex(random_bytes(4)).'.tmp';
        $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if (@file_put_contents($temporary, $json."\n") === false) {
            throw new RuntimeException('Could not write the update state file '.$this->path.'.');
        }

        if (! @rename($temporary, $this->path)) {
            @unlink($temporary);

            throw new RuntimeException('Could not write the update state file '.$this->path.'.');
        }
    }
}
