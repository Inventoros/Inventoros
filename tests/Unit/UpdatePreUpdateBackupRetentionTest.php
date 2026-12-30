<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Update\BackupService;
use App\Services\Update\FileUpdateService;
use App\Services\Update\GitHubReleaseService;
use App\Services\UpdateService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Mockery;
use Tests\TestCase;

/**
 * Every update takes a backup. Once an update has succeeded, only the
 * newest update.keep_pre_update_backups of them are kept; backups made by
 * hand stay until an administrator deletes them.
 */
final class UpdatePreUpdateBackupRetentionTest extends TestCase
{
    private string $root;

    private string $backupDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = storage_path('app/testing/retention_'.uniqid());
        $this->backupDir = $this->root.'/backups';
        File::ensureDirectoryExists($this->backupDir);
        File::ensureDirectoryExists($this->root.'/base/app');
        File::put($this->root.'/base/app/Foo.php', '<?php // foo');

        $time = time() - 3600;
        foreach ([
            'backup_pre-update_2026-01-01_000000.zip',
            'backup_2026-01-02_000000.zip',
            'backup_pre-update_2026-01-03_000000.zip',
            'backup_pre-update_2026-01-04_000000.zip',
            'backup_pre-update_2026-01-05_000000.zip',
            'backup_pre-update_2026-01-06_000000.zip',
            'backup_2026-01-07_000000.zip',
        ] as $name) {
            File::put($this->backupDir.'/'.$name, 'zip');
            touch($this->backupDir.'/'.$name, $time += 60);
        }

        Artisan::shouldReceive('call')->andReturn(0);
    }

    protected function tearDown(): void
    {
        File::delete(config('update.state_file'));
        File::deleteDirectory(storage_path('app/testing'));
        Mockery::close();

        parent::tearDown();
    }

    private function backups(): BackupService
    {
        return new class($this->backupDir, $this->root.'/base') extends BackupService
        {
            public function __construct(string $backupPath, private string $fakeBase)
            {
                parent::__construct($backupPath);
            }

            protected function basePath(): string
            {
                return $this->fakeBase;
            }

            protected function publicPath(): string
            {
                return $this->fakeBase.'/public';
            }

            protected function itemsToBackup(): array
            {
                return ['app'];
            }

            protected function backupDatabase(string $outputBase): ?array
            {
                File::put($outputBase.'.sql', '-- fake dump');

                return ['driver' => 'sqlite', 'method' => 'php-dump', 'path' => $outputBase.'.sql', 'file' => 'database.sql'];
            }
        };
    }

    private function files(bool $installFails = false): FileUpdateService
    {
        $files = Mockery::mock(FileUpdateService::class);
        $files->shouldReceive('downloadRelease')->andReturn($this->root.'/update.zip');
        $files->shouldReceive('verifyArchiveSignature');
        $files->shouldReceive('extractZip')->andReturn($this->root.'/extracted');
        $files->shouldReceive('validateRelease')->andReturn(['version' => '9.9.9']);
        $install = $files->shouldReceive('installRelease');
        if ($installFails) {
            $install->andThrow(new \RuntimeException('disk full'));
        }
        $files->shouldReceive('writeVersion');
        $files->shouldReceive('cleanup');
        $files->shouldReceive('basePath')->andReturn($this->root.'/base');

        return $files;
    }

    /**
     * @return list<string>
     */
    private function remaining(): array
    {
        $names = array_map('basename', File::glob($this->backupDir.'/*.zip'));
        sort($names);

        return $names;
    }

    public function test_a_successful_update_keeps_the_three_newest_pre_update_backups_and_every_manual_one(): void
    {
        $result = (new UpdateService(Mockery::mock(GitHubReleaseService::class), $this->backups(), $this->files()))
            ->update('https://github.com/Inventoros/Inventoros/releases/download/v9.9.9/x.zip');

        $this->assertTrue($result['success'], $result['message']);
        $remaining = $this->remaining();
        $preUpdate = array_values(array_filter($remaining, fn (string $name) => str_starts_with($name, 'backup_pre-update_')));

        $this->assertCount(3, $preUpdate);
        $this->assertContains(basename($result['backup_path']), $preUpdate);
        $this->assertContains('backup_pre-update_2026-01-06_000000.zip', $preUpdate);
        $this->assertContains('backup_pre-update_2026-01-05_000000.zip', $preUpdate);
        $this->assertContains('backup_2026-01-02_000000.zip', $remaining);
        $this->assertContains('backup_2026-01-07_000000.zip', $remaining);
        $this->assertCount(5, $remaining);
    }

    public function test_the_number_kept_is_configurable(): void
    {
        config(['update.keep_pre_update_backups' => 5]);

        (new UpdateService(Mockery::mock(GitHubReleaseService::class), $this->backups(), $this->files()))
            ->update('https://github.com/Inventoros/Inventoros/releases/download/v9.9.9/x.zip');

        $this->assertCount(7, $this->remaining());
        $this->assertNotContains('backup_pre-update_2026-01-01_000000.zip', $this->remaining());
    }

    public function test_nothing_is_pruned_after_a_failed_update(): void
    {
        $files = $this->files(installFails: true);
        $backups = $this->backups();

        $service = Mockery::mock(UpdateService::class, [Mockery::mock(GitHubReleaseService::class), $backups, $files])
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('restoreFromBackup')->andReturn(['success' => true, 'message' => 'ok']);

        $result = $service->update('https://github.com/Inventoros/Inventoros/releases/download/v9.9.9/x.zip');

        $this->assertFalse($result['success']);
        $this->assertCount(8, $this->remaining());
    }
}
