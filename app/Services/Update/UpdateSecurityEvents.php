<?php

declare(strict_types=1);

namespace App\Services\Update;

use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\SecurityEventLogger;
use App\Domains\Platform\Support\PluginAdministration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Records updates, backups and restores as security events.
 *
 * They change the whole installation, so they are written to the
 * administrator's organization, or for a run from the console (no signed-in
 * user) to the installation administrator organization with no user. The
 * `via` property says which. Recording is best effort: it never stops or
 * changes the outcome of an update or restore.
 *
 * A restore puts back the database of the backup, so its event is recorded
 * after the restore, never before: an earlier row would be overwritten.
 */
final class UpdateSecurityEvents
{
    /** Longest error message kept in an event. */
    private const ERROR_LENGTH = 500;

    public function __construct(private readonly SecurityEventLogger $logger)
    {
        // Load the event list now. An update or restore replaces the
        // application files, and a backup from an older version has an
        // older list without the events recorded after the restore.
        class_exists(SecurityEvent::class);
    }

    /**
     * @param  array<string, mixed>  $properties  Never the bypass secret.
     */
    public function record(SecurityEvent $event, array $properties = []): void
    {
        $actor = null;

        try {
            $actor = Auth::user();
            $actor = $actor instanceof User ? $actor : null;
            $properties = ['via' => $actor === null ? 'console' : 'web'] + $properties;

            $organizationId = $actor?->organization_id ?? PluginAdministration::organizationId();
            $subject = $actor ?? ($organizationId === null ? null : Organization::query()->withoutGlobalScopes()->find($organizationId));

            if ($subject === null) {
                $this->logger->copyToApplicationLog($event, $properties, actor: $actor);

                return;
            }

            $this->logger->record($event, $subject, $actor, $properties, organizationId: $organizationId);
        } catch (\Throwable $e) {
            // A restore can leave the database unreadable; keep the event.
            $this->logger->copyToApplicationLog($event, $properties, actor: $actor);
            Log::warning('Update or backup event could not be recorded', ['event' => $event->value, 'error' => $e->getMessage()]);
        }
    }

    /**
     * The file name of a backup, without the server path.
     */
    public static function backupName(?string $path): ?string
    {
        return $path === null || $path === '' ? null : basename($path);
    }

    /**
     * An error message as recorded: without the server's install and
     * storage paths (they read as relative paths, "storage/app/backups/x.zip"),
     * and cut short. The full message stays in the application log.
     */
    public static function error(string $message): string
    {
        return mb_substr(self::withoutServerPaths($message, storage_path(), base_path()), 0, self::ERROR_LENGTH);
    }

    /**
     * Cut the storage and install directories where they begin a path in
     * $message: the storage directory becomes "storage/", the install
     * directory goes, so "/app/storage/app/b.zip" reads "storage/app/b.zip"
     * and "/app/public/index.php" reads "public/index.php". A directory
     * counts only as a whole prefix that is followed by a separator and not
     * preceded by a name or path character, so "/application" and a class
     * name such as "Illuminate\Foundation\Application" are left alone.
     * Either separator matches; a Windows path (drive letter) ignores case.
     * One pass, longest directory first.
     */
    public static function withoutServerPaths(string $message, string $storagePath, string $basePath): string
    {
        $prefixes = [];
        foreach (['storage' => $storagePath, 'install' => $basePath] as $name => $path) {
            $path = rtrim($path, '/\\');
            if ($path === '') {
                continue;
            }

            $pattern = implode('[/\\\\]', array_map(
                fn (string $part) => preg_quote($part, '#'),
                preg_split('#[/\\\\]+#', $path) ?: [],
            ));
            if (preg_match('#^[A-Za-z]:#', $path) === 1) {
                $pattern = '(?i:'.$pattern.')';
            }

            $prefixes[] = ['length' => strlen($path), 'pattern' => "(?<{$name}>{$pattern})"];
        }

        if ($prefixes === []) {
            return $message;
        }

        usort($prefixes, fn (array $a, array $b) => $b['length'] <=> $a['length']);
        $regex = '#(?<![\w.\-~/\\\\:])(?:'.implode('|', array_column($prefixes, 'pattern')).')[/\\\\]#';

        return (string) preg_replace_callback(
            $regex,
            fn (array $match) => ($match['storage'] ?? null) !== null ? 'storage/' : '',
            $message,
            flags: PREG_UNMATCHED_AS_NULL,
        );
    }

    /**
     * The short class name of what went wrong: the original failure when
     * the update wrapped it (rolled back, or the rollback failed too).
     */
    public static function errorClass(\Throwable $e): string
    {
        return class_basename($e->getPrevious() ?? $e);
    }
}
