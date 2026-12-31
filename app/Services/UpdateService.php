<?php

declare(strict_types=1);

namespace App\Services;

use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Models\User;
use App\Services\Update\BackgroundJobsRunningException;
use App\Services\Update\BackgroundWork;
use App\Services\Update\BackupService;
use App\Services\Update\DiskSpace;
use App\Services\Update\FileUpdateService;
use App\Services\Update\GitHubReleaseService;
use App\Services\Update\InsufficientDiskSpaceException;
use App\Services\Update\UpdateSecurityEvents;
use App\Services\Update\UpdateState;
use App\Support\ArtisanProcess;
use App\Support\SafeZipExtractor;
use Exception;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Service for managing application updates from GitHub releases.
 *
 * Handles the complete update process including backup creation,
 * downloading releases, file replacement, and database migrations.
 */
class UpdateService
{
    public const MAINTENANCE_RETRY_SECONDS = 60;

    /**
     * Update leftovers older than this are swept from the temp directory
     * whenever an update or a backup starts. No update runs this long (the
     * update lock expires after LOCK_SECONDS), so nothing in use is touched.
     */
    public const STALE_TEMP_SECONDS = 86400;

    /** The cache lock that serializes updates. */
    public const LOCK = 'inventoros:update';

    /**
     * The name of the scheduled task that runs an update handed to the
     * scheduler (routes/console.php, app:update --run-requested).
     */
    public const RUN_REQUESTED_TASK = 'inventoros:update-run-requested';

    /**
     * The scheduler starts a requested update within a minute. After this
     * long the Updates page may withdraw it (and run it in its own request).
     */
    public const PICKUP_SECONDS = 180;

    /**
     * A request still waiting after this long was never picked up (the
     * cron entry stopped, say, and the page that asked was closed). It is
     * withdrawn the next time an update or restore starts, the scheduler
     * looks, or the Updates page or its status is loaded, so it never
     * blocks updates and restores for good.
     */
    public const STALE_REQUEST_SECONDS = 300;

    /** Tries at the run lock, RUN_LOCK_RETRY_MICROSECONDS apart (see acquireRunLockSoon()). */
    private const RUN_LOCK_ATTEMPTS = 3;

    private const RUN_LOCK_RETRY_MICROSECONDS = 50_000;

    /**
     * How long the cache lock lasts. Laravel cannot extend a cache lock, so
     * this covers a slow update: two 300 s downloads and four artisan steps
     * at up to 900 s each, with room to spare. Where flock() works the run
     * lock guards the update as well and Recover releases a stale cache
     * lock; elsewhere a killed update blocks the next one until this runs
     * out or the cache is cleared.
     */
    public const LOCK_SECONDS = 10800;

    /**
     * The update lock while update() holds it, so the restore it runs on
     * failure does not try to take it a second time.
     */
    private ?Lock $heldLock = null;

    /** The version the running update installs, once its package was read. */
    private ?string $targetVersion = null;

    /**
     * Added to the update's security events: who requested an update the
     * scheduler runs.
     *
     * @var array<string, mixed>
     */
    private array $eventContext = [];

    /**
     * @var string The current installed version of the application
     */
    protected string $currentVersion;

    protected UpdateState $state;

    protected UpdateSecurityEvents $securityEvents;

    /**
     * @param  GitHubReleaseService  $githubService  Service for interacting with GitHub API
     * @param  BackupService  $backupService  Service for creating and managing backups
     * @param  FileUpdateService  $fileService  Service for downloading and extracting update files
     * @param  UpdateState|null  $state  The record of a running update and its run lock
     * @param  UpdateSecurityEvents|null  $securityEvents  Records updates, backups and restores in the security log
     */
    public function __construct(
        protected GitHubReleaseService $githubService,
        protected BackupService $backupService,
        protected FileUpdateService $fileService,
        ?UpdateState $state = null,
        ?UpdateSecurityEvents $securityEvents = null,
    ) {
        $this->currentVersion = $this->readVersionFile();
        $this->state = $state ?? app(UpdateState::class);
        $this->securityEvents = $securityEvents ?? app(UpdateSecurityEvents::class);
    }

    /**
     * Get current installed version.
     *
     * @return string The current version string
     */
    public function getCurrentVersion(): string
    {
        return $this->currentVersion;
    }

    /**
     * Get the latest release information from GitHub.
     *
     * @param  bool  $fresh  Ask GitHub now instead of reusing an answer from the last hour.
     * @return array|null Release information containing version, name, body, download_url, etc., or null if unavailable
     */
    public function getLatestRelease(bool $fresh = false): ?array
    {
        return $this->githubService->getLatestRelease($fresh);
    }

    /**
     * Check if an update is available.
     *
     * @param  array<string, mixed>|null  $release  A release already fetched with getLatestRelease(); fetched when null
     * @return bool True if a newer version is available
     */
    public function isUpdateAvailable(?array $release = null): bool
    {
        return $this->githubService->isUpdateAvailable($this->currentVersion, $release);
    }

    /**
     * Create a backup of the current installation.
     *
     * @return string Path to the created backup file
     *
     * @throws Exception If backup creation fails
     */
    public function createBackup(): string
    {
        // Leftovers from earlier update runs would otherwise be archived into
        // this backup (and every later one).
        $this->sweepStaleTempFiles();

        $backupPath = $this->backupService->createBackup();

        $this->securityEvents->record(SecurityEvent::BACKUP_CREATED, [
            'backup' => UpdateSecurityEvents::backupName($backupPath),
            'database_method' => $this->backupService->lastDatabaseBackupMethod(),
        ]);

        return $backupPath;
    }

    /**
     * Delete update leftovers (downloaded and extracted packages, signatures,
     * restore folders) from the update temp directory.
     *
     * Refuses while an update or restore holds the update lock or the run
     * lock, since its own files are in that directory. The run lock matters
     * for an update that has outlived its cache lock.
     *
     * @param  int|null  $olderThanSeconds  Only entries at least this old; null for all.
     * @return array{removed: list<string>, failed: list<string>, bytes: int}|null Null while an update is running
     */
    public function cleanTempFiles(?int $olderThanSeconds = null, bool $dryRun = false): ?array
    {
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return null;
        }

        $heldRunLock = $this->state->holdsRunLock();

        if (! $this->state->acquireRunLock()) {
            $lock->release();

            return null;
        }

