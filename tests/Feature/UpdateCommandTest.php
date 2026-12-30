<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\UpdateCommand;
use App\Services\Update\BackupService;
use App\Services\Update\FileUpdateService;
use App\Services\Update\UpdateState;
use App\Services\UpdateService;
use App\Support\ArtisanProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class UpdateCommandTest extends TestCase
{
    public function test_an_update_from_the_console_prints_the_maintenance_bypass_link(): void
    {
        $secret = null;
        $this->mock(UpdateService::class, function ($mock) use (&$secret) {
            $mock->shouldReceive('isUpdateAvailable')->andReturn(true);
            $mock->shouldReceive('getLatestRelease')->andReturn(['version' => '9.9.9']);
            $mock->shouldReceive('getCurrentVersion')->andReturn('3.1.0');
            $mock->shouldReceive('update')->once()->andReturnUsing(function ($url, $progress, $bypassSecret) use (&$secret) {
                $secret = $bypassSecret;

                return ['success' => true, 'message' => 'Update completed successfully'];
            });
        });

        $this->artisan('app:update')
            ->expectsConfirmation('Do you want to proceed with the update?', 'yes')
            ->expectsOutputToContain(url('/').'/')
            ->assertSuccessful();

        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', (string) $secret);
    }

    public function test_recover_with_nothing_to_recover_says_so_and_succeeds(): void
    {
        $this->mock(UpdateService::class, fn ($mock) => $mock->shouldReceive('recover')->once()->andReturn([
            'success' => true, 'recovered' => false, 'message' => 'Nothing to recover: no interrupted update or restore was found.',
        ]));

        $this->artisan('app:update', ['--recover' => true])
            ->expectsOutputToContain('Nothing to recover')
            ->assertExitCode(0);
    }

    public function test_recover_reports_a_recovery(): void
    {
        $this->mock(UpdateService::class, fn ($mock) => $mock->shouldReceive('recover')->once()->andReturn([
            'success' => true, 'recovered' => true, 'message' => 'Recovered: restored backup_1.zip and took the site out of maintenance mode.',
        ]));

        $this->artisan('app:update', ['--recover' => true])
            ->expectsOutputToContain('Recovered: restored backup_1.zip')
            ->assertExitCode(0);
    }

    public function test_a_failed_recovery_exits_non_zero(): void
    {
        $this->mock(UpdateService::class, fn ($mock) => $mock->shouldReceive('recover')->once()->andReturn([
            'success' => false, 'recovered' => false, 'message' => 'Recovery failed: Backup file not found', 'error' => 'recovery_failed',
        ]));

        $this->artisan('app:update', ['--recover' => true])
            ->expectsOutputToContain('Recovery failed: Backup file not found')
            ->assertExitCode(1);
    }

    public function test_recover_refuses_to_roll_back_a_running_site_without_force(): void
    {
        $this->mock(UpdateService::class, fn ($mock) => $mock->shouldReceive('recover')->once()->with(null, false)->andReturn([
            'success' => false, 'recovered' => false, 'error' => 'site_running',
            'message' => 'The site is not in maintenance mode, so it was probably repaired by hand.',
        ]));

        $this->artisan('app:update', ['--recover' => true])
            ->expectsOutputToContain('probably repaired by hand')
            ->expectsOutputToContain('--discard')
            ->expectsOutputToContain('--force')
            ->assertExitCode(UpdateCommand::REFUSED);
    }

    public function test_forced_recovery_warns_that_the_backup_replaces_current_data(): void
    {
        $this->mock(UpdateService::class, function ($mock) {
            $mock->shouldReceive('interruptedOperation')->andReturn(['operation' => 'update', 'started_at' => '2026-12-25T10:00:00+00:00', 'backup_file' => 'backup_1.zip']);
            $mock->shouldReceive('recover')->once()->with(null, true)->andReturn([
                'success' => true, 'recovered' => true, 'message' => 'Recovered: restored backup_1.zip and took the site out of maintenance mode.',
            ]);
        });

        $this->artisan('app:update', ['--recover' => true, '--force' => true])
            ->expectsOutputToContain('replaces the current files and database')
            ->expectsOutputToContain('Recovered')
            ->assertExitCode(0);
    }

    public function test_discard_clears_the_record(): void
    {
        $this->mock(UpdateService::class, fn ($mock) => $mock->shouldReceive('discardInterrupted')->once()->andReturn([
            'success' => true, 'message' => 'Discarded the record of the unfinished update or restore.',
        ]));

        $this->artisan('app:update', ['--discard' => true])
            ->expectsOutputToContain('Discarded')
            ->assertExitCode(0);
    }

    public function test_a_failed_discard_exits_non_zero(): void
    {
        $this->mock(UpdateService::class, fn ($mock) => $mock->shouldReceive('discardInterrupted')->once()->andReturn([
            'success' => false, 'message' => 'Could not remove the update record.', 'error' => 'discard_failed',
        ]));

        $this->artisan('app:update', ['--discard' => true])->assertExitCode(1);
    }

    public function test_recover_end_to_end_restores_the_recorded_backup_and_brings_the_site_up(): void
    {
        $root = storage_path('framework/testing/recover_command_'.uniqid());
        $state = new UpdateState($root.'/update-state.json', $root.'/update.lock');
        $this->app->instance(UpdateState::class, $state);
        File::ensureDirectoryExists($root);
        $zip = new \ZipArchive;
        $zip->open($root.'/backup_1.zip', \ZipArchive::CREATE);
        $zip->addFromString('app/Foo.php', '<?php // foo');
        $zip->close();
        $state->begin('update', 'migrate', $root.'/backup_1.zip', '3.1.0', '3.1.1');
        app()->maintenanceMode()->activate(['secret' => null, 'retry' => null, 'status' => 503, 'template' => null, 'redirect' => null, 'refresh' => null, 'except' => []]);

        $files = \Mockery::mock(FileUpdateService::class);
        $files->shouldReceive('getTempPath')->andReturn($root.'/temp');
        $files->shouldReceive('unrestorablePaths')->andReturn([]);
        $files->shouldReceive('basePath')->andReturn(base_path());
        $files->shouldReceive('replaceFiles')->once();
        $backups = \Mockery::mock(BackupService::class);
        $backups->shouldReceive('restoreDatabase')->once()->andReturn('php-dump');
        $this->app->instance(FileUpdateService::class, $files);
        $this->app->instance(BackupService::class, $backups);
        // The post-restore commands run as processes; `up` really ends
        // maintenance mode.
        $commands = new \ArrayObject;
        $this->app->instance(ArtisanProcess::class, new class($commands) extends ArtisanProcess
        {
            public function __construct(private \ArrayObject $commands) {}

            public function available(): bool
            {
                return true;
            }

            public function run(string $command, array $parameters = [], ?string $cwd = null): string
            {
                $this->commands[] = $command;
                if ($command === 'up') {
                    app()->maintenanceMode()->deactivate();
                }

                return '';
            }
        });

        try {
            $this->artisan('app:update', ['--recover' => true])
                ->expectsOutputToContain('Recovered')
                ->assertExitCode(0);

            $this->assertFalse(app()->isDownForMaintenance());
            $this->assertNull($state->read());
            $this->assertSame(['optimize:clear', 'optimize', 'queue:restart', 'up'], $commands->getArrayCopy());
        } finally {
            if (app()->isDownForMaintenance()) {
                app()->maintenanceMode()->deactivate();
            }
            File::deleteDirectory($root);
        }
    }

    public function test_a_restore_from_the_console_prints_the_maintenance_bypass_link(): void
    {
        $backup = tempnam(sys_get_temp_dir(), 'backup');
        $secret = null;
        $this->mock(UpdateService::class, function ($mock) use (&$secret) {
            $mock->shouldReceive('restoreFromBackup')->once()->andReturnUsing(function ($path, $bypassSecret) use (&$secret) {
                $secret = $bypassSecret;

                return ['success' => true, 'message' => 'Backup restored successfully'];
            });
        });

        try {
            $this->artisan('app:update', ['--restore' => $backup])
                ->expectsConfirmation('Are you sure you want to restore from this backup? This will overwrite the current installation.', 'yes')
                ->expectsOutputToContain(url('/').'/')
                ->assertSuccessful();
        } finally {
            @unlink($backup);
        }

        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', (string) $secret);
    }

    public function test_an_unreachable_release_server_is_a_failure_not_the_latest_version(): void
    {
        config(['app.github_repo' => 'Inventoros/Inventoros']);
        Http::fake(['api.github.com/*' => Http::response('', 500)]);

        $this->artisan('app:update')
            ->expectsOutputToContain('Could not fetch the latest release')
            ->doesntExpectOutputToContain('already running the latest version')
            ->assertExitCode(1);
    }

    public function test_the_update_installs_the_release_it_announced_after_one_lookup(): void
    {
        $release = ['version' => 'v9.9.9', 'name' => '9.9.9', 'download_url' => 'https://github.com/Inventoros/Inventoros/releases/download/v9.9.9/inventoros-cpanel-9.9.9.zip'];
        $this->mock(UpdateService::class, function ($mock) use ($release) {
            $mock->shouldReceive('getCurrentVersion')->andReturn('3.1.0');
            $mock->shouldReceive('getLatestRelease')->once()->andReturn($release);
            $mock->shouldReceive('isUpdateAvailable')->with($release)->andReturn(true);
            $mock->shouldReceive('update')->once()->withArgs(fn ($url, $progress, $secret, $announced) => $url === null && $announced === $release)
                ->andReturn(['success' => true, 'message' => 'Update completed successfully']);
        });

        $this->artisan('app:update', ['--no-interaction' => true])
            ->expectsOutputToContain('to v9.9.9')
            ->assertExitCode(0);
    }

    public function test_an_update_the_updater_refuses_to_start_exits_with_the_refused_code(): void
    {
        $this->mock(UpdateService::class, function ($mock) {
            $mock->shouldReceive('getCurrentVersion')->andReturn('3.1.0');
            $mock->shouldReceive('getLatestRelease')->andReturn(['version' => 'v9.9.9']);
            $mock->shouldReceive('isUpdateAvailable')->andReturn(true);
            $mock->shouldReceive('update')->once()->andReturn([
                'success' => false, 'error' => 'update_in_progress', 'message' => 'An update is already in progress. Please wait for it to finish.',
            ]);
        });

        $this->artisan('app:update', ['--no-interaction' => true])
            ->expectsOutputToContain('already in progress')
            ->assertExitCode(UpdateCommand::REFUSED);
    }

    public function test_an_update_refused_while_jobs_run_exits_with_the_refused_code(): void
    {
        $this->mock(UpdateService::class, function ($mock) {
            $mock->shouldReceive('getCurrentVersion')->andReturn('3.1.0');
            $mock->shouldReceive('getLatestRelease')->andReturn(['version' => 'v9.9.9']);
            $mock->shouldReceive('isUpdateAvailable')->andReturn(true);
            $mock->shouldReceive('update')->once()->andReturn([
                'success' => false, 'error' => 'jobs_running', 'jobs' => 2, 'message' => '2 background jobs are still running; try again in a few minutes.',
            ]);
        });

        $this->artisan('app:update', ['--no-interaction' => true])
            ->expectsOutputToContain('2 background jobs are still running')
            ->assertExitCode(UpdateCommand::REFUSED);
    }

    public function test_an_update_shows_its_warnings(): void
    {
        $this->mock(UpdateService::class, function ($mock) {
            $mock->shouldReceive('getCurrentVersion')->andReturn('3.1.0');
            $mock->shouldReceive('getLatestRelease')->andReturn(['version' => 'v9.9.9']);
            $mock->shouldReceive('isUpdateAvailable')->andReturn(true);
            $mock->shouldReceive('update')->once()->andReturn([
                'success' => true, 'message' => 'Update completed successfully', 'warnings' => ['Jobs on the redis queue (redis) cannot be checked.'],
            ]);
        });

        $this->artisan('app:update', ['--no-interaction' => true])
            ->expectsOutputToContain('Jobs on the redis queue (redis) cannot be checked.')
            ->assertExitCode(0);
    }

    public function test_a_failed_update_exits_with_failure(): void
    {
        $this->mock(UpdateService::class, function ($mock) {
            $mock->shouldReceive('getCurrentVersion')->andReturn('3.1.0');
            $mock->shouldReceive('getLatestRelease')->andReturn(['version' => 'v9.9.9']);
            $mock->shouldReceive('isUpdateAvailable')->andReturn(true);
            $mock->shouldReceive('update')->once()->andReturn([
                'success' => false, 'error' => 'disk full', 'message' => 'Update failed and the previous version was restored: disk full',
            ]);
        });

        $this->artisan('app:update', ['--no-interaction' => true])->assertExitCode(1);
        $this->assertNotSame(1, UpdateCommand::REFUSED);
        $this->assertNotSame(0, UpdateCommand::REFUSED);
    }

    public function test_a_restore_without_interaction_needs_force(): void
    {
        $backup = tempnam(sys_get_temp_dir(), 'backup');
        $this->mock(UpdateService::class, fn ($mock) => $mock->shouldReceive('restoreFromBackup')->never());

        try {
            $this->artisan('app:update', ['--restore' => $backup, '--no-interaction' => true])
                ->expectsOutputToContain('--force')
                ->assertExitCode(1);
        } finally {
            @unlink($backup);
        }
    }

    public function test_a_forced_restore_runs_without_asking(): void
    {
        $backup = tempnam(sys_get_temp_dir(), 'backup');
        $this->mock(UpdateService::class, fn ($mock) => $mock->shouldReceive('restoreFromBackup')->once()->andReturn([
            'success' => true, 'message' => 'Backup restored successfully',
        ]));

        try {
            $this->artisan('app:update', ['--restore' => $backup, '--force' => true, '--no-interaction' => true])
                ->expectsOutputToContain('Backup restored successfully')
                ->assertExitCode(0);
        } finally {
            @unlink($backup);
        }
    }

    public function test_a_restore_refused_because_an_update_is_running_exits_with_the_refused_code(): void
    {
        $backup = tempnam(sys_get_temp_dir(), 'backup');
        $this->mock(UpdateService::class, fn ($mock) => $mock->shouldReceive('restoreFromBackup')->once()->andReturn([
            'success' => false, 'error' => 'update_in_progress', 'message' => 'An update or restore is already in progress. Please wait for it to finish.',
        ]));

        try {
            $this->artisan('app:update', ['--restore' => $backup, '--force' => true])
                ->assertExitCode(UpdateCommand::REFUSED);
        } finally {
            @unlink($backup);
        }
    }
}
