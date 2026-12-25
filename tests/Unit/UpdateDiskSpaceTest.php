<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Update\BackupService;
use App\Services\Update\DiskSpace;
use App\Services\Update\FileUpdateService;
use App\Services\Update\GitHubReleaseService;
use App\Services\UpdateService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Mockery;
use Tests\TestCase;

final class UpdateDiskSpaceTest extends TestCase
{
    private const MB = 1024 * 1024;

    private const URL = 'https://github.com/Inventoros/Inventoros/releases/download/v9.9.9/x.zip';

    private string $root;

    /** @var array<string, int|null> */
    private array $free = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = storage_path('framework/testing/disk_space_'.uniqid());
        config(['update.free_space_factor' => 2.5]);

        $free = &$this->free;
        $this->app->instance(DiskSpace::class, new class($free) extends DiskSpace
        {
            /** @param  array<string, int|null>  $free */
            public function __construct(private array &$free) {}

            public function free(string $path): ?int
            {
                return array_key_exists($path, $this->free) ? $this->free[$path] : ($this->free['*'] ?? null);
            }
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        Mockery::close();

        parent::tearDown();
    }

    /**
     * An update whose package holds 300 MB (largest replaced directory
     * 100 MB) on an install whose backup covers 1000 MB: about 3.5 GB needed.
     *
     * @return array{0: UpdateService, 1: Mockery\MockInterface, 2: Mockery\MockInterface}
     */
    private function updater(): array
    {
        $github = Mockery::mock(GitHubReleaseService::class);
        $backups = Mockery::mock(BackupService::class);
        $files = Mockery::mock(FileUpdateService::class);

        $files->shouldReceive('downloadRelease')->once()->andReturn($this->root.'/missing.zip');
        $files->shouldReceive('verifyArchiveSignature')->once();
        $files->shouldReceive('extractZip')->once()->andReturn('/tmp/extracted');
        $files->shouldReceive('validateRelease')->once()->andReturn(['version' => '9.9.9']);
        $files->shouldReceive('packageSize')->with('/tmp/extracted')->andReturn(['bytes' => 300 * self::MB, 'largest' => 100 * self::MB]);
        $files->shouldReceive('getTempPath')->andReturn('/disk/temp');
        $files->shouldReceive('basePath')->andReturn('/disk/app');
        $files->shouldReceive('publicPath')->andReturn('/disk/web');
        $files->shouldReceive('cleanup')->once();
        $backups->shouldReceive('estimatedSize')->andReturn(1000 * self::MB);
        $backups->shouldReceive('getBackupPath')->andReturn('/disk/backups');

        return [new UpdateService($github, $backups, $files), $backups, $files];
    }

    public function test_an_update_is_refused_before_maintenance_when_the_disk_is_too_full(): void
    {
        Artisan::shouldReceive('call')->never();
        [$service, $backups, $files] = $this->updater();
        $backups->shouldReceive('createBackup')->never();
        $files->shouldReceive('installRelease')->never();
        $this->free = ['*' => 2048 * self::MB];

        $result = $service->update(self::URL);

        $this->assertFalse($result['success']);
        $this->assertSame('insufficient_disk_space', $result['error']);
        $this->assertSame((int) ceil(2.5 * 1400 * self::MB), $result['needed_bytes']);
        $this->assertSame(2048 * self::MB, $result['free_bytes']);
        $this->assertStringContainsString('3.4 GB', $result['message']);
        $this->assertStringContainsString('2 GB', $result['message']);
        $this->assertStringContainsString('Nothing was changed', $result['message']);
    }

    public function test_the_refusal_is_translated(): void
    {
        Artisan::shouldReceive('call')->never();
        [$service] = $this->updater();
        $this->free = ['*' => 2048 * self::MB];
        app()->setLocale('de');

        $result = $service->update(self::URL);

        $this->assertSame('insufficient_disk_space', $result['error']);
        $this->assertStringContainsString('Speicherplatz', $result['message']);
        $this->assertStringContainsString('3.4 GB', $result['message']);
    }

    public function test_the_fullest_of_the_disks_the_update_writes_to_counts(): void
    {
        Artisan::shouldReceive('call')->never();
        [$service] = $this->updater();
        // Backups live on a different, nearly full disk.
        $this->free = ['*' => 100_000 * self::MB, '/disk/backups' => 500 * self::MB];

        $result = $service->update(self::URL);

        $this->assertSame('insufficient_disk_space', $result['error']);
        $this->assertSame(500 * self::MB, $result['free_bytes']);
    }

    public function test_an_update_goes_ahead_with_enough_free_space(): void
    {
        Artisan::shouldReceive('call')->andReturn(0);
        [$service, $backups, $files] = $this->updater();
        $backups->shouldReceive('createBackup')->once()->andReturn('/tmp/backup.zip');
        $backups->shouldReceive('lastDatabaseBackupMethod')->andReturn('php-dump');
        $files->shouldReceive('installRelease')->once();
        $files->shouldReceive('writeVersion')->once();
        $this->free = ['*' => 4000 * self::MB];

        $this->assertTrue($service->update(self::URL)['success']);
    }

    public function test_an_update_goes_ahead_when_free_space_cannot_be_measured(): void
    {
        Artisan::shouldReceive('call')->andReturn(0);
        [$service, $backups, $files] = $this->updater();
        $backups->shouldReceive('createBackup')->once()->andReturn('/tmp/backup.zip');
        $backups->shouldReceive('lastDatabaseBackupMethod')->andReturn('php-dump');
        $files->shouldReceive('installRelease')->once();
        $files->shouldReceive('writeVersion')->once();
        $this->free = [];

        $this->assertTrue($service->update(self::URL)['success']);
    }

    public function test_the_package_size_counts_the_whole_package_and_its_largest_replaced_directory(): void
    {
        $package = $this->root.'/extracted';
        File::ensureDirectoryExists($package.'/inventoros/vendor/pkg');
        File::put($package.'/inventoros/vendor/pkg/a.php', str_repeat('v', 3000));
        File::ensureDirectoryExists($package.'/inventoros/app');
        File::put($package.'/inventoros/app/A.php', str_repeat('a', 1000));
        // storage/ is never copied over an install, so it is no replaced directory.
        File::ensureDirectoryExists($package.'/inventoros/storage');
        File::put($package.'/inventoros/storage/big.log', str_repeat('s', 5000));
        File::ensureDirectoryExists($package.'/public_html/build');
        File::put($package.'/public_html/build/app.js', str_repeat('b', 2000));
        File::put($package.'/release.json', '{}');

        $size = (new FileUpdateService($this->root.'/app', $this->root.'/web', $this->root.'/temp'))->packageSize($package);

        $this->assertSame(3000 + 1000 + 5000 + 2000 + 2, $size['bytes']);
        $this->assertSame(3000, $size['largest']);
    }

    public function test_the_backup_estimate_leaves_out_what_a_backup_leaves_out(): void
    {
        $base = $this->root.'/app';
        $web = $this->root.'/web';
        File::ensureDirectoryExists($base.'/vendor');
        File::put($base.'/vendor/autoload.php', str_repeat('v', 4000));
        File::put($base.'/.env', str_repeat('e', 10));
        File::ensureDirectoryExists($base.'/storage/app/uploads');
        File::put($base.'/storage/app/uploads/a.pdf', str_repeat('u', 700));
        File::ensureDirectoryExists($base.'/storage/app/temp');
        File::put($base.'/storage/app/temp/update_1.zip', str_repeat('t', 9000));
        File::ensureDirectoryExists($base.'/storage/app/backups');
        File::put($base.'/storage/app/backups/backup_1.zip', str_repeat('b', 9000));
        File::ensureDirectoryExists($base.'/node_modules');
        File::put($base.'/node_modules/x.js', str_repeat('n', 9000));
        File::ensureDirectoryExists($web.'/build');
        File::put($web.'/build/app.js', str_repeat('w', 300));

        $backups = new class($base.'/storage/app/backups', $base, $web) extends BackupService
        {
            public function __construct(string $backupPath, private string $fakeBase, private string $fakeWeb)
            {
                parent::__construct($backupPath);
            }

            protected function basePath(): string
            {
                return $this->fakeBase;
            }

            protected function publicPath(): string
            {
                return $this->fakeWeb;
            }
        };

        $this->assertSame(4000 + 10 + 700 + 300, $backups->estimatedSize());
    }
}