        try {
            return $this->fileService->removeTempArtifacts($olderThanSeconds, $dryRun);
        } finally {
            if (! $heldRunLock) {
                $this->state->releaseRunLock();
            }
            $lock->release();
        }
    }

    /**
     * Remove update leftovers older than STALE_TEMP_SECONDS. Best effort: a
     * failure is logged and never stops the update or backup that called it.
     */
    protected function sweepStaleTempFiles(): void
    {
        try {
            $result = $this->fileService->removeTempArtifacts(self::STALE_TEMP_SECONDS);
            // A backup killed between its database dump and its archive.
            $result['removed'] = array_merge($result['removed'], $this->backupService->removeStrayDatabaseDumps(self::STALE_TEMP_SECONDS));

            if ($result['removed'] !== [] || $result['failed'] !== []) {
                Log::info('Removed stale update temp files', [
                    'component' => 'update_service',
                    'removed' => $result['removed'],
                    'failed' => $result['failed'],
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Could not sweep stale update temp files', ['component' => 'update_service', 'error' => $e->getMessage()]);
        }
    }

    /**
     * Remove this run's download and extracted package. Best effort: these
     * are temp artifacts only, so a failure is logged and must never turn a
     * finished update (or a rolled-back one) into a different outcome.
     */
    protected function removeRunTempFiles(?string $zipPath, ?string $extractPath): void
    {
        if ($zipPath === null && $extractPath === null) {
            return;
        }

        try {
            $this->fileService->cleanup($zipPath, $extractPath);
        } catch (\Throwable $e) {
            Log::warning('Could not remove update temp files', ['component' => 'update_service', 'error' => $e->getMessage()]);
        }
    }

    /**
     * How the database was captured by the last backup (mysqldump, pg_dump,
     * sqlite-snapshot, php-dump, or none).
     */
    public function lastDatabaseBackupMethod(): ?string
    {
        return $this->backupService->lastDatabaseBackupMethod();
    }

    /**
     * List available backups.
     *
     * @return array<int, array{filename: string, path: string, size: int, created_at: int}> List of backup files sorted by creation time
     */
    public function listBackups(): array
    {
        return $this->backupService->listBackups();
    }

    /**
     * A new secret for `php artisan down --secret`: visiting /{secret} while
     * the site is in maintenance mode sets a cookie that lets that browser
     * through, so the admin can still reach Settings > Updates.
     */
    public static function newBypassSecret(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Perform the update process.
     *
     * @param  string|null  $downloadUrl  Optional direct download URL, otherwise fetches from GitHub
     * @param  callable|null  $progressCallback  Optional callback for progress updates
     * @param  string|null  $bypassSecret  The maintenance bypass secret (see newBypassSecret()); a new one when null. Never logged.
     * @param  array<string, mixed>|null  $release  The release to install, as getLatestRelease() returned it to the caller; fetched again when null
     * @return array{success: bool, message: string, backup_path?: string, new_version?: string, error?: string} Update result
     *
     * @throws Exception If critical update steps fail
     */
    public function update(?string $downloadUrl = null, ?callable $progressCallback = null, #[\SensitiveParameter] ?string $bypassSecret = null, ?array $release = null): array
    {
        $startedAt = now()->toIso8601String();
        $this->targetVersion = null;

        $result = $this->runUpdate($downloadUrl, $progressCallback, $bypassSecret, $release);

        $this->recordResult('update', $result, $startedAt, $this->currentVersion, $this->targetVersion);

        return $result;
    }

    /**
     * The update itself (see update()).
     *
     * @param  array<string, mixed>|null  $release
     * @return array{success: bool, message: string, backup_path?: string, new_version?: string, error?: string}
     */
    private function runUpdate(?string $downloadUrl, ?callable $progressCallback, #[\SensitiveParameter] ?string $bypassSecret, ?array $release, ?Lock $lockHeld = null): array
    {
        // Serialize updates: a second admin (or a scheduled trigger) must never run a
        // concurrent update — parallel file replacement + migrations would corrupt the
        // install — so fail fast if another update already holds the lock.
        // runRequestedUpdate() hands over both locks it already holds.
        $lock = $lockHeld ?? Cache::lock(self::LOCK, self::LOCK_SECONDS);

        // The run lock as well: it survives a cache:clear and is dropped
        // when a killed process dies, which is how --recover tells the two
        // apart.
        if ($lockHeld === null && ! $this->acquireLocks($lock)) {
            return [
                'success' => false,
                'message' => 'An update is already in progress. Please wait for it to finish.',
                'error' => 'update_in_progress',
            ];
        }

        $this->heldLock = $lock;

        $maintenanceStarted = false;
        $wasInMaintenance = app()->isDownForMaintenance();
        $safeToResume = true;
        $stateRecorded = false;

        // This run's temp files. Whatever happens below, the finally block
        // removes them: neither the rollback (which restores from the backup
        // archive) nor the operator needs the downloaded package afterwards.
        $zipPath = null;
        $extractPath = null;

        // For the security log: whether this run got past the checks, the
        // version it installs once known, and whether a failure was undone.
        $started = false;
        $newVersion = null;
        $rolledBack = false;

        // Things the admin should know about a run that went ahead.
        $warnings = [];

        try {
            // An update handed to the scheduler runs there, once; one it
            // never picked up is withdrawn.
            $this->dropStaleRequest();
            $record = $this->state->read();
            if (UpdateState::isRequested($record)) {
                return self::requestedRefusal();
            }

            // A record left by a killed update or restore means the install
            // may be half-replaced: a new backup of it would be no way back,
            // and the record names the backup that is.
            if ($record !== null) {
                return [
                    'success' => false,
                    'message' => 'An earlier update or restore did not finish. Recover it first: use Recover on the Updates page, or run php artisan app:update --recover.',
                    'error' => 'interrupted_update_pending',
                ];
            }

            $this->state->startProgress();
            $this->log($progressCallback, 'Starting update process...');
            // Before the backup below, so a rollback keeps this row.
            $this->securityEvents->record(SecurityEvent::UPDATE_STARTED, ['from_version' => $this->currentVersion] + $this->eventContext);
            $started = true;
            $this->sweepStaleTempFiles();
            $this->sweepStagedCopies();

            // Step 1: Get latest release info
            if (! $downloadUrl) {
                $latest = $release;
                if ($latest === null) {
                    $this->log($progressCallback, 'Fetching latest release information...');
                    $latest = $this->githubService->getLatestRelease(fresh: true);
                }

                if (! $latest || ! $latest['version']) {
                    throw new Exception('Could not fetch latest release information');
                }

                $expectedVersion = $this->githubService->stripVersion((string) $latest['version']);

                if (! $latest['download_url']) {
                    throw new Exception(
                        "Release {$latest['version']} has no ".GitHubReleaseService::packageName($expectedVersion)
                        .' package attached, so it cannot be installed from here. Download it from GitHub and follow UPGRADE.md.'
                    );
                }

                $downloadUrl = $latest['download_url'];
            } else {
                // A direct URL: the package's own manifest names the version.
                $expectedVersion = null;
            }

            // Download and validate before taking the site offline.
            $this->log($progressCallback, 'Downloading update...');
            $zipPath = $this->fileService->downloadRelease($downloadUrl);

            // Step 3b: Verify the archive signature before it touches the app.
            $this->log($progressCallback, 'Verifying update signature...');
            $this->fileService->verifyArchiveSignature($zipPath, $downloadUrl);

            // Step 4: Extract to temp
            $this->log($progressCallback, 'Extracting files...');
            $extractPath = $this->fileService->extractZip($zipPath);

            // Step 4b: Check the package (manifest, version, PHP range, layout,
            // web root) while the site is still up; a bad package must never
            // take the site down.
            $this->log($progressCallback, 'Checking the release package...');
            $manifest = $this->fileService->validateRelease($extractPath, $expectedVersion);
            $newVersion = $manifest['version'];
            $this->targetVersion = $newVersion;

            // Step 4c: Make sure the backup, the staged copies and a possible
            // rollback fit on the disk; running out halfway through leaves
            // the site broken in maintenance mode.
            $this->log($progressCallback, 'Checking free disk space...');
            $this->assertEnoughDiskSpace($zipPath, $extractPath);

            // Record the run on disk before the site goes down, so a killed
            // process leaves something --recover can act on.
            $this->state->begin('update', 'maintenance', null, $this->currentVersion, $newVersion);
            $stateRecorded = true;

            // Step 5: Put application in maintenance mode, with a bypass
            // secret so the admin can still reach the Updates page.
            $this->log($progressCallback, 'Enabling maintenance mode...');
            if (Artisan::call('down', ['--retry' => self::MAINTENANCE_RETRY_SECONDS, '--secret' => $bypassSecret ?? self::newBypassSecret()]) !== 0) {
                throw new Exception('Could not enable maintenance mode; the update was not applied.');
            }
            $maintenanceStarted = true;

            // A requested update's secret has done its job.
            $this->state->forgetRequestSecret();

            // Maintenance mode stops workers taking new jobs, but one already
            // running would keep writing through the backup, the file swap
            // and the migrations. Wait for it, or give up with nothing
            // changed (the finally block brings the site back up).
            $this->drainBackgroundWork($progressCallback, $warnings);

            // The rollback snapshot must include every write accepted before
            // maintenance. Taking it before the download would lose intervening
            // orders/payments if a migration fails.
            $this->recordPhase('backup');
            $this->log($progressCallback, 'Creating backup...');
            $backupPath = $this->backupService->createBackup(preUpdate: true);
            $this->log($progressCallback, 'Database backed up using '.$this->backupService->lastDatabaseBackupMethod());

            // From here on a recovery must restore this backup, so the update
            // does not go on unless that is on record.
            $this->state->advance('install', ['backup_path' => $backupPath]);

            // Steps 6-9 mutate the live installation: first the files, then the
            // database schema, then caches + the version marker. If ANY of them
            // fails the install is left in a broken half-state — most importantly
            // new application files running against the OLD schema when a migration
            // throws, or the old files against a partially-migrated schema. Restore
            // the pre-update backup (files AND the database dump) on any failure in
            // this block, not just a file-replacement failure.
            try {
                $safeToResume = false;
                // Step 6: Install the package files (app + web root)
                $this->log($progressCallback, 'Replacing application files...');
                $this->fileService->installRelease($extractPath);

                // Step 7: Drop caches compiled against the old code
                // (config, routes, package manifest) before anything boots
                // the new files.
                $this->log($progressCallback, 'Clearing caches...');
                $this->artisan('optimize:clear');

                // Step 8: Run migrations
                $this->recordPhase('migrate');
                $this->log($progressCallback, 'Running database migrations...');
                $this->artisan('migrate', ['--force' => true]);

                // Step 9: Rebuild caches
                $this->recordPhase('optimize');
                $this->log($progressCallback, 'Rebuilding caches...');
                $this->artisan('optimize');
                // Long-lived workers must boot the new code before their
                // next job. This signal does not drain already-running jobs.
                $this->artisan('queue:restart');

                // Step 10: Record the new version last, once everything
                // above succeeded.
                $this->fileService->writeVersion($newVersion);
                $safeToResume = true;
                $this->recordPhase('complete');
            } catch (\Throwable $applyError) {
                // The install is now half-updated (files and/or schema); restore
                // the maintenance-mode backup before surfacing the failure.
                Log::error('Update failed after mutating the installation; restoring from backup', [
                    'error' => $applyError->getMessage(),
                    'backup' => $backupPath,
                ]);
                $this->log($progressCallback, 'Update failed; restoring previous version...');
                $this->recordPhase('rollback');
                $restore = $this->restoreFromBackup($backupPath);

                if (! ($restore['success'] ?? false)) {
                    throw new Exception(
                        'Update failed ('.$applyError->getMessage().') and restoring the backup also failed ('
                        .($restore['message'] ?? 'unknown error').'). The application remains in maintenance mode. Restore '.$backupPath.' by hand.',
                        0,
                        $applyError
                    );
                }
                $safeToResume = true;
                $rolledBack = true;

                throw new Exception(
                    'Update failed and the previous version was restored: '
                    .$applyError->getMessage(),
                    0,
                    $applyError
                );
            }

            // Step 11: Cleanup temp files. Benign — these are temp artifacts only,
            // so a cleanup failure must not roll back an otherwise-successful update.
            $this->log($progressCallback, 'Cleaning up temporary files...');
            $this->removeRunTempFiles($zipPath, $extractPath);
            $zipPath = $extractPath = null;

            $this->log($progressCallback, 'Update completed successfully!');

            $this->securityEvents->record(SecurityEvent::UPDATE_FINISHED, [
                'from_version' => $this->currentVersion,
                'to_version' => $newVersion,
                'backup' => UpdateSecurityEvents::backupName($backupPath),
            ] + $this->eventContext);

            // Only now that the update succeeded: the older pre-update
            // backups are no longer the only way back.
            $this->pruneOldPreUpdateBackups($backupPath);

            return [
                'success' => true,
                'message' => 'Update completed successfully',
                'backup_path' => $backupPath,
                'new_version' => $newVersion,
            ] + ($warnings === [] ? [] : ['warnings' => $warnings]);

        } catch (BackgroundJobsRunningException $e) {
            Log::warning('Update refused: background jobs are still running', ['component' => 'update_service', 'jobs' => $e->jobs]);
            $this->log($progressCallback, $e->getMessage());
            $this->recordUpdateFailure($started, $newVersion, $e, $e->getMessage(), false);

            return [
                'success' => false,
                'message' => $e->getMessage(),
                'error' => 'jobs_running',
                'jobs' => $e->jobs,
            ] + ($warnings === [] ? [] : ['warnings' => $warnings]);
        } catch (InsufficientDiskSpaceException $e) {
            Log::warning('Update refused: not enough free disk space', [
                'needed_bytes' => $e->neededBytes,
                'free_bytes' => $e->freeBytes,
            ]);
            $this->log($progressCallback, $e->getMessage());
            $this->recordUpdateFailure($started, $newVersion, $e, $e->getMessage(), false);

            return [
                'success' => false,
                'message' => $e->getMessage(),
                'error' => 'insufficient_disk_space',
                'needed_bytes' => $e->neededBytes,
                'free_bytes' => $e->freeBytes,
            ];
        } catch (\Throwable $e) {
            Log::error('Update failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);

            // The rollback path already words its message as "Update failed
            // ..."; don't say it twice.
            $message = str_starts_with($e->getMessage(), 'Update failed')
                ? $e->getMessage()
                : 'Update failed: '.$e->getMessage();

            $this->log($progressCallback, $message);
            $this->recordUpdateFailure($started, $newVersion, $e, $message, $rolledBack);

            return [
                'success' => false,
                'message' => $message,
                'error' => $e->getMessage(),
            ];
        } finally {
            $this->removeRunTempFiles($zipPath, $extractPath);

            if ($maintenanceStarted && $safeToResume && ! $wasInMaintenance) {
                $this->log($progressCallback, 'Disabling maintenance mode...');
                try {
                    $this->bringUp();
                } catch (\Throwable $upError) {
                    Log::error('Failed to bring the application up after the update', ['error' => $upError->getMessage()]);
                    $this->log($progressCallback, 'Could not disable maintenance mode: run php artisan up.');
                }
            }

            // The install is consistent again (updated, rolled back, or never
            // touched): nothing left to recover. Kept when the rollback failed.
            if ($stateRecorded && $safeToResume) {
                $this->state->clear();
            }

            $this->heldLock = null;
            $this->state->releaseRunLock();
            $lock->release();
        }
    }

    /**
     * Restore from backup.
     *
     * Holds the update lock (LOCK) for the whole restore, like an update, so
     * update:clean-temp, an update or another restore cannot run meanwhile
     * and delete the unpacked backup. The rollback inside update() already
     * holds the lock and restores under it.
     *
     * @param  string  $backupPath  Path to the backup file
     * @param  string|null  $bypassSecret  The maintenance bypass secret (see newBypassSecret()). Never logged.
     * @return array{success: bool, message: string, error?: string} Restore result
     */
    public function restoreFromBackup(string $backupPath, #[\SensitiveParameter] ?string $bypassSecret = null): array
    {
        if ($this->heldLock !== null) {
            return $this->performRestore($backupPath);
        }

        $startedAt = now()->toIso8601String();
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);

        if (! $this->acquireLocks($lock)) {
            return [
                'success' => false,
                'message' => 'An update or restore is already in progress. Please wait for it to finish.',
                'error' => 'update_in_progress',
            ];
        }

        $this->heldLock = $lock;

        try {
            // It would take the requested update's record over and drop it.
            $this->dropStaleRequest();
            if (UpdateState::isRequested($this->state->read())) {
                return self::requestedRefusal();
            }

            $this->state->startProgress();
            $this->log(null, 'Restoring '.basename($backupPath).'...');
            $this->sweepStagedCopies();

            $result = $this->performRestore($backupPath, $bypassSecret, recordState: true, drain: true);
            $this->recordRestore($backupPath, $result);
            $this->log(null, $result['message']);
            $this->recordResult('restore', $result, $startedAt, $this->currentVersion, null);

            return $result;
        } finally {
            $this->heldLock = null;
            $this->state->releaseRunLock();
            $lock->release();
        }
    }

    /**
     * Finish off an update or restore whose process was killed: restore the
     * backup it recorded (or, when it had not changed any files yet or had
     * already finished, restore nothing), bring the site up and remove the
     * record.
     *
     * Refused while the run lock shows the update is still running. A cache
     * lock left by the killed process is stale and is released.
     *
     * A killed process leaves the site in maintenance mode. When it is up
     * although the record still needs a restore, someone repaired it by
     * hand, and restoring the backup would throw away the data entered
     * since: that is refused (error site_running) unless $force is set.
     * discardInterrupted() forgets such a record instead.
     *
     * @param  string|null  $bypassSecret  Used only if the restore has to put the site into maintenance mode. Never logged.
     * @param  bool  $force  Restore even though the site is running.
     * @return array{success: bool, recovered: bool, message: string, error?: string}
     */
    public function recover(#[\SensitiveParameter] ?string $bypassSecret = null, bool $force = false): array
    {
        $startedAt = now()->toIso8601String();
        $record = $this->state->read();

        $result = $this->runRecovery($bypassSecret, $force);

        $this->recordResult('recover', $result, $startedAt, $record['from_version'] ?? null, $record['to_version'] ?? null);

        return $result;
    }

    /**
     * The recovery itself (see recover()).
     *
     * @return array{success: bool, recovered: bool, message: string, error?: string}
     */
    private function runRecovery(#[\SensitiveParameter] ?string $bypassSecret, bool $force): array
    {
        $state = $this->state->read();

        if ($state === null) {
            return [
                'success' => true,
                'recovered' => false,
                'message' => 'Nothing to recover: no interrupted update or restore was found.',
            ];
        }

        $busy = [
            'success' => false,
            'recovered' => false,
            'message' => 'An update or restore is still running. Wait for it to finish, then check the Updates page again.',
            'error' => 'update_in_progress',
        ];

        if (! $this->state->acquireRunLock()) {
            return $busy;
        }

        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);

        if (! $lock->get()) {
            // A live update would hold the run lock this process just took,
            // so whoever took the cache lock is gone.
            if (! $this->state->holdsRunLock()) {
                $this->state->releaseRunLock();

                // Without flock() the cache lock is the only guard, and a
                // killed update keeps it for up to LOCK_SECONDS.
                return ['message' => $busy['message'].' If no update is running (its process was killed), clear the lock with php artisan cache:clear and recover again.'] + $busy;
            }

            Log::warning('Releasing the update lock of an update or restore that was interrupted', ['component' => 'update_service']);
            $lock->forceRelease();

            if (! $lock->get()) {
                $this->state->releaseRunLock();

                return $busy;
            }
        }

        $this->heldLock = $lock;

        try {
            // Looked at again under the locks: an update that was still
            // finishing a moment ago may have removed its record since.
            $state = $this->state->read();
            if ($state === null) {
                return [
                    'success' => true,
                    'recovered' => false,
                    'message' => 'Nothing to recover: no interrupted update or restore was found.',
                ];
            }

            if (isset($state['corrupt'])) {
                throw new Exception('The update record '.$this->state->path().' cannot be read. Check the site, restore a backup if needed, then discard the record.');
            }

            $restore = $this->phaseNeedsRestore($state);
            $backupPath = is_string($state['backup_path'] ?? null) ? $state['backup_path'] : null;

            if ($restore && ! $force && ! app()->isDownForMaintenance()) {
                return [
                    'success' => false,
                    'recovered' => false,
                    'message' => 'The site is not in maintenance mode, so it was probably repaired by hand. Recovering would put back the backup taken before the interrupted '
                        .$state['operation'].' (files and database) and lose everything entered since. If the site works, discard the record instead; to restore the backup anyway, force the recovery.',
                    'error' => 'site_running',
                ];
            }

            $this->sweepStagedCopies();

            $this->state->startProgress();
            $this->log(null, 'Recovering the interrupted '.$state['operation'].'...');
            Log::info('Recovering an interrupted '.$state['operation'], [
                'component' => 'update_service',
                'phase' => $state['phase'],
                'backup' => $backupPath,
            ]);

            if ($restore) {
                if ($backupPath === null) {
                    throw new Exception('The interrupted '.$state['operation'].' recorded no backup to restore.');
                }

                $result = $this->performRestore($backupPath, $bypassSecret);
                $this->recordRestore($backupPath, $result, ['recovered_operation' => $state['operation'] ?? null]);
                if (! ($result['success'] ?? false)) {
                    throw new Exception($result['message'] ?? 'The backup could not be restored.');
                }
            }

            if (app()->isDownForMaintenance()) {
                $this->artisan('up');
            }

            if (! $this->state->clear()) {
                throw new Exception('The site was recovered, but the update record '.$this->state->path().' could not be removed. Delete it by hand.');
            }
            $this->state->forgetRequestSecret();

            return [
                'success' => true,
                'recovered' => true,
                'message' => $restore
                    ? 'Recovered: restored '.basename((string) $backupPath).' and took the site out of maintenance mode.'
                    : 'Recovered: no files needed restoring; took the site out of maintenance mode.',
            ];
        } catch (\Throwable $e) {
            Log::error('Recovering an interrupted update failed', ['component' => 'update_service', 'error' => $e->getMessage()]);

            return [
                'success' => false,
                'recovered' => false,
                'message' => 'Recovery failed: '.$e->getMessage(),
                'error' => 'recovery_failed',
            ];
        } finally {
            $this->heldLock = null;
            $this->state->releaseRunLock();
            $lock->release();
        }
    }

    /**
     * Hand an update to the scheduler: record it as requested, with the
     * bypass secret the admin was shown kept for `down --secret` (see
     * UpdateState). `php artisan app:update --run-requested`, scheduled every
     * minute, runs it in CLI PHP. Refused while any update or restore is
     * running, recorded or waiting.
     *
     * @return array{success: bool, message: string, handed_off?: bool, error?: string}
     */
    public function requestUpdate(int|string|null $requestedBy, #[\SensitiveParameter] string $bypassSecret): array
    {
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);

        if (! $this->acquireLocks($lock)) {
            return [
                'success' => false,
                'message' => 'An update is already in progress. Please wait for it to finish.',
                'error' => 'update_in_progress',
            ];
        }

        try {
            $this->dropStaleRequest();
            $record = $this->state->read();
            if (UpdateState::isRequested($record)) {
                return self::requestedRefusal();
            }
            if ($record !== null) {
                return [
                    'success' => false,
                    'message' => 'An earlier update or restore did not finish. Recover it first: use Recover on the Updates page, or run php artisan app:update --recover.',
                    'error' => 'interrupted_update_pending',
                ];
            }

            // The secret first: a record without it would start the update
            // with a bypass link the admin was never shown.
            $this->state->storeRequestSecret($bypassSecret);
            try {
                $this->state->request($this->currentVersion, $requestedBy);
            } catch (\Throwable $e) {
                $this->state->forgetRequestSecret();

                throw $e;
            }

            // The page follows the progress: not the last run's.
            $this->state->startProgress();
            Log::info('Update handed to the scheduler', ['component' => 'update_service', 'requested_by' => $requestedBy]);

            return [
                'success' => true,
                'handed_off' => true,
                'message' => 'The scheduler will start the update within a minute.',
            ];
        } catch (\Throwable $e) {
            Log::error('Could not hand the update to the scheduler', ['component' => 'update_service', 'error' => $e->getMessage()]);

            return [
                'success' => false,
                'message' => 'Could not hand the update to the scheduler: '.UpdateSecurityEvents::error($e->getMessage()),
                'error' => 'request_failed',
            ];
        } finally {
            $this->state->releaseRunLock();
            $lock->release();
        }
    }

    /**
     * Run the update handed to the scheduler, if there is one: the
     * scheduled `php artisan app:update --run-requested`. Under both locks it
     * removes the request (so it runs once) and runs the update with the
     * stored bypass secret, which is deleted once maintenance mode has begun
     * or the run ends. Null when no update is waiting, or another process
     * holds the locks (it runs on a later pass if it is still waiting).
     *
     * @return array{success: bool, message: string, error?: string}|null
     */
    public function runRequestedUpdate(?callable $progressCallback = null): ?array
    {
        // Every minute: look before locking anything.
        if (! UpdateState::isRequested($this->state->read())) {
            return null;
        }

        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);

        if (! $this->acquireLocks($lock)) {
            return null;
        }

        // Too late: the page that asked has given up on it, and the admin
        // may no longer expect the site to go down.
        $this->dropStaleRequest();
        $record = $this->state->read();

        if (! UpdateState::isRequested($record) || ! $this->state->clear()) {
            $this->state->releaseRunLock();
            $lock->release();

            return null;
        }

        $startedAt = now()->toIso8601String();
        $this->targetVersion = null;
        $requestedBy = $record['requested_by'] ?? null;
        $this->eventContext = ['requested_by' => $requestedBy, 'requested_at' => $record['requested_at'] ?? null];

        // Without the secret the admin holds, the site would go down behind
        // a link nobody has (a different cron user cannot read the file,
        // say). Not started: the page then runs it in its own request.
        $bypassSecret = $this->state->requestSecret();
        if ($bypassSecret === null) {
            try {
                return $this->refuseRequestWithoutSecret($startedAt);
            } finally {
                $this->state->forgetRequestSecret();
                $this->eventContext = [];
                $this->state->releaseRunLock();
                $lock->release();
            }
        }

        Log::info('Running the update handed to the scheduler', ['component' => 'update_service', 'requested_by' => $requestedBy]);

        try {
            // runUpdate() releases both locks when it ends.
            $result = $this->runUpdate(null, $progressCallback, $bypassSecret, null, $lock);
        } finally {
            $this->state->forgetRequestSecret();
            $this->eventContext = [];
        }

        $this->recordResult('update', $result, $startedAt, $this->currentVersion, $this->targetVersion);

        return $result;
    }

    /**
     * The update handed to the scheduler could not be started because its
     * bypass secret cannot be read: record that (result and security log)
     * and leave the site up.
     *
     * @return array{success: false, message: string, error: string}
     */
    private function refuseRequestWithoutSecret(string $startedAt): array
    {
        $message = 'Could not read the bypass secret of the update handed to the scheduler, so it was not started. Install it again from the Updates page.';
        Log::error($message, ['component' => 'update_service'] + $this->eventContext);

        $this->securityEvents->record(SecurityEvent::UPDATE_FAILED, [
            'from_version' => $this->currentVersion,
            'to_version' => null,
            'rolled_back' => false,
            'reason' => 'request_secret_missing',
            'error' => UpdateSecurityEvents::error($message),
        ] + $this->eventContext);

        $result = ['success' => false, 'message' => $message, 'error' => 'request_secret_missing'];
        $this->recordResult('update', $result, $startedAt, $this->currentVersion, null);

        return $result;
    }

    /**
     * Withdraw an update handed to the scheduler that has not started: the
     * Updates page does so when the scheduler has not picked it up within
     * three minutes, then runs it in its own request. Under both locks, so
     * a request the scheduler has started is never withdrawn.
     *
     * @return array{success: bool, withdrawn: bool, message: string, error?: string}
     */
    public function withdrawRequest(): array
    {
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);

        if (! $this->acquireLocks($lock)) {
            return [
                'success' => true,
                'withdrawn' => false,
                'message' => 'The scheduler has started the update.',
            ];
        }

        try {
            if (! UpdateState::isRequested($this->state->read())) {
                return [
                    'success' => true,
                    'withdrawn' => false,
                    'message' => 'No update is waiting for the scheduler.',
                ];
            }

            if (! $this->state->clear()) {
                return [
                    'success' => false,
                    'withdrawn' => false,
                    'message' => 'Could not remove the update request.',
                    'error' => 'withdraw_failed',
                ];
            }

            $this->state->forgetRequestSecret();
            Log::info('Withdrew an update the scheduler had not started', ['component' => 'update_service']);

            return [
                'success' => true,
                'withdrawn' => true,
                'message' => 'The update request was withdrawn.',
            ];
        } finally {
            $this->state->releaseRunLock();
            $lock->release();
        }
    }

    /**
     * The update waiting for the scheduler, for the Updates page; null when
     * none is.
     *
     * @return array{requested_at: string|null, age_seconds: int|null, requested_by: string|null, pickup_seconds: int}|null
     */
    public function waitingRequest(): ?array
    {
        $this->expireStaleRequest();
        $record = $this->state->read();

        if (! UpdateState::isRequested($record)) {
            return null;
        }

        $requestedBy = $record['requested_by'] ?? null;

        return [
            'requested_at' => is_string($record['requested_at'] ?? null) ? $record['requested_at'] : null,
            'age_seconds' => self::requestAge($record),
            'requested_by' => $requestedBy === null ? null : User::query()->whereKey($requestedBy)->value('name'),
            'pickup_seconds' => self::PICKUP_SECONDS,
        ];
    }

    /**
     * How many seconds ago an update was handed to the scheduler; null for
     * a record that is not a request, or has no readable time.
     *
     * @param  array<string, mixed>|null  $record
     */
    public static function requestAge(?array $record): ?int
    {
        if (! UpdateState::isRequested($record) || ! is_string($record['requested_at'] ?? null)) {
            return null;
        }

        $requestedAt = strtotime($record['requested_at']);

        return $requestedAt === false ? null : max(0, now()->getTimestamp() - $requestedAt);
    }

    /**
     * Whether $record is a request the scheduler never picked up (see
     * STALE_REQUEST_SECONDS). One with no readable time counts too, or it
     * would block updates for good.
     *
     * @param  array<string, mixed>|null  $record
     */
    private static function isStaleRequest(?array $record): bool
    {
        if (! UpdateState::isRequested($record)) {
            return false;
        }

        $age = self::requestAge($record);

        return $age === null || $age > self::STALE_REQUEST_SECONDS;
    }

    /**
     * Withdraw a request the scheduler never picked up, with its secret.
     * The caller holds both locks.
     */
    private function dropStaleRequest(): void
    {
        $record = $this->state->read();

        if (! self::isStaleRequest($record) || ! $this->state->clear()) {
            return;
        }

        $this->state->forgetRequestSecret();

        // The admin may have closed the page, so the result and the security
        // log say what became of it.
        $message = 'The update handed to the scheduler was not started within '.intdiv(self::STALE_REQUEST_SECONDS, 60).' minutes, so it was withdrawn. Install it again from the Updates page.';
        $context = ['requested_by' => $record['requested_by'] ?? null, 'requested_at' => $record['requested_at'] ?? null];
        Log::warning($message, ['component' => 'update_service'] + $context);

        $this->securityEvents->record(SecurityEvent::UPDATE_FAILED, [
            'from_version' => $this->currentVersion,
            'to_version' => null,
            'rolled_back' => false,
            'reason' => 'request_expired',
            'error' => UpdateSecurityEvents::error($message),
        ] + $context);

        $result = ['success' => false, 'message' => $message, 'error' => 'request_expired'];
        $this->recordResult('update', $result, is_string($context['requested_at']) ? $context['requested_at'] : now()->toIso8601String(), $this->currentVersion, null);
    }

    /**
     * Withdraw a request the scheduler never picked up, taking both locks
     * briefly; nothing when the locks are busy (it is then being run, or
     * withdrawn by another process).
     */
    public function expireStaleRequest(): void
    {
        if (! self::isStaleRequest($this->state->read())) {
            return;
        }

        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);

        if (! $this->acquireLocks($lock)) {
            return;
        }

        try {
            $this->dropStaleRequest();
        } finally {
            $this->state->releaseRunLock();
            $lock->release();
        }
    }

    /**
     * @return array{success: false, message: string, error: string}
     */
    private static function requestedRefusal(): array
    {
        return [
            'success' => false,
            'message' => 'An update is waiting for the scheduler to start it. Wait for it to finish, or withdraw it on the Updates page once it has waited 3 minutes.',
            'error' => 'update_requested',
        ];
    }

    /**
     * Take the cache lock and the run lock for an update or restore.
     *
     * A busy cache lock is stale when this process can take the run lock: a
     * live update or restore would hold it. That happens when one is killed
     * before it records anything (during the download, say), which leaves
     * no record for Recover and the cache lock for LOCK_SECONDS; it is
     * released here, as recover() does. Without working flock() the cache
     * lock is all that shows a live run, so it is respected.
     */
    private function acquireLocks(Lock $lock): bool
    {
        if ($lock->get()) {
            if ($this->acquireRunLockSoon()) {
                return true;
            }

            $lock->release();

            return false;
        }

        if (! $this->acquireRunLockSoon()) {
            return false;
        }

        if (! $this->state->holdsRunLock()) {
            return false;
        }

        Log::warning('Releasing the update lock of an update or restore that was interrupted', ['component' => 'update_service']);
        $lock->forceRelease();

        if ($lock->get()) {
            return true;
        }

        $this->state->releaseRunLock();

        return false;
    }

    /**
     * Take the run lock, trying again briefly: a status poll
     * (UpdateState::isRunning()) holds it for a moment to see whether a run
     * is alive, and must not make a run fail.
     */
    private function acquireRunLockSoon(): bool
    {
        for ($attempt = 1; ; $attempt++) {
            if ($this->state->acquireRunLock()) {
                return true;
            }
            if ($attempt >= self::RUN_LOCK_ATTEMPTS) {
                return false;
            }
            usleep(self::RUN_LOCK_RETRY_MICROSECONDS);
        }
    }

    /**
     * The update or restore whose process was killed, for the Updates page;
     * null when there is none or it is still running.
     *
     * @return array{operation: string|null, phase: string|null, from_version: string|null, to_version: string|null, started_at: string|null, backup_file: string|null}|null
     */
    public function interruptedOperation(): ?array
    {
        $this->expireStaleRequest();
        $state = $this->state->read();

        // An update waiting for the scheduler is not an interrupted one.
        if ($state === null || UpdateState::isRequested($state) || $this->state->isRunning()) {
            return null;
        }

        $backupPath = $state['backup_path'] ?? null;

        return [
            'operation' => $state['operation'] ?? null,
            'phase' => $state['phase'] ?? null,
            'from_version' => $state['from_version'] ?? null,
            'to_version' => $state['to_version'] ?? null,
            'started_at' => $state['started_at'] ?? null,
            'backup_file' => is_string($backupPath) ? basename($backupPath) : null,
            // Up although the record is still there: repaired by hand.
            'site_running' => ! app()->isDownForMaintenance(),
            'needs_restore' => $this->phaseNeedsRestore($state),
            'corrupt' => isset($state['corrupt']),
        ];
    }

    /**
     * Forget the record of an unfinished update or restore without
     * restoring anything: for a site that was repaired by hand, or a record
     * that cannot be read. Refused while one is still running.
     *
     * @return array{success: bool, message: string, error?: string}
     */
    public function discardInterrupted(): array
    {
        if ($this->state->read() === null) {
            return ['success' => true, 'message' => 'There is no record of an unfinished update or restore to discard.'];
        }

        if (! $this->state->acquireRunLock()) {
            return [
                'success' => false,
                'message' => 'An update or restore is still running. Wait for it to finish.',
                'error' => 'update_in_progress',
            ];
        }

        // Without a working run lock, the cache lock is all that shows a live
        // update. With one, a busy cache lock is a stale one.
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        $haveCacheLock = $lock->get();

        if (! $haveCacheLock && ! $this->state->holdsRunLock()) {
            $this->state->releaseRunLock();

            return [
                'success' => false,
                'message' => 'An update or restore is still running. Wait for it to finish.',
                'error' => 'update_in_progress',
            ];
        }

        try {
            if (! $this->state->clear()) {
                return [
                    'success' => false,
                    'message' => 'Could not remove the update record '.$this->state->path().'. Delete it by hand.',
                    'error' => 'discard_failed',
                ];
            }

            $this->state->forgetRequestSecret();
            Log::warning('Discarded the record of an unfinished update or restore', ['component' => 'update_service']);

            return ['success' => true, 'message' => 'Discarded the record of the unfinished update or restore.'];
        } finally {
            if ($haveCacheLock) {
                $lock->release();
            }
            $this->state->releaseRunLock();
        }
    }

    /**
     * Whether $backupPath is the backup an unfinished update or restore
     * recorded, which a recovery needs.
     */
    public function isRecordedBackup(string $backupPath): bool
    {
        $recorded = $this->state->read()['backup_path'] ?? null;

        if (! is_string($recorded)) {
            return false;
        }

        $normalize = fn (string $path): string => str_replace('\\', '/', realpath($path) ?: $path);

        return $normalize($recorded) === $normalize($backupPath);
    }

    /**
     * Whether recovering from a record means restoring its backup: before
     * the backup existed no file had been changed, and after the version was
     * written the update had finished. An update waiting for the scheduler
     * has changed nothing: recovering just withdraws it.
     *
     * @param  array<string, mixed>  $state
     */
    private function phaseNeedsRestore(array $state): bool
    {
        return ! isset($state['corrupt'])
            && ! in_array($state['phase'] ?? null, [UpdateState::REQUESTED, 'maintenance', 'backup', 'complete'], true);
    }

    /**
     * Keep the newest update.keep_pre_update_backups pre-update backups (at
     * least two) after a successful update. This run's backup and the one an
     * unfinished update or restore recorded are never deleted, nor are
     * backups made by hand. Best effort: a failure is logged and never turns
     * the finished update into a failed one.
     */
    protected function pruneOldPreUpdateBackups(string $newBackup): void
    {
        try {
            $protected = [$newBackup];
            $recorded = $this->state->read()['backup_path'] ?? null;
            if (is_string($recorded)) {
                $protected[] = $recorded;
            }

            $deleted = $this->backupService->prunePreUpdateBackups((int) config('update.keep_pre_update_backups', 3), $protected);

            foreach ($deleted as $name) {
                $this->securityEvents->record(SecurityEvent::BACKUP_DELETED, ['backup' => $name, 'reason' => 'pre_update_retention']);
            }

            if ($deleted !== []) {
                Log::info('Deleted old pre-update backups', ['component' => 'update_service', 'deleted' => $deleted]);
            }
        } catch (\Throwable $e) {
            Log::warning('Could not delete old pre-update backups', ['component' => 'update_service', 'error' => $e->getMessage()]);
        }
    }

    /**
     * Remove staged copies (<dir>.incoming-*, <dir>.outgoing-*) left beside
     * the application by a swap whose process was killed; they can hold a
     * copy of vendor/ each. Best effort, and only under the update locks.
     */
    protected function sweepStagedCopies(): void
    {
        try {
            $removed = $this->fileService->removeStagedCopies();

            if ($removed !== []) {
                Log::info('Removed staged copies left by an interrupted update or restore', ['component' => 'update_service', 'removed' => $removed]);
            }
        } catch (\Throwable $e) {
            Log::warning('Could not remove staged copies left by an interrupted update or restore', ['component' => 'update_service', 'error' => $e->getMessage()]);
        }
    }

    /**
     * Record a failed update in the security log, once it got past the
     * checks that refuse to start one. The message is recorded without
     * server paths; the full one is in the application log.
     */
    private function recordUpdateFailure(bool $started, ?string $newVersion, \Throwable $e, string $message, bool $rolledBack): void
    {
        if (! $started) {
            return;
        }

        $this->securityEvents->record(SecurityEvent::UPDATE_FAILED, [
            'from_version' => $this->currentVersion,
            'to_version' => $newVersion,
            'rolled_back' => $rolledBack,
            'error_class' => UpdateSecurityEvents::errorClass($e),
            'error' => UpdateSecurityEvents::error($message),
        ] + $this->eventContext);
    }

    /**
     * Record a restore in the security log. Called after it, since it puts
     * back the database of the backup.
     *
     * @param  array{success: bool, message?: string, error?: string}  $result
     * @param  array<string, mixed>  $properties
     */
    private function recordRestore(string $backupPath, array $result, array $properties = []): void
    {
        $succeeded = (bool) ($result['success'] ?? false);

        $this->securityEvents->record(
            $succeeded ? SecurityEvent::BACKUP_RESTORED : SecurityEvent::BACKUP_RESTORE_FAILED,
            ['backup' => UpdateSecurityEvents::backupName($backupPath)]
                + array_filter($properties, fn ($value) => $value !== null)
                + ($succeeded ? [] : ['error' => UpdateSecurityEvents::error((string) ($result['error'] ?? $result['message'] ?? ''))]),
        );
    }

    /**
     * Record how a run ended, for the Updates page (see
     * UpdateState::recordResult()). Not for a refusal because another run
     * holds the locks or an update waits for the scheduler: the result file
     * is that run's. Best effort.
     *
     * @param  array<string, mixed>  $result
     */
    private function recordResult(string $operation, array $result, string $startedAt, ?string $fromVersion, ?string $toVersion): void
    {
        if (in_array($result['error'] ?? null, ['update_in_progress', 'update_requested'], true)) {
            return;
        }

        try {
            $this->state->recordResult($operation, $result, $startedAt, $fromVersion, $toVersion);
        } catch (\Throwable $e) {
            Log::warning('Could not record the result of the '.$operation, ['component' => 'update_service', 'error' => $e->getMessage()]);
        }
    }

    /**
     * Move the update record on. Best effort: a phase that is not recorded
     * only makes a recovery more cautious, never wrong.
     */
    protected function recordPhase(string $phase): void
    {
        try {
            $this->state->advance($phase);
        } catch (\Throwable $e) {
            Log::warning('Could not record the update phase', ['component' => 'update_service', 'phase' => $phase, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @return array{success: bool, message: string, error?: string, warnings?: list<string>}
     */
    protected function performRestore(string $backupPath, #[\SensitiveParameter] ?string $bypassSecret = null, bool $recordState = false, bool $drain = false): array
    {
        $maintenanceStarted = false;
        $wasInMaintenance = app()->isDownForMaintenance();
        $safeToResume = true;
        $extractPath = null;
        $stateRecorded = false;
        $restored = false;
        $warnings = [];
        $keepState = false;
        // A record of an earlier interrupted run, put back if this restore
        // stops before changing anything.
        $earlierState = $recordState ? $this->state->read() : null;

        try {
            if (! File::exists($backupPath)) {
                throw new Exception('Backup file not found');
            }

            // While the site is still up: once files are being replaced, a path
            // that cannot be written leaves it in maintenance mode.
            $unwritable = $this->fileService->unrestorablePaths();
            if ($unwritable !== []) {
                throw new Exception(
                    'The backup cannot replace the application files: '.implode(', ', $unwritable)
                    .' cannot be written by the user PHP runs as. Nothing was changed. On Docker, run the image of the '
                    .'version the backup came from and restore its database from a database backup; otherwise give that '
                    .'user write access and restore again.'
                );
            }

            if ($recordState) {
                $this->state->begin('restore', 'maintenance', $backupPath, $this->currentVersion, null);
                $stateRecorded = true;
            }

            // Put application in maintenance mode. When it already is (the
            // rollback of a failed update, a recovery), leave it as it is:
            // running down again would drop the bypass secret the admin holds.
            if (! $wasInMaintenance) {
                $down = $bypassSecret === null ? Artisan::call('down') : Artisan::call('down', ['--secret' => $bypassSecret]);
                if ($down !== 0) {
                    throw new Exception('Could not enable maintenance mode; the backup was not restored.');
                }
                $maintenanceStarted = true;
            }

            // A manual restore replaces the database under running jobs just
            // as an update does. Never the rollback inside update() or a
            // recovery: a repair must not be refused.
            if ($drain) {
                $this->drainBackgroundWork(null, $warnings);
            }

            $extractPath = $this->fileService->getTempPath().'/restore_'.time().'_'.bin2hex(random_bytes(4));
            File::makeDirectory($extractPath, 0755, true, true);

            $zip = new \ZipArchive;
            if ($zip->open($backupPath) !== true) {
                throw new Exception('Could not open backup file');
            }

            try {
                // Backups hold vendor/ and storage/, so they are allowed to
                // be much larger than a release package.
                SafeZipExtractor::validate($zip, $extractPath, [
                    'max_entries' => (int) config('update.restore_max_entry_count', 500000),
                    'max_bytes' => (int) config('update.restore_max_extracted_bytes', 4 * 1024 * 1024 * 1024),
                ]);
                $zip->extractTo($extractPath);
            } finally {
                $zip->close();
            }

            // Restore files
            if ($stateRecorded) {
                $this->recordPhase('restore');
            }
            $safeToResume = false;
            $this->fileService->replaceFiles($extractPath);

            // Restore the database the same way it was captured (the archive's
            // manifest records the method). A failure throws and fails the
            // whole restore loudly rather than reporting success over data
            // that was never rolled back.
            $databaseMethod = $this->backupService->restoreDatabase($extractPath);
            Log::info('Backup restore: database', ['method' => $databaseMethod ?? 'none (files-only backup)']);

            // Clear caches (in a fresh process: this one may have loaded
            // classes from the files that were just rolled back).
            $this->artisan('optimize:clear');
            $this->artisan('optimize');
            $this->artisan('queue:restart');
            $safeToResume = true;
            $restored = true;
            $message = 'Backup restored successfully';

            // It took over from an interrupted run, and with it that run's
            // maintenance mode: nothing else will end it, and the record that
            // would let Recover do so is about to go.
            if ($earlierState !== null && $wasInMaintenance) {
                try {
                    $this->artisan('up');
                } catch (\Throwable $upError) {
                    Log::error('Failed to bring the application up after the restore', ['error' => $upError->getMessage()]);
                    $this->recordPhase('complete');
                    $keepState = true;
                    $message .= ', but the site could not be taken out of maintenance mode ('.$upError->getMessage()
                        .'). Use Recover on the Updates page, or run php artisan app:update --recover.';
                }
            }

            return [
                'success' => true,
                'message' => $message,
            ] + ($warnings === [] ? [] : ['warnings' => $warnings]);

        } catch (BackgroundJobsRunningException $e) {
            Log::warning('Restore refused: background jobs are still running', ['component' => 'update_service', 'jobs' => $e->jobs]);

            return [
                'success' => false,
                'message' => $e->getMessage(),
                'error' => 'jobs_running',
                'jobs' => $e->jobs,
            ];
        } catch (\Throwable $e) {
            Log::error('Restore failed', ['error' => $e->getMessage()]);

            return [
                'success' => false,
                'message' => 'Restore failed: '.$e->getMessage().($safeToResume ? '' : ' The application remains in maintenance mode; finish restoring it before running php artisan up.'),
                'error' => $e->getMessage(),
            ];
        } finally {
            // The unpacked backup is only read during the restore; the archive
            // itself stays in the backups folder for a retry by hand.
            if ($extractPath !== null && File::isDirectory($extractPath)) {
                try {
                    File::deleteDirectory($extractPath);
                } catch (\Throwable $cleanupError) {
                    Log::warning('Could not remove the unpacked backup', ['error' => $cleanupError->getMessage()]);
                }
            }

            if ($maintenanceStarted && $safeToResume && ! $wasInMaintenance) {
                try {
                    $this->bringUp();
                } catch (\Throwable $upException) {
                    Log::error('Failed to bring application up after restore', ['error' => $upException->getMessage()]);
                }
            }

            // Kept while the site is half restored, for a recovery to retry.
            if ($stateRecorded && $safeToResume && ! $keepState) {
                try {
                    $restored || $earlierState === null ? $this->state->clear() : $this->state->replace($earlierState);
                } catch (\Throwable $stateError) {
                    Log::warning('Could not put back the earlier update record', ['error' => $stateError->getMessage()]);
                }
            }
        }
    }

    /**
     * Wait up to update.drain_seconds for the background jobs running when
     * maintenance mode began (see BackgroundWork). Jobs on a queue that
     * cannot be counted are only a warning, added to $warnings.
     *
     * @param  list<string>  $warnings
     *
     * @throws BackgroundJobsRunningException When some are still running.
     */
    protected function drainBackgroundWork(?callable $progressCallback, array &$warnings): void
    {
        $work = app(BackgroundWork::class);

        foreach ($work->uncountedConnections() as $queue) {
            $warning = __('Jobs on the :connection queue (:driver) cannot be checked, so they were not waited for. Stop its workers first if a long job may be running.', $queue);
            $warnings[] = $warning;
            Log::warning('Background jobs on this queue cannot be checked before the update', ['component' => 'update_service'] + $queue);
            $this->log($progressCallback, $warning);
        }

        $running = $work->waitUntilIdle(
            max(0, (int) config('update.drain_seconds', 120)),
            fn (int $count) => $this->log($progressCallback, 'Waiting for '.$count.' background '.($count === 1 ? 'job' : 'jobs').' to finish...'),
        );

        if ($running > 0) {
            throw new BackgroundJobsRunningException($running);
        }
    }

    /**
     * Refuse the update while the site is still up when the disks it writes
     * to (backups, temp, the application directory and the web root) lack
     * update.free_space_factor times what it needs: the download, the
     * extracted package, the files the backup archives, and the staged copy
     * of the largest replaced directory. The factor leaves room for the
     * database dump and for unpacking the backup again on a rollback.
     *
     * @throws InsufficientDiskSpaceException
     */
    protected function assertEnoughDiskSpace(?string $zipPath, string $extractPath): void
    {
        $factor = (float) config('update.free_space_factor', 2.5);
        if ($factor <= 0) {
            return;
        }

        $disks = app(DiskSpace::class);
        $free = null;
        $paths = [
            $this->backupService->getBackupPath(),
            $this->fileService->getTempPath(),
            $this->fileService->basePath(),
            $this->fileService->publicPath(),
        ];

        foreach (array_unique($paths) as $path) {
            $bytes = $disks->free($path);
            if ($bytes !== null) {
                $free = $free === null ? $bytes : min($free, $bytes);
            }
        }

        if ($free === null) {
            Log::warning('Could not measure free disk space before the update', ['component' => 'update_service']);

            return;
        }

        $package = $this->fileService->packageSize($extractPath);
        $download = $zipPath !== null && is_file($zipPath) ? (int) filesize($zipPath) : 0;
        $needed = (int) ceil($factor * ($download + $package['bytes'] + $package['largest'] + $this->backupService->estimatedSize()));

        if ($free < $needed) {
            throw new InsufficientDiskSpaceException($needed, $free);
        }
    }

    /**
     * Read version from VERSION file.
     *
     * @return string The version string from file, or '1.0.0' as default
     */
    protected function readVersionFile(): string
    {
        $versionFile = base_path('VERSION');

        if (File::exists($versionFile)) {
            return trim(File::get($versionFile));
        }

        return '1.0.0';
    }

    /**
     * Run an artisan command for the update.
     *
     * Once the new files are in place this PHP process still holds the old
     * classes, and config:cache boots a second application and re-points the
     * facades at it: running cache and migration commands in-process mixes old
     * and new code. They run as `php artisan ...` in a new process in the
     * application directory instead, which sees only the files on disk. When
     * processes cannot be started (proc_open disabled, no PHP CLI binary
     * found, or update.run_artisan_in_subprocess off) it falls back to an
     * in-process call.
     *
     * @param  array<string, mixed>  $parameters
     *
     * @throws \RuntimeException When the command fails.
     */
    protected function artisan(string $command, array $parameters = []): void
    {
        $processes = app(ArtisanProcess::class);

        if ($processes->available()) {
            $processes->run($command, $parameters, $this->fileService->basePath());

            return;
        }

        $status = Artisan::call($command, $parameters);
        if ($status !== 0) {
            throw new \RuntimeException("php artisan {$command} failed (exit {$status}): ".trim(Artisan::output()));
        }
    }

    /**
     * End maintenance mode after an update or restore changed the files. It
     * runs in a new process like the other post-swap commands (see
     * artisan()). When that fails, the maintenance marker is removed here
     * instead, so a good update does not leave the site down.
     *
     * @throws \Throwable When maintenance mode could not be ended either way.
     */
    protected function bringUp(): void
    {
        try {
            $this->artisan('up');
        } catch (\Throwable $e) {
            Log::warning('php artisan up failed; ending maintenance mode directly', ['component' => 'update_service', 'error' => $e->getMessage()]);

            app()->maintenanceMode()->deactivate();

            $prerendered = storage_path('framework/maintenance.php');
            if (is_file($prerendered)) {
                @unlink($prerendered);
            }

            if (app()->maintenanceMode()->active()) {
                throw $e;
            }
        }
    }

    /**
     * Log message and call progress callback.
     *
     * @param  callable|null  $callback  Optional callback to receive progress messages
     * @param  string  $message  The message to log
     */
    protected function log(?callable $callback, string $message): void
    {
        Log::info($message, ['component' => 'update_service']);

        // For the Updates page, which follows the run by polling.
        try {
            $this->state->appendProgress($message);
        } catch (\Throwable $e) {
            Log::warning('Could not record update progress', ['component' => 'update_service', 'error' => $e->getMessage()]);
        }

        if ($callback) {
            $callback($message);
        }
    }
}
