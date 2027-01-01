<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Organizations\Enums\SecurityEvent;
use App\Http\Controllers\Controller;
use App\Services\Update\UpdateSecurityEvents;
use App\Services\Update\UpdateState;
use App\Services\UpdateService;
use App\Support\SchedulerHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller for managing application updates.
 *
 * Handles checking for updates, performing updates, and
 * managing backups for the application.
 */
class UpdateController extends Controller
{
    /** Session key holding the maintenance bypass secret prepare() handed out. */
    private const BYPASS_SECRET = 'update_bypass_secret';

    /** An update is handed to a scheduler that ran within this many minutes. */
    private const HANDOFF_HEARTBEAT_MINUTES = 3;

    /**
     * @var UpdateService The update service instance
     */
    protected UpdateService $updateService;

    /**
     * Create a new controller instance.
     *
     * @param  UpdateService  $updateService  The update service instance
     * @param  UpdateSecurityEvents  $securityEvents  Records deleted backups in the security log
     * @param  SchedulerHealth  $schedulerHealth  The scheduler's heartbeat and PHP version
     */
    public function __construct(UpdateService $updateService, protected UpdateSecurityEvents $securityEvents, protected SchedulerHealth $schedulerHealth)
    {
        $this->updateService = $updateService;
    }

    /**
     * Display the update management page.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        // Ensure only admins can access updates
        if (! $user->is_admin) {
            abort(403, 'Only administrators can manage updates.');
        }

        $currentVersion = $this->updateService->getCurrentVersion();
        $latestRelease = $this->updateService->getLatestRelease();
        $updateAvailable = $this->updateService->isUpdateAvailable($latestRelease);
        $backups = $this->updateService->listBackups();

        return Inertia::render('Admin/Update/Index', [
            'currentVersion' => $currentVersion,
            'latestRelease' => $latestRelease,
            'updateAvailable' => $updateAvailable,
            'backups' => $backups,
            'githubRepo' => config('app.github_repo'),
            'interruptedUpdate' => $this->updateService->interruptedOperation(),
            // An update handed to the scheduler and not started yet.
            'waitingUpdate' => $this->updateService->waitingRequest(),
            // The cron PHP may be another version than the web PHP.
            'schedulerPhpVersion' => $this->schedulerHealth->schedulerPhpVersion(),
            'webPhpVersion' => SchedulerHealth::phpVersion(),
        ]);
    }

    /**
     * Where the running (or last) update, restore or recovery is, for the
     * Updates page to poll while its long request runs: a request cut off
     * by a proxy or the browser is not a failed update. Never holds the
     * bypass secret or a server path.
     */
    public function status(Request $request, UpdateState $state): JsonResponse
    {
        if (! $request->user()->is_admin) {
            abort(403, 'Only administrators can manage updates.');
        }

        // A request the scheduler never picked up must not keep blocking.
        $this->updateService->expireStaleRequest();

        $record = $state->read();
        if ($record !== null) {
            $backupPath = $record['backup_path'] ?? null;
            $record['backup_path'] = is_string($backupPath) ? basename($backupPath) : null;

            // How long an update has waited for the scheduler.
            $age = UpdateService::requestAge($record);
            if ($age !== null) {
                $record['age_seconds'] = $age;
            }
        }

        return response()->json([
            'record' => $record,
            'running' => $state->isRunning(),
            // A started run whose process is gone: the record is there but
            // nobody holds the run lock. The page then offers Recover.
            'interrupted' => $record !== null && ! UpdateState::isRequested($record) && $state->runLockIsFree(),
            'progress' => $state->progress(),
            'last_result' => $state->lastResult(),
            'current_version' => $this->updateService->getCurrentVersion(),
        ]);
    }

    /**
     * Check for available updates.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function check(Request $request): JsonResponse
    {
        $user = $request->user();

        // Ensure only admins can check for updates
        if (! $user->is_admin) {
            abort(403, 'Only administrators can manage updates.');
        }

        // The Check button: ask GitHub now, not the cached answer.
        $currentVersion = $this->updateService->getCurrentVersion();
        $latestRelease = $this->updateService->getLatestRelease(fresh: true);
        $updateAvailable = $this->updateService->isUpdateAvailable($latestRelease);

        return response()->json([
            'success' => true,
            'currentVersion' => $currentVersion,
            'latestRelease' => $latestRelease,
            'updateAvailable' => $updateAvailable,
        ]);
    }

    /**
     * Hand out the maintenance bypass link before an update, restore or
     * recovery starts, so the page can show it even if that long request
     * later dies. The secret is kept in the session for the next request.
     *
     * While the site is already down (the admin came back through the link
     * of an update that was cut off), that link keeps working and is the one
     * handed out: a recovery leaves maintenance mode as it is.
     */
    public function prepare(Request $request): JsonResponse
    {
        if (! $request->user()->is_admin) {
            abort(403, 'Only administrators can perform updates.');
        }

        $active = app()->isDownForMaintenance() ? (app()->maintenanceMode()->data()['secret'] ?? null) : null;
        $secret = is_string($active) && $this->isUsableSecret($active) ? $active : UpdateService::newBypassSecret();
        $request->session()->put(self::BYPASS_SECRET, $secret);

        return response()->json([
            'success' => true,
            'bypass_url' => url('/'.$secret),
            // A result the status shows that started from now on is the
            // outcome of the run the page is about to start.
            'server_time' => now()->toIso8601String(),
        ]);
    }

