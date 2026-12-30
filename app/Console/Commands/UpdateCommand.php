<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\UpdateService;
use Illuminate\Console\Command;

/**
 * Console command for managing application updates from GitHub releases.
 *
 * Supports checking for updates, creating backups, listing backups,
 * and restoring from backups.
 *
 * Exit codes: 0 when it did what was asked or there was nothing to do,
 * 1 (FAILURE) when it failed or could not ask for a needed confirmation,
 * 2 (REFUSED) when the updater would not start because of the state of the
 * install: another update or restore running, an unfinished one to recover
 * first, too little disk space, background jobs still running, or a site
 * that is running again.
 */
class UpdateCommand extends Command
{
    /**
     * Nothing was changed: the updater would not start in this state. The
     * same number as Symfony's Command::INVALID, which this command never
     * returns: here 2 always means a refusal.
     */
    public const REFUSED = 2;

    /**
     * The error codes of the updater's results that mean it refused to
     * start (see REFUSED).
     */
    private const REFUSALS = ['update_in_progress', 'update_requested', 'request_secret_missing', 'interrupted_update_pending', 'insufficient_disk_space', 'jobs_running', 'site_running'];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:update
                            {--check : Only check if an update is available}
                            {--backup : Only create a backup}
                            {--list-backups : List all available backups}
                            {--restore= : Restore from a specific backup file}
                            {--recover : Recover from an interrupted update or restore: restore its backup and bring the site up}
                            {--force : With --recover, restore the backup even though the site is running; with --restore, do not ask for confirmation}
                            {--discard : Forget the record of an interrupted update or restore without restoring anything}
                            {--run-requested : Run an update requested on the Updates page, if one is waiting (the scheduler runs this every minute)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Update the application from GitHub releases';

    /**
     * The update service instance.
     *
     * @var UpdateService
     */
    protected UpdateService $updateService;

    /**
     * Create a new command instance.
     *
     * @param UpdateService $updateService
     */
    public function __construct(UpdateService $updateService)
    {
        parent::__construct();
        $this->updateService = $updateService;
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        // Handle --check option
        if ($this->option('check')) {
            return $this->checkForUpdates();
        }

        // Handle --backup option
        if ($this->option('backup')) {
            return $this->createBackup();
        }

        // Handle --list-backups option
        if ($this->option('list-backups')) {
            return $this->listBackups();
        }

        if ($this->option('recover')) {
            return $this->recover();
        }

        if ($this->option('discard')) {
            return $this->discard();
        }

        if ($this->option('run-requested')) {
            return $this->runRequested();
        }

        // Handle --restore option
        if ($backupFile = $this->option('restore')) {
            return $this->restoreBackup($backupFile);
        }

        // Perform update
        return $this->performUpdate();
    }

    /**
     * Check if an update is available
     */
    protected function checkForUpdates(): int
    {
        $this->info('Checking for updates...');

        $currentVersion = $this->updateService->getCurrentVersion();
        $this->line("Current version: <fg=cyan>{$currentVersion}</>");

        $latestRelease = $this->updateService->getLatestRelease(fresh: true);

        if (!$latestRelease) {
            $this->error('Could not fetch latest release information from GitHub.');
            return self::FAILURE;
        }

        $latestVersion = $latestRelease['version'];
        $this->line("Latest version: <fg=cyan>{$latestVersion}</>");

        if ($this->updateService->isUpdateAvailable($latestRelease)) {
            $this->info('✓ An update is available!');
            $this->newLine();
            $this->line("<fg=yellow>Release: {$latestRelease['name']}</>");
            if ($latestRelease['body']) {
                $this->newLine();
                $this->line('<fg=yellow>Release Notes:</>');
                $this->line($latestRelease['body']);
            }
            $this->newLine();
            $this->line('Run <fg=cyan>php artisan app:update</> to install the update.');
            return self::SUCCESS;
        }

        $this->info('✓ You are running the latest version.');
        return self::SUCCESS;
    }

    /**
     * Create a backup
     */
    protected function createBackup(): int
    {
        $this->info('Creating backup...');

        try {
            $backupPath = $this->updateService->createBackup();
            $this->info("✓ Backup created successfully: {$backupPath}");
            $this->info('  Database backed up using: '.$this->updateService->lastDatabaseBackupMethod());
            return self::SUCCESS;
        } catch (\Exception $e) {
            $this->error("Backup failed: {$e->getMessage()}");
            return self::FAILURE;
        }
    }

    /**
     * List available backups
     */
    protected function listBackups(): int
    {
        $backups = $this->updateService->listBackups();

        if (empty($backups)) {
            $this->info('No backups found.');
            return self::SUCCESS;
        }

        $this->info('Available backups:');
        $this->newLine();

        $rows = [];
        foreach ($backups as $backup) {
            $rows[] = [
                $backup['filename'],
                $this->formatBytes($backup['size']),
                date('Y-m-d H:i:s', $backup['created_at']),
            ];
        }

        $this->table(['Filename', 'Size', 'Created At'], $rows);

        $this->newLine();
        $this->line('To restore a backup, run:');
        $this->line('<fg=cyan>php artisan app:update --restore=backup_filename.zip</>');

        return self::SUCCESS;
    }

    /**
     * Restore from backup
     */
    protected function restoreBackup(string $backupFile): int
    {
        // Check if it's a full path or just a filename
        if (!file_exists($backupFile)) {
            $backupFile = storage_path("app/backups/{$backupFile}");
        }

        if (!file_exists($backupFile)) {
            $this->error('Backup file not found.');
            return self::FAILURE;
        }

        if (! $this->option('force')) {
            if (! $this->input->isInteractive()) {
                $this->error('A restore overwrites the current installation. Run it again with --force to restore without being asked.');

                return self::FAILURE;
            }

            if (! $this->confirm('Are you sure you want to restore from this backup? This will overwrite the current installation.')) {
                $this->info('Restore cancelled.');

                return self::SUCCESS;
            }
        }

        $this->warn('Starting restore process...');

        $result = $this->updateService->restoreFromBackup($backupFile, $this->announceBypassSecret());

        if ($result['success']) {
            $this->info('✓ ' . $result['message']);
            return self::SUCCESS;
        }

        $this->error('✗ ' . $result['message']);
        return $this->failureCode($result);
    }

    /**
     * Recover from an update or restore whose process was killed.
     */
    protected function recover(): int
    {
        $force = (bool) $this->option('force');

        $record = $force ? $this->updateService->interruptedOperation() : null;

        if ($record !== null) {
            $started = $record['started_at'] ?? null;
            $this->warn('Forced recovery: the backup recorded for the interrupted update or restore replaces the current files and database. '
                .'Anything entered since '.($started ?? 'it started').' is lost.');
        }

        $result = $this->updateService->recover(null, $force);

        if ($result['success']) {
            $this->info($result['message']);

            return self::SUCCESS;
        }

        $this->error($result['message']);

        if (($result['error'] ?? null) === 'site_running') {
            $this->line('If the site works, run <fg=cyan>php artisan app:update --discard</> to forget the record.');
            $this->line('To restore the backup anyway, run <fg=cyan>php artisan app:update --recover --force</>.');
        }

        return $this->failureCode($result);
    }

    /**
     * Forget the record of an interrupted update or restore.
     */
    protected function discard(): int
    {
        $result = $this->updateService->discardInterrupted();

        if ($result['success']) {
            $this->info($result['message']);

            return self::SUCCESS;
        }

        $this->error($result['message']);

        return $this->failureCode($result);
    }

    /**
     * Run the update handed to the scheduler. Quiet when none is waiting.
     */
    protected function runRequested(): int
    {
        $result = $this->updateService->runRequestedUpdate(function ($message) {
            $this->line("  → {$message}");
        });

        if ($result === null) {
            return self::SUCCESS;
        }

        foreach ($result['warnings'] ?? [] as $warning) {
            $this->warn($warning);
        }

        if ($result['success']) {
            $this->info('✓ '.$result['message']);

            return self::SUCCESS;
        }

        $this->error('✗ '.$result['message']);

        return $this->failureCode($result);
    }

    /**
     * Perform the update
     */
    protected function performUpdate(): int
    {
        $this->info('Starting update process...');
        $this->newLine();

        // Looked up once: the release announced here is the one installed.
        $latestRelease = $this->updateService->getLatestRelease(fresh: true);

        if (! $latestRelease || empty($latestRelease['version'])) {
            $this->error('Could not fetch the latest release information from GitHub. Check that this server can reach api.github.com and try again.');

            return self::FAILURE;
        }

        if (! $this->updateService->isUpdateAvailable($latestRelease)) {
            $this->info('You are already running the latest version.');
            return self::SUCCESS;
        }

        $this->line("Updating from <fg=cyan>{$this->updateService->getCurrentVersion()}</> to <fg=cyan>{$latestRelease['version']}</>");
        $this->newLine();

        if ($this->input->isInteractive() && ! $this->confirm('Do you want to proceed with the update?', true)) {
            $this->info('Update cancelled.');
            return self::SUCCESS;
        }

        $this->newLine();
        $bypassSecret = $this->announceBypassSecret();

        // Perform update with progress callback
        $result = $this->updateService->update(null, function ($message) {
            $this->line("  → {$message}");
        }, $bypassSecret, $latestRelease);

        $this->newLine();

        foreach ($result['warnings'] ?? [] as $warning) {
            $this->warn($warning);
        }

        if ($result['success']) {
            $this->info('✓ ' . $result['message']);

            if (isset($result['backup_path'])) {
                $this->line("Backup saved to: <fg=cyan>{$result['backup_path']}</>");
            }

            $this->newLine();
            $this->line('<fg=yellow>Please restart any queue workers or background processes.</>');

            return self::SUCCESS;
        }

        $this->error('✗ ' . $result['message']);
        return $this->failureCode($result);
    }

    /**
     * The exit code for an unsuccessful result: REFUSED when the updater
     * would not start, FAILURE otherwise.
     *
     * @param  array<string, mixed>  $result
     */
    protected function failureCode(array $result): int
    {
        return in_array($result['error'] ?? null, self::REFUSALS, true) ? self::REFUSED : self::FAILURE;
    }

    /**
     * A new maintenance bypass secret, shown to the operator (never logged).
     */
    protected function announceBypassSecret(): string
    {
        $secret = UpdateService::newBypassSecret();
        $this->line('While the site is in maintenance mode, open <fg=cyan>'.url('/'.$secret).'</> in a browser to get past the maintenance page.');
        $this->newLine();

        return $secret;
    }

    /**
     * Format bytes to human readable format
     */
    protected function formatBytes(int $bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];

        for ($i = 0; $bytes > 1024 && $i < count($units) - 1; $i++) {
            $bytes /= 1024;
        }

        return round($bytes, $precision) . ' ' . $units[$i];
    }
}
