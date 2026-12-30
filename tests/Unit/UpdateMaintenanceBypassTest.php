<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Update\BackupService;
use App\Services\Update\FileUpdateService;
use App\Services\Update\GitHubReleaseService;
use App\Services\UpdateService;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;
use ZipArchive;

final class UpdateMaintenanceBypassTest extends TestCase
{
    private const URL = 'https://github.com/Inventoros/Inventoros/releases/download/v9.9.9/x.zip';

    private const SECRET = '0123456789abcdef0123456789abcdef';

    protected function tearDown(): void
    {
        if (app()->isDownForMaintenance()) {
            app()->maintenanceMode()->deactivate();
        }
        File::deleteDirectory(storage_path('framework/testing/bypass'));
        File::delete(config('update.state_file'));
        Mockery::close();

        parent::tearDown();
    }

    public function test_a_bypass_secret_is_a_long_random_url_segment(): void
    {
        $first = UpdateService::newBypassSecret();

        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $first);
        $this->assertNotSame($first, UpdateService::newBypassSecret());
    }

    public function test_the_update_enters_maintenance_with_the_given_bypass_secret(): void
    {
        Artisan::shouldReceive('call')->with('down', ['--retry' => UpdateService::MAINTENANCE_RETRY_SECONDS, '--secret' => self::SECRET])->once()->andReturn(0);
        Artisan::shouldReceive('call')->andReturn(0)->byDefault();

        [$service, $backups, $files] = $this->updater();
        $files->shouldReceive('installRelease')->once();
        $files->shouldReceive('writeVersion')->once();

        $this->assertTrue($service->update(self::URL, null, self::SECRET)['success']);
    }

    public function test_the_update_always_enters_maintenance_with_a_bypass_secret(): void
    {
        $down = null;
        Artisan::shouldReceive('call')->andReturnUsing(function (string $command, array $parameters = []) use (&$down) {
            if ($command === 'down') {
                $down = $parameters;
            }

            return 0;
        });

        [$service, $backups, $files] = $this->updater();
        $files->shouldReceive('installRelease')->once();
        $files->shouldReceive('writeVersion')->once();

        $this->assertTrue($service->update(self::URL)['success']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $down['--secret'] ?? '');
    }

    public function test_the_bypass_secret_never_reaches_the_log(): void
    {
        // Show call arguments in stack traces, as a development PHP does.
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        $logged = [];
        Log::listen(function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message.' '.json_encode($event->context);
        });
        Artisan::shouldReceive('call')->andReturn(0);

        // The update fails and so does its rollback (the backup is gone):
        // the most logging there is, stack traces included.
        [$service, , $files] = $this->updater();
        $files->shouldReceive('installRelease')->once()->andThrow(new \RuntimeException('disk full'));

        try {
            $result = $service->update(self::URL, fn () => null, self::SECRET);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
        }

        $this->assertFalse($result['success']);
        $this->assertNotEmpty($logged);
        foreach ($logged as $line) {
            $this->assertStringNotContainsString(self::SECRET, $line);
            $this->assertStringNotContainsString(substr(self::SECRET, 0, 12), $line);
        }
    }

    public function test_a_restore_enters_maintenance_with_the_given_bypass_secret(): void
    {
        Artisan::shouldReceive('call')->with('down', ['--secret' => self::SECRET])->once()->andReturn(0);
        Artisan::shouldReceive('call')->andReturn(0)->byDefault();

        $this->assertTrue($this->restorer()->restoreFromBackup($this->backupZip(), self::SECRET)['success']);
    }

    public function test_a_restore_while_the_site_is_already_down_keeps_its_bypass_secret(): void
    {
        // The rollback of a failed update, or a recovery: maintenance mode is
        // already on with the secret the admin holds, and must stay that way.
        app()->maintenanceMode()->activate(['secret' => self::SECRET, 'retry' => null, 'status' => 503, 'template' => null, 'redirect' => null, 'refresh' => null, 'except' => []]);
        Artisan::shouldReceive('call')->with('down', Mockery::any())->never();
        Artisan::shouldReceive('call')->with('down')->never();
        Artisan::shouldReceive('call')->with('up')->never();
        Artisan::shouldReceive('call')->with('up', Mockery::any())->never();
        Artisan::shouldReceive('call')->andReturn(0)->byDefault();

        $this->assertTrue($this->restorer()->restoreFromBackup($this->backupZip())['success']);
        $this->assertSame(self::SECRET, app()->maintenanceMode()->data()['secret']);
    }

    /**
     * @return array{0: UpdateService, 1: Mockery\MockInterface, 2: Mockery\MockInterface}
     */
    private function updater(): array
    {
        $github = Mockery::mock(GitHubReleaseService::class);
        $backups = Mockery::mock(BackupService::class);
        $files = Mockery::mock(FileUpdateService::class);
        $backups->shouldReceive('createBackup')->andReturn('/tmp/backup.zip');
        $backups->shouldReceive('lastDatabaseBackupMethod')->andReturn('php-dump');
        $files->shouldReceive('downloadRelease')->andReturn('/tmp/update.zip');
        $files->shouldReceive('verifyArchiveSignature');
        $files->shouldReceive('extractZip')->andReturn('/tmp/extracted');
        $files->shouldReceive('validateRelease')->andReturn(['version' => '9.9.9']);
        $files->shouldReceive('cleanup');

        return [new UpdateService($github, $backups, $files), $backups, $files];
    }

    private function restorer(): UpdateService
    {
        $files = Mockery::mock(FileUpdateService::class);
        $files->shouldReceive('getTempPath')->andReturn(storage_path('framework/testing/bypass'));
        $files->shouldReceive('unrestorablePaths')->andReturn([]);
        $files->shouldReceive('replaceFiles')->once();
        $backups = Mockery::mock(BackupService::class);
        $backups->shouldReceive('restoreDatabase')->once()->andReturn('php-dump');

        return new UpdateService(Mockery::mock(GitHubReleaseService::class), $backups, $files);
    }

    private function backupZip(): string
    {
        $path = storage_path('framework/testing/bypass/backup_'.uniqid().'.zip');
        File::ensureDirectoryExists(dirname($path));
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('app/Foo.php', '<?php // foo');
        $zip->close();

        return $path;
    }
}
