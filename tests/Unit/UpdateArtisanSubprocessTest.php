<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Update\BackupService;
use App\Services\Update\FileUpdateService;
use App\Services\Update\GitHubReleaseService;
use App\Services\UpdateService;
use App\Support\ArtisanProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Mockery;
use Tests\TestCase;

/**
 * After an update swaps vendor/ and app/, the running PHP process still holds
 * the old classes (and config:cache would re-point the facades at a freshly
 * booted mixed application). Cache and migration commands therefore run in
 * a new `php artisan` process against the new files.
 */
final class UpdateArtisanSubprocessTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = storage_path('app/testing/artisan_'.uniqid());
        File::ensureDirectoryExists($this->base);

        // A stand-in artisan: records how it was called, fails on "migrate".
        File::put($this->base.'/artisan', <<<'PHP'
<?php
file_put_contents(__DIR__.'/calls.log', getcwd().'|'.implode(' ', array_slice($argv, 1)).PHP_EOL, FILE_APPEND);
if (($argv[1] ?? '') === 'migrate') {
    fwrite(STDERR, "SQLSTATE[42S01]: table already exists\n");
    exit(3);
}
echo "done\n";
PHP);

        config(['update.run_artisan_in_subprocess' => true]);
    }

    protected function tearDown(): void
    {
        if (app()->isDownForMaintenance()) {
            app()->maintenanceMode()->deactivate();
        }
        File::delete(config('update.state_file'));
        File::deleteDirectory(storage_path('app/testing'));
        Mockery::close();

        parent::tearDown();
    }

    private function service(): UpdateService
    {
        return new class(Mockery::mock(GitHubReleaseService::class), Mockery::mock(BackupService::class), new FileUpdateService($this->base, $this->base)) extends UpdateService
        {
            public function run(string $command, array $parameters = []): void
            {
                $this->artisan($command, $parameters);
            }
        };
    }

    public function test_commands_run_in_a_new_php_process_in_the_app_directory(): void
    {
        Artisan::shouldReceive('call')->never();

        $this->service()->run('optimize:clear');
        $this->service()->run('optimize');

        $calls = file($this->base.'/calls.log', FILE_IGNORE_NEW_LINES);
        $this->assertSame([
            realpath($this->base).'|optimize:clear --no-interaction --no-ansi',
            realpath($this->base).'|optimize --no-interaction --no-ansi',
        ], array_map(
            fn (string $line) => str_replace('/', DIRECTORY_SEPARATOR, $line),
            $calls
        ));
    }

    public function test_options_are_passed_through(): void
    {
        $this->service()->run('down', ['--retry' => 60]);

        $this->assertStringContainsString('|down --retry=60', File::get($this->base.'/calls.log'));
    }

    public function test_a_failing_command_throws_with_its_output(): void
    {
        try {
            $this->service()->run('migrate', ['--force' => true]);
            $this->fail('A failed migration must throw.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('migrate', $e->getMessage());
            $this->assertStringContainsString('table already exists', $e->getMessage());
        }

        $this->assertStringContainsString('|migrate --force', File::get($this->base.'/calls.log'));
    }

    public function test_in_process_calls_are_used_when_subprocesses_are_disabled(): void
    {
        config(['update.run_artisan_in_subprocess' => false]);
        Artisan::shouldReceive('call')->once()->with('optimize', [])->andReturn(0);

        $this->service()->run('optimize');

        $this->assertFileDoesNotExist($this->base.'/calls.log');
    }

    /**
     * Stands in for the PHP processes: records each command, and `up` really
     * ends maintenance mode unless it is made to fail.
     */
    private function fakeProcesses(\ArrayObject $commands, bool $upFails = false): void
    {
        $this->app->instance(ArtisanProcess::class, new class($commands, $upFails) extends ArtisanProcess
        {
            public function __construct(private \ArrayObject $commands, private bool $upFails) {}

            public function available(): bool
            {
                return true;
            }

            public function run(string $command, array $parameters = [], ?string $cwd = null): string
            {
                $this->commands[] = $command;

                if ($command === 'up') {
                    if ($this->upFails) {
                        throw new \RuntimeException('php artisan up failed (exit 255): Class not found');
                    }
                    app()->maintenanceMode()->deactivate();
                }

                return '';
            }
        });

        // `down` runs before any file changes, in this process.
        Artisan::shouldReceive('call')->with('down', Mockery::any())->andReturnUsing(function () {
            app()->maintenanceMode()->activate(['secret' => null, 'retry' => null, 'status' => 503, 'template' => null, 'redirect' => null, 'refresh' => null, 'except' => []]);

            return 0;
        });
        Artisan::shouldReceive('call')->with('down')->andReturnUsing(function () {
            app()->maintenanceMode()->activate(['secret' => null, 'retry' => null, 'status' => 503, 'template' => null, 'redirect' => null, 'refresh' => null, 'except' => []]);

            return 0;
        });
        Artisan::shouldReceive('call')->with('up')->never();
        Artisan::shouldReceive('call')->with('up', Mockery::any())->never();
    }

    private function successfulUpdate(): UpdateService
    {
        $backups = Mockery::mock(BackupService::class);
        $backups->shouldReceive('createBackup')->once()->andReturn($this->base.'/backup.zip');
        $backups->shouldReceive('lastDatabaseBackupMethod')->andReturn('php-dump');
        $files = Mockery::mock(FileUpdateService::class);
        $files->shouldReceive('downloadRelease')->once()->andReturn($this->base.'/update.zip');
        $files->shouldReceive('verifyArchiveSignature')->once();
        $files->shouldReceive('extractZip')->once()->andReturn($this->base.'/extracted');
        $files->shouldReceive('validateRelease')->once()->andReturn(['version' => '9.9.9']);
        $files->shouldReceive('installRelease')->once();
        $files->shouldReceive('writeVersion')->once();
        $files->shouldReceive('cleanup');
        $files->shouldReceive('basePath')->andReturn($this->base);

        return new UpdateService(Mockery::mock(GitHubReleaseService::class), $backups, $files);
    }

    public function test_the_site_is_brought_up_by_a_new_process_after_an_update(): void
    {
        $commands = new \ArrayObject;
        $this->fakeProcesses($commands);

        $result = $this->successfulUpdate()->update('https://github.com/Inventoros/Inventoros/releases/download/v9.9.9/x.zip');

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(['optimize:clear', 'migrate', 'optimize', 'queue:restart', 'up'], $commands->getArrayCopy());
        $this->assertFalse(app()->isDownForMaintenance());
    }

    public function test_when_the_up_process_fails_maintenance_mode_is_ended_directly(): void
    {
        $commands = new \ArrayObject;
        $this->fakeProcesses($commands, upFails: true);
        $messages = [];

        $result = $this->successfulUpdate()->update(
            'https://github.com/Inventoros/Inventoros/releases/download/v9.9.9/x.zip',
            function (string $message) use (&$messages) {
                $messages[] = $message;
            },
        );

        $this->assertTrue($result['success'], $result['message']);
        $this->assertContains('up', $commands->getArrayCopy());
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertFileDoesNotExist(storage_path('framework/down'));
        $this->assertNotContains('Could not disable maintenance mode: run php artisan up.', $messages);
    }

    public function test_the_site_is_brought_up_by_a_new_process_after_a_restore(): void
    {
        $commands = new \ArrayObject;
        $this->fakeProcesses($commands);

        $zip = new \ZipArchive;
        $zip->open($this->base.'/backup_1.zip', \ZipArchive::CREATE);
        $zip->addFromString('app/Foo.php', '<?php // foo');
        $zip->close();

        $files = Mockery::mock(FileUpdateService::class);
        $files->shouldReceive('getTempPath')->andReturn($this->base.'/temp');
        $files->shouldReceive('unrestorablePaths')->andReturn([]);
        $files->shouldReceive('basePath')->andReturn($this->base);
        $files->shouldReceive('replaceFiles')->once();
        $backups = Mockery::mock(BackupService::class);
        $backups->shouldReceive('restoreDatabase')->once()->andReturn('php-dump');

        $result = (new UpdateService(Mockery::mock(GitHubReleaseService::class), $backups, $files))
            ->restoreFromBackup($this->base.'/backup_1.zip');

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(['optimize:clear', 'optimize', 'queue:restart', 'up'], $commands->getArrayCopy());
        $this->assertFalse(app()->isDownForMaintenance());
    }
}
