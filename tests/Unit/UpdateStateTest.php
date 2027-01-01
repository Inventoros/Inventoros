<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Update\BackupService;
use App\Services\Update\FileUpdateService;
use App\Services\Update\GitHubReleaseService;
use App\Services\Update\UpdateState;
use App\Services\UpdateService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Mockery;
use Tests\TestCase;
use ZipArchive;

/**
 * The durable record of a running update or restore
 * (storage/app/update-state.json), which `app:update --recover` reads after
 * the process was killed.
 */
final class UpdateStateTest extends TestCase
{
    private const URL = 'https://github.com/Inventoros/Inventoros/releases/download/v9.9.9/x.zip';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = storage_path('framework/testing/update_state_'.uniqid());
        File::ensureDirectoryExists($this->root);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        Mockery::close();

        parent::tearDown();
    }

    private function state(): UpdateState
    {
        return new UpdateState($this->root.'/update-state.json', $this->root.'/temp/update.lock');
    }

    /** @return array<string, mixed>|null */
    private function recorded(): ?array
    {
        $path = $this->root.'/update-state.json';

        return is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    }

    /**
     * @return array{0: Mockery\MockInterface, 1: Mockery\MockInterface, 2: Mockery\MockInterface}
     */
    private function mocks(): array
    {
        $github = Mockery::mock(GitHubReleaseService::class);
        $backups = Mockery::mock(BackupService::class);
        $files = Mockery::mock(FileUpdateService::class);
        $backups->shouldReceive('lastDatabaseBackupMethod')->andReturn('php-dump');
        $files->shouldReceive('downloadRelease')->andReturn('/tmp/update.zip');
        $files->shouldReceive('verifyArchiveSignature');
        $files->shouldReceive('extractZip')->andReturn('/tmp/extracted');
        $files->shouldReceive('validateRelease')->andReturn(['version' => '9.9.9']);
        $files->shouldReceive('cleanup');

        return [$github, $backups, $files];
    }

    public function test_the_state_follows_an_update_through_its_phases_and_is_removed_on_success(): void
    {
        $seen = [];
        Artisan::shouldReceive('call')->andReturnUsing(function (string $command) use (&$seen) {
            $seen[$command] = $this->recorded();

            return 0;
        });
        [$github, $backups, $files] = $this->mocks();
        $backups->shouldReceive('createBackup')->once()->andReturnUsing(function () use (&$seen) {
            $seen['backup'] = $this->recorded();

            return '/backups/backup_1.zip';
        });
        $files->shouldReceive('installRelease')->once()->andReturnUsing(function () use (&$seen) {
            $seen['install'] = $this->recorded();
        });
        $files->shouldReceive('writeVersion')->once();

        $service = new UpdateService($github, $backups, $files, $this->state());
        $this->assertTrue($service->update(self::URL)['success']);

        // Written before maintenance mode starts.
        $this->assertSame('update', $seen['down']['operation']);
        $this->assertSame('maintenance', $seen['down']['phase']);
        $this->assertNull($seen['down']['backup_path']);
        $this->assertSame($service->getCurrentVersion(), $seen['down']['from_version']);
        $this->assertSame('9.9.9', $seen['down']['to_version']);
        $this->assertNotEmpty($seen['down']['started_at']);
        $this->assertSame('backup', $seen['backup']['phase']);
        $this->assertNull($seen['backup']['backup_path']);
        $this->assertSame('install', $seen['install']['phase']);
        $this->assertSame('/backups/backup_1.zip', $seen['install']['backup_path']);
        $this->assertSame('migrate', $seen['migrate']['phase']);
        $this->assertSame('optimize', $seen['optimize']['phase']);
        $this->assertSame($seen['down']['started_at'], $seen['optimize']['started_at']);
        // Taken out of maintenance first, then forgotten.
        $this->assertSame('complete', $seen['up']['phase']);

        $this->assertNull($this->recorded());
        $this->assertSame([], glob($this->root.'/update-state.json*'), 'No temporary state file may be left behind.');
    }

    public function test_the_state_is_removed_after_a_successful_rollback(): void
    {
        Artisan::shouldReceive('call')->andReturn(0);
        [$github, $backups, $files] = $this->mocks();
        $backups->shouldReceive('createBackup')->andReturn('/backups/backup_1.zip');
        $files->shouldReceive('installRelease')->andThrow(new \RuntimeException('disk full'));

        $seen = null;
        $service = Mockery::mock(UpdateService::class, [$github, $backups, $files, $this->state()])->makePartial();
        $service->shouldReceive('restoreFromBackup')->once()->andReturnUsing(function () use (&$seen) {
            $seen = $this->recorded();

            return ['success' => true, 'message' => 'Backup restored successfully'];
        });

        $this->assertFalse($service->update(self::URL)['success']);
        $this->assertSame('rollback', $seen['phase']);
        $this->assertNull($this->recorded());
    }

    public function test_the_state_is_kept_when_the_rollback_fails_too(): void
    {
        Artisan::shouldReceive('call')->andReturn(0);
        [$github, $backups, $files] = $this->mocks();
        $backups->shouldReceive('createBackup')->andReturn('/backups/backup_1.zip');
        $files->shouldReceive('installRelease')->andThrow(new \RuntimeException('disk full'));

        $service = Mockery::mock(UpdateService::class, [$github, $backups, $files, $this->state()])->makePartial();
        $service->shouldReceive('restoreFromBackup')->once()->andReturn(['success' => false, 'message' => 'database restore failed']);

        $this->assertFalse($service->update(self::URL)['success']);
        $this->assertSame('rollback', $this->recorded()['phase']);
        $this->assertSame('/backups/backup_1.zip', $this->recorded()['backup_path']);
    }

    public function test_an_update_refused_before_maintenance_records_nothing(): void
    {
        Artisan::shouldReceive('call')->never();
        $github = Mockery::mock(GitHubReleaseService::class);
        $files = Mockery::mock(FileUpdateService::class);
        $files->shouldReceive('downloadRelease')->andReturn('/tmp/update.zip');
        $files->shouldReceive('verifyArchiveSignature');
        $files->shouldReceive('extractZip')->andReturn('/tmp/extracted');
        $files->shouldReceive('validateRelease')->andThrow(new \RuntimeException('bad package'));
        $files->shouldReceive('cleanup');

        $service = new UpdateService($github, Mockery::mock(BackupService::class), $files, $this->state());

        $this->assertFalse($service->update(self::URL)['success']);
        $this->assertNull($this->recorded());
    }

    public function test_an_update_is_refused_while_an_interrupted_one_is_recorded(): void
    {
        Artisan::shouldReceive('call')->never();
        $this->state()->begin('update', 'install', '/backups/backup_0.zip', '3.0.0', '3.1.0');
        $before = $this->recorded();
        [$github, $backups, $files] = $this->mocks();
        $files->shouldReceive('downloadRelease')->never();

        $result = (new UpdateService($github, $backups, $files, $this->state()))->update(self::URL);

        $this->assertFalse($result['success']);
        $this->assertSame('interrupted_update_pending', $result['error']);
        $this->assertStringContainsString('--recover', $result['message']);
        $this->assertSame($before, $this->recorded());
    }

    public function test_an_update_is_refused_while_another_process_runs_one(): void
    {
        // Even when the cache lock is gone (a file cache store cleared by
        // optimize:clear), the run lock on disk still says one is running.
        Artisan::shouldReceive('call')->never();
        $running = $this->state();
        $this->assertTrue($running->acquireRunLock());

        try {
            [$github, $backups, $files] = $this->mocks();
            $files->shouldReceive('downloadRelease')->never();

            $result = (new UpdateService($github, $backups, $files, $this->state()))->update(self::URL);
        } finally {
            $running->releaseRunLock();
        }

        $this->assertSame('update_in_progress', $result['error']);
    }

    public function test_the_run_lock_is_released_when_the_update_ends(): void
    {
        Artisan::shouldReceive('call')->andReturn(0);
        [$github, $backups, $files] = $this->mocks();
        $backups->shouldReceive('createBackup')->andReturn('/backups/backup_1.zip');
        $files->shouldReceive('installRelease');
        $files->shouldReceive('writeVersion');

        $this->assertTrue((new UpdateService($github, $backups, $files, $this->state()))->update(self::URL)['success']);

        $this->assertFalse($this->state()->isRunning());
    }

    public function test_a_restore_records_itself_and_forgets_itself_when_done(): void
    {
        $seen = null;
        Artisan::shouldReceive('call')->andReturn(0);
        $files = $this->restoreFiles();
        $files->shouldReceive('replaceFiles')->once()->andReturnUsing(function () use (&$seen) {
            $seen = $this->recorded();
        });
        $backups = Mockery::mock(BackupService::class);
        $backups->shouldReceive('restoreDatabase')->andReturn('php-dump');
        $backup = $this->backupZip();

        $result = (new UpdateService(Mockery::mock(GitHubReleaseService::class), $backups, $files, $this->state()))->restoreFromBackup($backup);

        $this->assertTrue($result['success']);
        $this->assertSame('restore', $seen['operation']);
        $this->assertSame('restore', $seen['phase']);
        $this->assertSame($backup, $seen['backup_path']);
        $this->assertNull($this->recorded());
    }

    public function test_a_restore_that_fails_halfway_stays_recorded(): void
    {
        Artisan::shouldReceive('call')->andReturn(0);
        $files = $this->restoreFiles();
        $files->shouldReceive('replaceFiles')->once()->andThrow(new \RuntimeException('disk full'));
        $backup = $this->backupZip();

        $result = (new UpdateService(Mockery::mock(GitHubReleaseService::class), Mockery::mock(BackupService::class), $files, $this->state()))->restoreFromBackup($backup);

        $this->assertFalse($result['success']);
        $this->assertSame('restore', $this->recorded()['operation']);
        $this->assertSame($backup, $this->recorded()['backup_path']);
    }

    public function test_a_restore_that_fails_before_changing_anything_keeps_an_earlier_interrupted_record(): void
    {
        Artisan::shouldReceive('call')->andReturn(0);
        $this->state()->begin('update', 'migrate', '/backups/backup_0.zip', '3.0.0', '3.1.0');
        $before = $this->recorded();
        $files = $this->restoreFiles();
        $files->shouldReceive('replaceFiles')->never();
        $broken = $this->root.'/broken.zip';
        File::put($broken, 'not a zip');

        $result = (new UpdateService(Mockery::mock(GitHubReleaseService::class), Mockery::mock(BackupService::class), $files, $this->state()))->restoreFromBackup($broken);

        $this->assertFalse($result['success']);
        $this->assertSame($before, $this->recorded());
    }

    public function test_an_update_records_its_result_and_its_progress_lines(): void
    {
        Artisan::shouldReceive('call')->andReturn(0);
        [$github, $backups, $files] = $this->mocks();
        $backups->shouldReceive('createBackup')->andReturn('/backups/backup_1.zip');
        $files->shouldReceive('installRelease');
        $files->shouldReceive('writeVersion');
        // Lines of an earlier run are dropped when this one begins.
        $this->state()->appendProgress('An earlier run');
        $this->freezeSecond();

        $service = new UpdateService($github, $backups, $files, $this->state());
        $this->assertTrue($service->update(self::URL)['success']);

        $messages = array_column($this->state()->progress(), 'message');
        $this->assertSame('Starting update process...', $messages[0]);
        $this->assertContains('Update completed successfully!', $messages);
        $this->assertNotContains('An earlier run', $messages);
        $this->assertSame(now()->toIso8601String(), $this->state()->progress()[0]['at']);

        $result = $this->state()->lastResult();
        $this->assertSame('update', $result['operation']);
        $this->assertTrue($result['success']);
        $this->assertSame('Update completed successfully', $result['message']);
        $this->assertSame($service->getCurrentVersion(), $result['from_version']);
        $this->assertSame('9.9.9', $result['to_version']);
        $this->assertSame(now()->toIso8601String(), $result['started_at']);
        $this->assertSame(now()->toIso8601String(), $result['finished_at']);
        $this->assertSame([$this->root.'/update-result.json'], glob($this->root.'/update-result.json*'));
    }

    public function test_a_failed_update_records_a_failed_result(): void
    {
        $files = Mockery::mock(FileUpdateService::class);
        $files->shouldReceive('downloadRelease')->andThrow(new \RuntimeException('download failed'));
        $files->shouldReceive('cleanup');

        (new UpdateService(Mockery::mock(GitHubReleaseService::class), Mockery::mock(BackupService::class), $files, $this->state()))->update(self::URL);

        $result = $this->state()->lastResult();
        $this->assertFalse($result['success']);
        $this->assertSame('Update failed: download failed', $result['message']);
        $this->assertSame('download failed', $result['error']);
    }

    public function test_an_update_refused_because_another_runs_leaves_that_runs_result_alone(): void
    {
        $this->state()->recordResult('restore', ['success' => true, 'message' => 'Backup restored successfully'], '2026-12-30T10:00:00+00:00', '3.2.7', null);
        $running = $this->state();
        $this->assertTrue($running->acquireRunLock());

        try {
            [$github, $backups, $files] = $this->mocks();
            $result = (new UpdateService($github, $backups, $files, $this->state()))->update(self::URL);
        } finally {
            $running->releaseRunLock();
        }

        $this->assertSame('update_in_progress', $result['error']);
        $this->assertSame('restore', $this->state()->lastResult()['operation']);
    }

    public function test_a_restore_and_a_recovery_record_their_results(): void
    {
        Artisan::shouldReceive('call')->andReturn(0);
        $files = $this->restoreFiles();
        $files->shouldReceive('replaceFiles')->once();
        $backups = Mockery::mock(BackupService::class);
        $backups->shouldReceive('restoreDatabase')->andReturn('php-dump');
        $service = new UpdateService(Mockery::mock(GitHubReleaseService::class), $backups, $files, $this->state());

        $this->assertTrue($service->restoreFromBackup($this->backupZip())['success']);
        $this->assertSame('restore', $this->state()->lastResult()['operation']);
        $this->assertTrue($this->state()->lastResult()['success']);

        $this->state()->begin('update', 'maintenance', null, '3.0.0', '3.1.0');
        $this->assertTrue($service->recover()['success']);
        $this->assertSame('recover', $this->state()->lastResult()['operation']);
        $this->assertTrue($this->state()->lastResult()['success']);
    }

    public function test_progress_keeps_the_last_fifty_lines_on_one_line_each(): void
    {
        $state = $this->state();
        $state->startProgress();
        for ($i = 1; $i <= 60; $i++) {
            $state->appendProgress("Line {$i}");
        }
        $state->appendProgress("Two\nlines");

        $messages = array_column($state->progress(), 'message');
        $this->assertCount(50, $messages);
        $this->assertSame('Line 12', $messages[0]);
        $this->assertSame('Two lines', $messages[49]);

        $state->startProgress();
        $this->assertSame([], $state->progress());
    }

    public function test_the_state_file_is_replaced_whole_never_written_in_place(): void
    {
        $state = $this->state();
        $state->begin('update', 'maintenance', null, '3.1.0', '3.1.1');
        $inode = fileinode($this->root.'/update-state.json');
        $state->advance('install', ['backup_path' => '/backups/b.zip']);

        $this->assertSame('install', $this->recorded()['phase']);
        $this->assertSame('/backups/b.zip', $this->recorded()['backup_path']);
        $this->assertSame([$this->root.'/update-state.json'], glob($this->root.'/update-state.json*'));
        if ($inode !== 0) {
            $this->assertNotSame($inode, fileinode($this->root.'/update-state.json'), 'The state must be written to a new file and renamed over the old one.');
        }
    }

    /**
     * An UpdateState whose flock() always fails, either because another
     * process holds the lock (would block) or because the filesystem does
     * not support locking at all.
     */
    private function stateWhoseFlockFails(bool $wouldBlock): UpdateState
    {
        return new class($this->root.'/update-state.json', $this->root.'/temp/update.lock', $wouldBlock) extends UpdateState
        {
            public function __construct(string $path, string $lockPath, private bool $held)
            {
                parent::__construct($path, $lockPath);
            }

            protected function lockFile($handle, int $operation, ?int &$wouldBlock = null): bool
            {
                if ($operation === LOCK_UN) {
                    return true;
                }
                $wouldBlock = $this->held ? 1 : 0;

                return false;
            }
        };
    }

    public function test_only_a_lock_that_would_block_counts_as_running(): void
    {
        $held = $this->stateWhoseFlockFails(wouldBlock: true);

        $this->assertFalse($held->acquireRunLock());
        $this->assertTrue($held->isRunning());
    }

    public function test_the_run_lock_is_free_only_where_it_can_be_taken(): void
    {
        $state = new UpdateState($this->root.'/update-state.json', $this->root.'/temp/update.lock');
        $this->assertTrue($state->runLockIsFree());

        $runner = new UpdateState($this->root.'/update-state.json', $this->root.'/temp/update.lock');
        $this->assertTrue($runner->acquireRunLock());
        $this->assertFalse($state->runLockIsFree());
        $this->assertFalse($runner->runLockIsFree());
        $runner->releaseRunLock();
        $this->assertTrue($state->runLockIsFree());

        // Without flock() a live run and a dead one look the same: never free.
        $this->assertFalse($this->stateWhoseFlockFails(wouldBlock: false)->runLockIsFree());
        $this->assertFalse($this->stateWhoseFlockFails(wouldBlock: true)->runLockIsFree());
    }

    public function test_a_filesystem_without_flock_support_does_not_block_updates_or_restores(): void
    {
        $state = $this->stateWhoseFlockFails(wouldBlock: false);
        $this->assertTrue($state->acquireRunLock());
        $this->assertFalse($state->holdsRunLock());
        $this->assertFalse($state->isRunning());
        $state->releaseRunLock();

        Artisan::shouldReceive('call')->andReturn(0);
        [$github, $backups, $files] = $this->mocks();
        $backups->shouldReceive('createBackup')->andReturn('/backups/backup_1.zip');
        $backups->shouldReceive('restoreDatabase')->andReturn('php-dump');
        $files->shouldReceive('installRelease')->once();
        $files->shouldReceive('writeVersion')->once();
        $files->shouldReceive('getTempPath')->andReturn($this->root.'/temp');
        $files->shouldReceive('unrestorablePaths')->andReturn([]);
        $files->shouldReceive('replaceFiles')->once();
        $service = new UpdateService($github, $backups, $files, $this->stateWhoseFlockFails(wouldBlock: false));

        $this->assertTrue($service->update(self::URL)['success']);
        $this->assertTrue($service->restoreFromBackup($this->backupZip())['success']);
    }

    public function test_without_flock_support_a_held_cache_lock_still_blocks_discarding(): void
    {
        $this->state()->begin('update', 'migrate', '/backups/backup_0.zip', '3.0.0', '3.1.0');
        $running = \Illuminate\Support\Facades\Cache::lock(UpdateService::LOCK, 900);
        $running->get();
        [$github, $backups, $files] = $this->mocks();

        try {
            $result = (new UpdateService($github, $backups, $files, $this->stateWhoseFlockFails(wouldBlock: false)))->discardInterrupted();
        } finally {
            $running->release();
        }

        $this->assertFalse($result['success']);
        $this->assertSame('update_in_progress', $result['error']);
        $this->assertNotNull($this->recorded());
    }

    public function test_a_restore_that_replaced_an_interrupted_record_brings_the_site_up(): void
    {
        // A killed update left the site down; the admin restores a backup
        // through the bypass link instead of using Recover.
        $this->state()->begin('update', 'migrate', '/backups/backup_0.zip', '3.0.0', '3.1.0');
        app()->maintenanceMode()->activate(['secret' => 'abc', 'retry' => null, 'status' => 503, 'template' => null, 'redirect' => null, 'refresh' => null, 'except' => []]);
        Artisan::shouldReceive('call')->andReturnUsing(function (string $command) {
            if ($command === 'up') {
                app()->maintenanceMode()->deactivate();
            }

            return 0;
        });
        $files = $this->restoreFiles();
        $files->shouldReceive('replaceFiles')->once();
        $backups = Mockery::mock(BackupService::class);
        $backups->shouldReceive('restoreDatabase')->andReturn('php-dump');

        try {
            $result = (new UpdateService(Mockery::mock(GitHubReleaseService::class), $backups, $files, $this->state()))->restoreFromBackup($this->backupZip());

            $this->assertTrue($result['success'], $result['message']);
            $this->assertFalse(app()->isDownForMaintenance());
            $this->assertNull($this->recorded());
        } finally {
            if (app()->isDownForMaintenance()) {
                app()->maintenanceMode()->deactivate();
            }
        }
    }

    public function test_when_that_restore_cannot_bring_the_site_up_a_recovery_can_finish_it(): void
    {
        $this->state()->begin('update', 'migrate', '/backups/backup_0.zip', '3.0.0', '3.1.0');
        app()->maintenanceMode()->activate(['secret' => 'abc', 'retry' => null, 'status' => 503, 'template' => null, 'redirect' => null, 'refresh' => null, 'except' => []]);
        Artisan::shouldReceive('call')->andReturnUsing(function (string $command) {
            if ($command === 'up') {
                throw new \RuntimeException('up boom');
            }

            return 0;
        });
        $files = $this->restoreFiles();
        $files->shouldReceive('replaceFiles')->once();
        $backups = Mockery::mock(BackupService::class);
        $backups->shouldReceive('restoreDatabase')->andReturn('php-dump');

        try {
            $result = (new UpdateService(Mockery::mock(GitHubReleaseService::class), $backups, $files, $this->state()))->restoreFromBackup($this->backupZip());
        } finally {
            app()->maintenanceMode()->deactivate();
        }

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('maintenance mode', $result['message']);
        // Phase complete: Recover only has to bring the site up.
        $this->assertSame('complete', $this->recorded()['phase']);
    }

    public function test_an_update_and_a_restore_first_clear_staged_copies_left_by_a_killed_swap(): void
    {
        Artisan::shouldReceive('call')->andReturn(0);
        [$github, $backups, $files] = $this->mocks();
        $backups->shouldReceive('createBackup')->andReturn('/backups/backup_1.zip');
        $backups->shouldReceive('restoreDatabase')->andReturn('php-dump');
        $files->shouldReceive('installRelease');
        $files->shouldReceive('writeVersion');
        $files->shouldReceive('getTempPath')->andReturn($this->root.'/temp');
        $files->shouldReceive('unrestorablePaths')->andReturn([]);
        $files->shouldReceive('replaceFiles');
        $files->shouldReceive('removeStagedCopies')->twice()->andReturn([]);
        $service = new UpdateService($github, $backups, $files, $this->state());

        $this->assertTrue($service->update(self::URL)['success']);
        $this->assertTrue($service->restoreFromBackup($this->backupZip())['success']);
    }

    private function restoreFiles(): Mockery\MockInterface
    {
        $files = Mockery::mock(FileUpdateService::class);
        $files->shouldReceive('getTempPath')->andReturn($this->root.'/temp');
        $files->shouldReceive('unrestorablePaths')->andReturn([]);

        return $files;
    }

    private function backupZip(): string
    {
        $path = $this->root.'/backup_'.uniqid().'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('app/Foo.php', '<?php // foo');
        $zip->close();

        return $path;
    }
}
