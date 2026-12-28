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
        try {
            $actor = Auth::user();
            $actor = $actor instanceof User ? $actor : null;

            $organizationId = $actor?->organization_id ?? PluginAdministration::organizationId();
            $subject = $actor ?? ($organizationId === null ? null : Organization::query()->withoutGlobalScopes()->find($organizationId));

            $properties = ['via' => $actor === null ? 'console' : 'web'] + $properties;

            if ($subject === null) {
                Log::info('Update or backup event with no organization to record it in', ['event' => $event->value] + $properties);

                return;
            }

            $this->logger->record($event, $subject, $actor, $properties, organizationId: $organizationId);
        } catch (\Throwable $e) {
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
        // Storage first: it is usually inside the install directory.
        foreach ([storage_path() => 'storage/', base_path() => ''] as $path => $replacement) {
            $path = rtrim($path, '/\\');
            if ($path === '') {
                continue;
            }

            foreach (array_unique([$path, str_replace('\\', '/', $path), str_replace('/', '\\', $path)]) as $variant) {
                $message = str_ireplace([$variant.'/', $variant.'\\'], $replacement, $message);
                $message = str_ireplace($variant, $replacement === '' ? '.' : rtrim($replacement, '/'), $message);
            }
        }

        return mb_substr($message, 0, self::ERROR_LENGTH);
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
