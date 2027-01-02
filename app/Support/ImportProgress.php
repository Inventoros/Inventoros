<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * How far a queued import of a stored upload got, kept in a file next to
 * the upload so that an attempt after a stop (the queue's timeout, a
 * restart) carries on instead of starting again.
 *
 * Written after each saved chunk, so a stop between the save and the write
 * makes the next attempt redo one chunk. A record that cannot be read, or
 * that was made for a different file, is ignored: the import then starts
 * from the top, as it did before records were kept. Failing to write one
 * is reported but does not stop the import.
 */
final class ImportProgress
{
    private const VERSION = 1;

    public function __construct(
        private readonly string $disk,
        private readonly string $path,
    ) {}

    public static function pathFor(string $path): string
    {
        return $path.'.progress';
    }

    /**
     * @return array<string, mixed>|null
     */
    public function load(): ?array
    {
        try {
            $storage = Storage::disk($this->disk);
            if (! $storage->exists(self::pathFor($this->path))) {
                return null;
            }
            $record = @unserialize((string) $storage->get(self::pathFor($this->path)), ['allowed_classes' => false]);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        if (! is_array($record) || ($record['version'] ?? null) !== self::VERSION
            || ($record['file'] ?? null) !== $this->fingerprint($storage) || ! is_array($record['state'] ?? null)) {
            return null;
        }

        return $record['state'];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function save(array $state): void
    {
        try {
            $storage = Storage::disk($this->disk);
            $storage->put(self::pathFor($this->path), serialize([
                'version' => self::VERSION, 'file' => $this->fingerprint($storage), 'state' => $state,
            ]));
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function forget(): void
    {
        Storage::disk($this->disk)->delete(self::pathFor($this->path));
    }

    /** The upload's size: a record for another file at this path is not used. */
    private function fingerprint(Filesystem $storage): ?int
    {
        try {
            return $storage->size($this->path);
        } catch (Throwable) {
            return null;
        }
    }
}
