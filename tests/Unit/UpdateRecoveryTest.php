<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Update\BackupService;
use App\Services\Update\FileUpdateService;
use App\Services\Update\GitHubReleaseService;
use App\Services\Update\UpdateState;
use App\Services\UpdateService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Mockery;
use Tests\TestCase;
use ZipArchive;

/**
 * UpdateService::recover(), behind `php artisan app:update --recover` and the
 * Recover button: finishing off an update or restore whose process was
 * killed.
 */
final class UpdateRecoveryTest extends TestCase
{
    private string $root;

    private Mockery\MockInterface $files;

    private Mockery\MockInterface $backups;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = storage_path('framework/testing/update_recovery_'.uniqid());
        File::ensureDirectoryExists($this->root);

        $this->files = Mockery::mock(FileUpdateService::class);
        $this->files->shouldReceive('getTempPath')->andReturn($this->root.'/temp');
        $this->files->shouldReceive('unrestorablePaths')->andReturn([]);
        $this->files->shouldReceive('removeStagedCopies')->andReturn([])->byDefault();
        $this->backups = Mockery::mock(BackupService::class);

        // `up` really takes the site out of maintenance mode.
        Artisan::shouldReceive('call')->andReturnUsing(function (string $command) {
            if ($command === 'up') {
                app()->maintenanceMode()->deactivate();
            }

            return 0;
        })->byDefault();
    }

    protected function tearDown(): void
    {
        if (app()->isDownForMaintenance()) {
            app()->maintenanceMode()->deactivate();
        }
        File::deleteDirectory($this->root);
        Mockery::close();

        parent::tearDown();
    }

    private function state(): UpdateState
    {
        return new UpdateState($this->root.'/update-state.json', $this->root.'/temp/update.lock');
    }

    private function service(): UpdateService
    {
        return new UpdateService(Mockery::mock(GitHubReleaseService::class), $this->backups, $this->files, $this->state());
    }

    /** The killed process left the site down. */
    private function down(): void
    {
        app()->maintenanceMode()->activate(['secret' => null, 'retry' => null, 'status' => 503, 'template' => null, 'redirect' => null, 'refresh' => null, 'except' => []]);
    }

    private function backupZip(): string
    {
        $path = $this->root.'/backup_1.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('app/Foo.php', '<?php // foo');
        $zip->close();

        return $path;
    }

    public function test_nothing_to_recover(): void
    {
        $this->files->shouldReceive('replaceFiles')->never();

        $result = $this->service()->recover();

        $this->assertTrue($result['success']);
        $this->assertFalse($result['recovered']);
        $this->assertStringContainsString('Nothing to recover', $result['message']);
    }

    public function test_an_update_killed_after_changing_files_is_rolled_back_from_its_backup(): void
    {
        $backup = $this->backupZip();
        $this->state()->begin('update', 'migrate', $backup, '3.1.0', '3.1.1');
        $this->down();
        $this->files->shouldReceive('replaceFiles')->once();
        $this->backups->shouldReceive('restoreDatabase')->once()->andReturn('php-dump');

        $result = $this->service()->recover();

        $this->assertTrue($result['success'], $result['message']);
        $this->assertTrue($result['recovered']);
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertNull($this->state()->read());
    }

    public function test_an_interrupted_restore_is_run_again(): void
    {
        $backup = $this->backupZip();
        $this->state()->begin('restore', 'restore', $backup, '3.1.1', null);
        $this->down();
        $this->files->shouldReceive('replaceFiles')->once();
        $this->backups->shouldReceive('restoreDatabase')->once()->andReturn('php-dump');

        $this->assertTrue($this->service()->recover()['recovered']);
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertNull($this->state()->read());
    }

    public function test_recovery_restores_the_backup_while_keeping_the_maintenance_bypass(): void
    {
        // The admin reached the Recover button through the bypass link.
        $backup = $this->backupZip();
        $this->state()->begin('update', 'install', $backup, '3.1.0', '3.1.1');
        app()->maintenanceMode()->activate(['secret' => 'abc123', 'retry' => null, 'status' => 503, 'template' => null, 'redirect' => null, 'refresh' => null, 'except' => []]);
        Artisan::shouldReceive('call')->with('down')->never();
        Artisan::shouldReceive('call')->with('down', Mockery::any())->never();
        $this->files->shouldReceive('replaceFiles')->once()->andReturnUsing(function () {
            $this->assertSame('abc123', app()->maintenanceMode()->data()['secret']);
        });
        $this->backups->shouldReceive('restoreDatabase')->once()->andReturn('php-dump');

        $this->assertTrue($this->service()->recover()['recovered']);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function phasesWithNothingToRollBack(): iterable
    {
        yield 'killed entering maintenance' => ['maintenance', null];
        yield 'killed during the backup' => ['backup', null];
        yield 'killed after the update finished' => ['complete', '/backups/backup_1.zip'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('phasesWithNothingToRollBack')]
    public function test_when_no_files_were_changed_or_the_update_finished_the_site_is_only_brought_up(string $phase, ?string $backup): void
    {
        $this->state()->begin('update', $phase, $backup, '3.1.0', '3.1.1');
        $this->down();
        $this->files->shouldReceive('replaceFiles')->never();
        $this->backups->shouldReceive('restoreDatabase')->never();

        $result = $this->service()->recover();

        $this->assertTrue($result['success'], $result['message']);
        $this->assertTrue($result['recovered']);
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertNull($this->state()->read());
    }

    public function test_recovery_is_refused_while_the_update_is_still_running(): void
    {
        $this->state()->begin('update', 'migrate', $this->backupZip(), '3.1.0', '3.1.1');
        $this->files->shouldReceive('replaceFiles')->never();
        $running = $this->state();
        $this->assertTrue($running->acquireRunLock());

        try {
            $result = $this->service()->recover();
        } finally {
            $running->releaseRunLock();
        }

        $this->assertFalse($result['success']);
        $this->assertSame('update_in_progress', $result['error']);
        $this->assertNotNull($this->state()->read());
    }

    public function test_the_cache_lock_of_a_killed_update_does_not_block_recovery(): void
    {
        // The killed process took the cache lock and never released it; it
        // holds no run lock any more, so the cache lock is stale.
        $backup = $this->backupZip();
        $this->state()->begin('update', 'migrate', $backup, '3.1.0', '3.1.1');
        $this->down();
        $this->assertTrue(Cache::lock(UpdateService::LOCK, UpdateService::LOCK_SECONDS)->get());
        $this->files->shouldReceive('replaceFiles')->once();
        $this->backups->shouldReceive('restoreDatabase')->once()->andReturn('php-dump');

        $result = $this->service()->recover();

        $this->assertTrue($result['recovered'], $result['message']);
        // And it is released afterwards.
        $lock = Cache::lock(UpdateService::LOCK, 10);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_an_update_killed_before_it_recorded_anything_does_not_block_the_next_update(): void
    {
        // Killed during the download (a host request limit): no record, the
        // site never went down, and its cache lock is left for hours.
        $this->assertTrue(Cache::lock(UpdateService::LOCK, UpdateService::LOCK_SECONDS)->get());
        $this->files->shouldReceive('downloadRelease')->once()->andThrow(new \RuntimeException('download refused'));

        $result = $this->service()->update('https://github.com/Inventoros/Inventoros/releases/download/v9.9.9/x.zip');

        $this->assertNotSame('update_in_progress', $result['error'] ?? null, $result['message']);
        $this->assertStringContainsString('download refused', $result['message']);
        $lock = Cache::lock(UpdateService::LOCK, 10);
        $this->assertTrue($lock->get(), 'The update lock is released afterwards.');
        $lock->release();
    }

    public function test_an_update_still_refuses_while_another_holds_the_run_lock(): void
    {
        $this->assertTrue(Cache::lock(UpdateService::LOCK, UpdateService::LOCK_SECONDS)->get());
        $this->files->shouldReceive('downloadRelease')->never();
        $running = $this->state();
        $this->assertTrue($running->acquireRunLock());

        try {
            $result = $this->service()->update('https://github.com/Inventoros/Inventoros/releases/download/v9.9.9/x.zip');
        } finally {
            $running->releaseRunLock();
        }

        $this->assertSame('update_in_progress', $result['error']);
    }

    public function test_a_restore_is_not_blocked_by_the_cache_lock_of_a_killed_run(): void
    {
        $backup = $this->backupZip();
        $this->assertTrue(Cache::lock(UpdateService::LOCK, UpdateService::LOCK_SECONDS)->get());
        $this->files->shouldReceive('replaceFiles')->once();
        $this->backups->shouldReceive('restoreDatabase')->once()->andReturn('php-dump');

        $result = $this->service()->restoreFromBackup($backup);

        $this->assertTrue($result['success'], $result['message']);
    }

    public function test_a_restore_still_refuses_while_another_holds_the_run_lock(): void
    {
        $backup = $this->backupZip();
        $this->assertTrue(Cache::lock(UpdateService::LOCK, UpdateService::LOCK_SECONDS)->get());
        $this->files->shouldReceive('replaceFiles')->never();
        $running = $this->state();
        $this->assertTrue($running->acquireRunLock());

        try {
            $result = $this->service()->restoreFromBackup($backup);
        } finally {
            $running->releaseRunLock();
        }

        $this->assertSame('update_in_progress', $result['error']);
    }

    public function test_a_failed_recovery_keeps_the_record_and_the_site_down(): void
    {
        $this->state()->begin('update', 'migrate', $this->root.'/gone.zip', '3.1.0', '3.1.1');
        $this->down();
        $this->files->shouldReceive('replaceFiles')->never();
        Artisan::shouldReceive('call')->with('up')->never();
        Artisan::shouldReceive('call')->with('up', Mockery::any())->never();

        $result = $this->service()->recover();

        $this->assertFalse($result['success']);
        $this->assertFalse($result['recovered']);
        $this->assertStringContainsString('Backup file not found', $result['message']);
        $this->assertTrue(app()->isDownForMaintenance());
        $this->assertSame('migrate', $this->state()->read()['phase']);
    }

    public function test_an_interrupted_operation_is_reported_only_when_nothing_is_running(): void
    {
        $this->assertNull($this->service()->interruptedOperation());

        $this->state()->begin('update', 'migrate', $this->root.'/backups/backup_1.zip', '3.1.0', '3.1.1');
        $interrupted = $this->service()->interruptedOperation();
        $this->assertSame('update', $interrupted['operation']);
        $this->assertSame('migrate', $interrupted['phase']);
        $this->assertSame('3.1.0', $interrupted['from_version']);
        $this->assertSame('3.1.1', $interrupted['to_version']);
        $this->assertSame('backup_1.zip', $interrupted['backup_file']);
        $this->assertNotEmpty($interrupted['started_at']);
        $this->assertArrayNotHasKey('backup_path', $interrupted);

        $running = $this->state();
        $running->acquireRunLock();
        try {
            $this->assertNull($this->service()->interruptedOperation());
        } finally {
            $running->releaseRunLock();
        }
    }

    public function test_recovery_will_not_roll_back_a_site_that_is_running(): void
    {
        // Someone repaired the site by hand: putting back the pre-update
        // backup now would throw away everything entered since.
        $this->state()->begin('update', 'migrate', $this->backupZip(), '3.1.0', '3.1.1');
        $this->files->shouldReceive('replaceFiles')->never();
        $this->backups->shouldReceive('restoreDatabase')->never();

        $result = $this->service()->recover();

        $this->assertFalse($result['success']);
        $this->assertFalse($result['recovered']);
        $this->assertSame('site_running', $result['error']);
        $this->assertStringContainsString('database', $result['message']);
        $this->assertSame('migrate', $this->state()->read()['phase']);
    }

    public function test_forced_recovery_rolls_back_a_running_site(): void
    {
        $this->state()->begin('update', 'migrate', $this->backupZip(), '3.1.0', '3.1.1');
        $this->files->shouldReceive('replaceFiles')->once();
        $this->backups->shouldReceive('restoreDatabase')->once()->andReturn('php-dump');

        $result = $this->service()->recover(null, true);

        $this->assertTrue($result['recovered'], $result['message']);
        $this->assertNull($this->state()->read());
    }

    public function test_a_record_can_be_discarded_without_restoring_anything(): void
    {
        $this->state()->begin('update', 'migrate', $this->backupZip(), '3.1.0', '3.1.1');
        $this->files->shouldReceive('replaceFiles')->never();

        $result = $this->service()->discardInterrupted();

        $this->assertTrue($result['success'], $result['message']);
        $this->assertNull($this->state()->read());
    }

    public function test_an_unreadable_record_can_be_discarded(): void
    {
        File::put($this->root.'/update-state.json', '{not json');
        $this->assertTrue($this->service()->interruptedOperation()['corrupt']);

        $this->assertTrue($this->service()->discardInterrupted()['success']);
        $this->assertNull($this->state()->read());
    }

    public function test_discarding_is_refused_while_the_update_is_still_running(): void
    {
        $this->state()->begin('update', 'migrate', $this->backupZip(), '3.1.0', '3.1.1');
        $running = $this->state();
        $running->acquireRunLock();

        try {
            $result = $this->service()->discardInterrupted();
        } finally {
            $running->releaseRunLock();
        }

        $this->assertFalse($result['success']);
        $this->assertSame('update_in_progress', $result['error']);
        $this->assertNotNull($this->state()->read());
    }

    public function test_a_record_that_cannot_be_removed_is_reported(): void
    {
        $state = new class($this->root.'/update-state.json', $this->root.'/temp/update.lock') extends UpdateState
        {
            public function clear(): bool
            {
                return false;
            }
        };
        $state->begin('update', 'complete', null, '3.1.0', '3.1.1');
        $this->down();
        $service = new UpdateService(Mockery::mock(GitHubReleaseService::class), $this->backups, $this->files, $state);

        $recovered = $service->recover();
        $this->assertFalse($recovered['success']);
        $this->assertStringContainsString('update-state.json', $recovered['message']);

        $discarded = $service->discardInterrupted();
        $this->assertFalse($discarded['success']);
        $this->assertStringContainsString('update-state.json', $discarded['message']);
    }

    public function test_a_record_cleared_while_recovery_waited_for_the_locks_is_left_alone(): void
    {
        // The update finished (and removed its record) between recover()
        // first looking and getting the locks.
        $state = new class($this->root.'/update-state.json', $this->root.'/temp/update.lock') extends UpdateState
        {
            public function acquireRunLock(): bool
            {
                @unlink($this->path());

                return parent::acquireRunLock();
            }
        };
        $state->begin('update', 'migrate', $this->backupZip(), '3.1.0', '3.1.1');
        $this->down();
        $this->files->shouldReceive('replaceFiles')->never();

        $result = (new UpdateService(Mockery::mock(GitHubReleaseService::class), $this->backups, $this->files, $state))->recover();

        $this->assertTrue($result['success']);
        $this->assertFalse($result['recovered']);
    }

    public function test_recovery_first_clears_staged_copies_left_by_a_killed_swap(): void
    {
        $this->state()->begin('update', 'migrate', $this->backupZip(), '3.1.0', '3.1.1');
        $this->down();
        $this->files->shouldReceive('removeStagedCopies')->once()->andReturn(['vendor.incoming-0a1b2c3d']);
        $this->files->shouldReceive('replaceFiles')->once();
        $this->backups->shouldReceive('restoreDatabase')->once()->andReturn('php-dump');

        $this->assertTrue($this->service()->recover()['recovered']);
    }

    public function test_the_page_learns_whether_the_site_is_running_and_whether_a_restore_is_needed(): void
    {
        $this->state()->begin('update', 'migrate', $this->root.'/backup_1.zip', '3.1.0', '3.1.1');
        $running = $this->service()->interruptedOperation();
        $this->assertTrue($running['site_running']);
        $this->assertTrue($running['needs_restore']);
        $this->assertFalse($running['corrupt']);

        $this->down();
        $this->assertFalse($this->service()->interruptedOperation()['site_running']);

        $this->state()->advance('complete');
        $this->assertFalse($this->service()->interruptedOperation()['needs_restore']);
    }

    public function test_the_backup_a_recovery_needs_is_recognised(): void
    {
        $this->assertFalse($this->service()->isRecordedBackup($this->root.'/backup_1.zip'));

        $this->state()->begin('update', 'migrate', $this->root.'/backup_1.zip', '3.1.0', '3.1.1');

        $this->assertTrue($this->service()->isRecordedBackup($this->root.'/backup_1.zip'));
        $this->assertFalse($this->service()->isRecordedBackup($this->root.'/backup_2.zip'));
    }
}