    /**
     * The secret prepare() handed out (once), or a new one.
     */
    private function bypassSecret(Request $request): string
    {
        $secret = $request->session()->pull(self::BYPASS_SECRET);

        return is_string($secret) && $this->isUsableSecret($secret)
            ? $secret
            : UpdateService::newBypassSecret();
    }

    /**
     * Whether a secret works as the single URL segment of a bypass link.
     */
    private function isUsableSecret(string $secret): bool
    {
        return preg_match('/^[A-Za-z0-9._~-]+$/', $secret) === 1;
    }

    /**
     * Perform the update.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();

        // Ensure only admins can perform updates
        if (! $user->is_admin) {
            abort(403, 'Only administrators can perform updates.');
        }

        // The scheduler runs it in CLI PHP, with no web time limit or proxy
        // timeout. in_request: the page's fallback when it was not picked up.
        if (! $request->boolean('in_request') && $this->schedulerCanRunUpdates()) {
            return response()->json($this->updateService->requestUpdate($user->id, $this->bypassSecret($request)));
        }

        // A browser or proxy that gives up must not stop the update halfway.
        ignore_user_abort(true);
        set_time_limit(config('limits.timeouts.update_operation'));

        $result = $this->updateService->update(null, null, $this->bypassSecret($request));

        return response()->json($result);
    }

    /**
     * Whether to hand an update to the scheduler: turned on
     * (update.via_scheduler), the scheduler ran in the last
     * HANDOFF_HEARTBEAT_MINUTES, as the same OS user (where known) and with
     * the same PHP major.minor version as this web server, and the site is
     * not already down (a bypass session
     * finishing an earlier run).
     */
    private function schedulerCanRunUpdates(): bool
    {
        if (! config('update.via_scheduler') || app()->isDownForMaintenance()) {
            return false;
        }

        $heartbeat = $this->schedulerHealth->lastHeartbeat();
        if ($heartbeat === null || $heartbeat->lessThan(now()->subMinutes(self::HANDOFF_HEARTBEAT_MINUTES))) {
            return false;
        }

        // Another OS user than the web server's cannot read the request's
        // bypass secret. Compared only where both are known.
        $schedulerUser = $this->schedulerHealth->schedulerProcessUser();
        $webUser = $this->schedulerHealth->processUser();
        if ($schedulerUser !== null && $webUser !== null && $schedulerUser !== $webUser) {
            return false;
        }

        $minor = fn (?string $version): string => implode('.', array_slice(explode('.', (string) $version), 0, 2));

        return $this->schedulerHealth->schedulerPhpVersion() !== null
            && $minor($this->schedulerHealth->schedulerPhpVersion()) === $minor(SchedulerHealth::phpVersion());
    }

    /**
     * Withdraw an update handed to the scheduler that it has not started
     * (see UpdateService::withdrawRequest()), so the page can run it in its
     * own request instead.
     */
    public function withdraw(Request $request): JsonResponse
    {
        if (! $request->user()->is_admin) {
            abort(403, 'Only administrators can perform updates.');
        }

        return response()->json($this->updateService->withdrawRequest());
    }

    /**
     * Create a backup.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function backup(Request $request): JsonResponse
    {
        $user = $request->user();

        // Ensure only admins can create backups
        if (! $user->is_admin) {
            abort(403, 'Only administrators can create backups.');
        }

        // A browser or proxy that gives up, or the request time limit, must
        // not stop the backup between the database dump and the archive.
        ignore_user_abort(true);
        set_time_limit(config('limits.timeouts.update_operation'));

        try {
            $backupPath = $this->updateService->createBackup();
            $method = $this->updateService->lastDatabaseBackupMethod();

            return response()->json([
                'success' => true,
                'message' => $method === 'none'
                    ? 'Backup created without the database (INVENTOROS_UPDATE_ALLOW_NO_DB_BACKUP is set)'
                    : "Backup created successfully (database backed up using {$method})",
                'backupPath' => $backupPath,
                'databaseMethod' => $method,
            ]);
        } catch (\Exception $e) {
            Log::error('Backup creation failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Backup failed: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * List available backups.
     */
    public function listBackups(): JsonResponse
    {
        $backups = $this->updateService->listBackups();

        return response()->json([
            'success' => true,
            'backups' => $backups,
        ]);
    }

    /**
     * Restore from a backup.
     *
     * @param  Request  $request  The incoming HTTP request containing backup file name
     */
    public function restore(Request $request): JsonResponse
    {
        $user = $request->user();

        // Ensure only admins can restore backups
        if (! $user->is_admin) {
            abort(403, 'Only administrators can restore backups.');
        }

        $validated = $request->validate([
            'backup_file' => ['required', 'string', 'regex:/^[A-Za-z0-9._-]+\.zip\z/'],
        ]);

        $knownBackups = array_column($this->updateService->listBackups(), 'filename');

        if (! in_array($validated['backup_file'], $knownBackups, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Backup file not found',
            ], 404);
        }

        $backupPath = storage_path('app/backups/'.basename($validated['backup_file']));

        if (! file_exists($backupPath)) {
            return response()->json([
                'success' => false,
                'message' => 'Backup file not found',
            ], 404);
        }

        ignore_user_abort(true);
        set_time_limit(config('limits.timeouts.update_operation'));

        $result = $this->updateService->restoreFromBackup($backupPath, $this->bypassSecret($request));

        return response()->json($result);
    }

    /**
     * Recover from an update or restore whose process was killed (see
     * UpdateService::recover()). Same access as a restore.
     */
    public function recover(Request $request): JsonResponse
    {
        if (! $request->user()->is_admin) {
            abort(403, 'Only administrators can restore backups.');
        }

        ignore_user_abort(true);
        set_time_limit(config('limits.timeouts.update_operation'));

        return response()->json($this->updateService->recover($this->bypassSecret($request)));
    }

    /**
     * Forget the record of an unfinished update or restore without restoring
     * anything (the site was repaired by hand). Same access as a restore.
     */
    public function discard(Request $request): JsonResponse
    {
        if (! $request->user()->is_admin) {
            abort(403, 'Only administrators can restore backups.');
        }

        return response()->json($this->updateService->discardInterrupted());
    }

    /**
     * Delete a backup.
     *
     * @param  Request  $request  The incoming HTTP request containing backup file name
     */
    public function deleteBackup(Request $request): JsonResponse
    {
        $user = $request->user();

        // Ensure only admins can delete backups
        if (! $user->is_admin) {
            abort(403, 'Only administrators can delete backups.');
        }

        $validated = $request->validate([
            'backup_file' => ['required', 'string', 'regex:/^[A-Za-z0-9._-]+\.zip\z/'],
            'force' => ['sometimes', 'boolean'],
        ]);

        $knownBackups = array_column($this->updateService->listBackups(), 'filename');

        if (! in_array($validated['backup_file'], $knownBackups, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Backup file not found',
            ], 404);
        }

        $backupPath = storage_path('app/backups/'.basename($validated['backup_file']));

        if (! file_exists($backupPath)) {
            return response()->json([
                'success' => false,
                'message' => 'Backup file not found',
            ], 404);
        }

        // Recovering an unfinished update or restore needs this backup.
        if (! $request->boolean('force') && $this->updateService->isRecordedBackup($backupPath)) {
            return response()->json([
                'success' => false,
                'message' => 'An unfinished update or restore needs this backup for recovery. Confirm to delete it anyway.',
                'error' => 'backup_needed_for_recovery',
            ], 409);
        }

        if (unlink($backupPath)) {
            // Also delete associated database backup if exists
            // Rename the file name only: the directory may contain "backup_"
            // or ".zip" too.
            $dbBackupName = str_replace('backup_', 'database_', substr(basename($backupPath), 0, -strlen('.zip'))).'.sql';
            $dbBackupPath = dirname($backupPath).DIRECTORY_SEPARATOR.$dbBackupName;
            if (file_exists($dbBackupPath)) {
                unlink($dbBackupPath);
            }

            $this->securityEvents->record(SecurityEvent::BACKUP_DELETED, [
                'backup' => UpdateSecurityEvents::backupName($backupPath),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Backup deleted successfully',
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Failed to delete backup',
        ], 500);
    }
}
