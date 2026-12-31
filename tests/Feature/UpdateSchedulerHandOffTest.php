<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\UpdateCommand;
use App\Domains\Organizations\Enums\SecurityEvent;
use App\Models\ActivityLog;
use App\Models\Auth\Organization;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\Update\BackupService;
use App\Services\Update\FileUpdateService;
use App\Services\Update\GitHubReleaseService;
use App\Services\Update\UpdateState;
use App\Services\UpdateService;
use App\Support\SchedulerHealth;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\File;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Updates started on the Updates page are handed to the scheduler, which
 * runs them in CLI PHP with no web time limit, when it is running with the
 * same PHP version as the web server.
 */
final class UpdateSchedulerHandOffTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        $organization = Organization::create(['name' => 'Test Organization', 'email' => 'test@organization.com', 'currency' => 'USD', 'timezone' => 'UTC']);
        $this->admin = User::create(['name' => 'Admin', 'email' => 'admin@test.com', 'password' => bcrypt('password'), 'organization_id' => $organization->id, 'role' => 'admin']);
        $role = Role::firstOrCreate(['slug' => 'system-administrator'], ['name' => 'Administrator', 'is_system' => true, 'permissions' => ['manage_organization']]);
        $this->admin->roles()->syncWithoutDetaching([$role->id]);

        $this->root = storage_path('framework/testing/update_handoff_'.uniqid());
        File::ensureDirectoryExists($this->root.'/temp');
        $this->app->instance(UpdateState::class, $this->state());
    }

    protected function tearDown(): void
    {
        if (app()->isDownForMaintenance()) {
            app()->maintenanceMode()->deactivate();
        }
        @unlink(storage_path('framework/maintenance.php'));
        File::deleteDirectory($this->root);
        Mockery::close();

        parent::tearDown();
    }

    private function secretFile(): string
    {
        return $this->root.'/temp/update-request.secret';
    }

    /**
     * A real UpdateService over mocked release, backup and file services, so
     * an update it runs succeeds without touching the install.
     *
     * @return UpdateService&MockInterface
     */
    private function service(?MockInterface $files = null, ?UpdateState $state = null): UpdateService
    {
        $github = Mockery::mock(GitHubReleaseService::class);
        $github->shouldReceive('getLatestRelease')->andReturn(['version' => 'v9.9.9', 'download_url' => 'https://github.com/Inventoros/Inventoros/releases/download/v9.9.9/x.zip']);
        $github->shouldReceive('stripVersion')->andReturn('9.9.9');
        $github->shouldReceive('isUpdateAvailable')->andReturn(true);
        $backups = Mockery::mock(BackupService::class);
        $backups->shouldReceive('createBackup')->andReturn($this->root.'/backup_pre-update_1.zip');
        $backups->shouldReceive('lastDatabaseBackupMethod')->andReturn('php-dump');
        $backups->shouldReceive('removeStrayDatabaseDumps')->andReturn([]);
        $backups->shouldReceive('prunePreUpdateBackups')->andReturn([]);
        $backups->shouldReceive('listBackups')->andReturn([]);
        $files ??= Mockery::mock(FileUpdateService::class);
        $files->shouldReceive('downloadRelease')->andReturn($this->root.'/temp/update.zip');
        $files->shouldReceive('verifyArchiveSignature');
        $files->shouldReceive('extractZip')->andReturn($this->root.'/temp/extracted');
        $files->shouldReceive('validateRelease')->andReturn(['version' => '9.9.9']);
        $files->shouldReceive('cleanup');
        $files->shouldReceive('getTempPath')->andReturn($this->root.'/temp');
        $files->shouldReceive('removeStagedCopies')->andReturn([]);
        $files->shouldReceive('removeTempArtifacts')->andReturn(['removed' => [], 'failed' => [], 'bytes' => 0]);
        $files->shouldReceive('installRelease')->byDefault();
        $files->shouldReceive('writeVersion')->byDefault();

        /** @var UpdateService&MockInterface $service */
        $service = Mockery::mock(UpdateService::class, [$github, $backups, $files, $state ?? $this->state()])
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
        // The post-swap commands do nothing, but up ends maintenance mode.
        // down is the real command: the scheduled task runs app:update
        // through Artisan, so it cannot be mocked.
        $service->shouldReceive('artisan')->andReturnUsing(function (string $command): void {
            if ($command === 'up') {
                app()->maintenanceMode()->deactivate();
            }
        })->byDefault();
        $this->app->instance(UpdateService::class, $service);

        return $service;
    }

    /**
     * The scheduler is running, with the web server's PHP.
     */
    private function schedulerRunning(): void
    {
        app(SchedulerHealth::class)->beat();
    }

    /**
     * The application's scheduled task that runs requested updates.
     */
    private function updateTask(): Event
    {
        $tasks = array_values(array_filter(
            app(Schedule::class)->events(),
            fn (Event $event): bool => $event->description === UpdateService::RUN_REQUESTED_TASK,
        ));
        $this->assertCount(1, $tasks);

        return $tasks[0];
    }

    /**
     * schedule:run with only the update task scheduled.
     */
    private function runScheduler(): void
    {
        $task = $this->updateTask();
        $schedule = new Schedule;
        $events = new \ReflectionProperty(Schedule::class, 'events');
        $events->setValue($schedule, [$task]);
        $this->app->instance(Schedule::class, $schedule);

        $this->artisan('schedule:run')->assertExitCode(0);
    }

    private function state(): UpdateState
    {
        return new UpdateState($this->root.'/update-state.json', $this->root.'/temp/update.lock');
    }

    public function test_the_updates_page_shows_the_php_version_the_scheduler_runs(): void
    {
        $this->actingAs($this->admin)->get(route('admin.update.index'))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('schedulerPhpVersion', null)
                ->where('webPhpVersion', PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'.'.PHP_RELEASE_VERSION));

        app(SchedulerHealth::class)->beat();

        $this->assertSame(PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'.'.PHP_RELEASE_VERSION, app(SchedulerHealth::class)->schedulerPhpVersion());
        $this->get(route('admin.update.index'))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('schedulerPhpVersion', PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'.'.PHP_RELEASE_VERSION));

        // A cron PHP that differs from the web one.
        Cache::forever(SchedulerHealth::PHP_VERSION_KEY, '8.2.30');
        $this->get(route('admin.update.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('schedulerPhpVersion', '8.2.30'));
    }

    public function test_a_requested_update_is_run_by_the_scheduler_and_its_record_removed(): void
    {
        $secret = null;
        $downWith = null;
        $files = Mockery::mock(FileUpdateService::class);
        // The site went down with the secret the admin was shown.
        $files->shouldReceive('installRelease')->once()->andReturnUsing(function () use (&$downWith): void {
            $downWith = app()->maintenanceMode()->data()['secret'] ?? null;
        });
        $files->shouldReceive('writeVersion')->once()->with('9.9.9');
        $service = $this->service($files);
        $this->schedulerRunning();

        $this->actingAs($this->admin);
        $secret = basename((string) $this->postJson(route('admin.update.prepare'))->json('bypass_url'));
        $this->postJson(route('admin.update.perform'))->assertOk()->assertJson(['success' => true, 'handed_off' => true]);

        $record = $this->state()->read();
        $this->assertSame('update', $record['operation']);
        $this->assertSame('requested', $record['phase']);
        $this->assertSame($this->admin->id, $record['requested_by']);
        $this->assertNotEmpty($record['requested_at']);
        $this->assertStringNotContainsString($secret, (string) file_get_contents($this->root.'/update-state.json'));
        $this->assertSame($secret, trim((string) file_get_contents($this->secretFile())));
        if (DIRECTORY_SEPARATOR === '/') {
            $this->assertSame('0600', substr(sprintf('%o', fileperms($this->secretFile())), -4));
        }

        $this->runScheduler();

        $this->assertSame($secret, $downWith);
        $this->assertNull($this->state()->read());
        $this->assertFileDoesNotExist($this->secretFile());
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertTrue($this->state()->lastResult()['success']);
        $this->assertSame('9.9.9', $this->state()->lastResult()['to_version']);
        $started = ActivityLog::where('action', SecurityEvent::UPDATE_STARTED->value)->sole();
        $this->assertSame($this->admin->id, $started->properties['requested_by']);
    }

    public function test_the_scheduled_task_runs_every_minute_even_in_maintenance_mode_in_the_foreground(): void
    {
        $task = $this->updateTask();

        $this->assertInstanceOf(CallbackEvent::class, $task);
        $this->assertSame('* * * * *', $task->expression);
        $this->assertTrue($task->evenInMaintenanceMode);
        $this->assertFalse($task->runInBackground);
        $this->assertFalse($task->withoutOverlapping);
        // Last, so nothing else runs in that process after the files changed.
        $events = app(Schedule::class)->events();
        $this->assertSame($task, end($events));
    }

    public function test_the_scheduler_does_the_update_while_the_site_is_down_for_it(): void
    {
        $files = Mockery::mock(FileUpdateService::class);
        $files->shouldReceive('installRelease')->once();
        $this->service($files);
        app(UpdateService::class)->requestUpdate($this->admin->id, 'secret-for-the-test');
        app()->maintenanceMode()->activate(['secret' => null, 'retry' => null, 'status' => 503, 'template' => null, 'redirect' => null, 'refresh' => null, 'except' => []]);

        $this->runScheduler();

        $this->assertNull($this->state()->read());
    }

    public function test_with_a_stale_heartbeat_the_update_runs_in_the_request(): void
    {
        $service = $this->service();
        $this->schedulerRunning();
        $this->travel(4)->minutes();
        $service->shouldReceive('update')->once()->andReturn(['success' => true, 'message' => 'Update completed successfully']);
        $service->shouldNotReceive('requestUpdate');

        $this->actingAs($this->admin)->postJson(route('admin.update.perform'))->assertOk()->assertJsonMissing(['handed_off' => true]);
        $this->assertNull($this->state()->read());
    }

    public function test_when_the_scheduler_runs_another_php_minor_version_the_update_runs_in_the_request(): void
    {
        $service = $this->service();
        $this->schedulerRunning();
        Cache::forever(SchedulerHealth::PHP_VERSION_KEY, PHP_MAJOR_VERSION.'.'.(PHP_MINOR_VERSION + 1).'.0');
        $service->shouldReceive('update')->once()->andReturn(['success' => true, 'message' => 'Update completed successfully']);
        $service->shouldNotReceive('requestUpdate');

        $this->actingAs($this->admin)->postJson(route('admin.update.perform'))->assertOk();
    }

    public function test_the_update_runs_in_the_request_when_turned_off_asked_for_or_the_site_is_down(): void
    {
        $service = $this->service();
        $this->schedulerRunning();
        $service->shouldReceive('update')->times(3)->andReturn(['success' => true, 'message' => 'Update completed successfully']);
        $service->shouldNotReceive('requestUpdate');
        $this->actingAs($this->admin);

        config(['update.via_scheduler' => false]);
        $this->postJson(route('admin.update.perform'))->assertOk();
        config(['update.via_scheduler' => true]);

        // The page's fallback once a request was not picked up.
        $this->postJson(route('admin.update.perform'), ['in_request' => true])->assertOk();

        app()->maintenanceMode()->activate(['secret' => null, 'retry' => null, 'status' => 503, 'template' => null, 'redirect' => null, 'refresh' => null, 'except' => []]);
        $this->withoutMiddleware(PreventRequestsDuringMaintenance::class)
            ->postJson(route('admin.update.perform'))->assertOk();
    }

    public function test_a_second_request_while_one_waits_is_refused(): void
    {
        $this->service();
        $this->schedulerRunning();
        $this->actingAs($this->admin);

        $this->postJson(route('admin.update.perform'))->assertJson(['handed_off' => true]);
        $first = $this->state()->read();
        $this->postJson(route('admin.update.perform'))->assertJson(['success' => false, 'error' => 'update_requested']);
        $this->postJson(route('admin.update.perform'), ['in_request' => true])->assertJson(['success' => false, 'error' => 'update_requested']);

        $this->assertSame($first, $this->state()->read());
        // Nothing ran, so the result of a run is not replaced by the refusals.
        $this->assertNull($this->state()->lastResult());
    }

    public function test_run_requested_does_nothing_while_another_process_holds_the_run_lock(): void
    {
        $files = Mockery::mock(FileUpdateService::class);
        $files->shouldReceive('installRelease')->never();
        $service = $this->service($files);
        $service->requestUpdate($this->admin->id, 'secret-for-the-test');
        $before = $this->state()->read();
        $other = $this->state();
        $this->assertTrue($other->acquireRunLock());

        try {
            $this->artisan('app:update', ['--run-requested' => true])->assertExitCode(0);
        } finally {
            $other->releaseRunLock();
        }

        $this->assertSame($before, $this->state()->read());
        $this->assertFileExists($this->secretFile());
    }

    public function test_run_requested_without_a_request_exits_quietly(): void
    {
        $files = Mockery::mock(FileUpdateService::class);
        $files->shouldReceive('downloadRelease')->never();
        $this->service($files);

        $this->artisan('app:update', ['--run-requested' => true])->doesntExpectOutputToContain('Update')->assertExitCode(0);
    }

    public function test_a_waiting_request_is_not_an_interrupted_update_and_the_status_shows_its_age(): void
    {
        $service = $this->service();
        $this->freezeSecond();
        $service->requestUpdate($this->admin->id, 'secret-for-the-test');
        $this->travel(90)->seconds();

        $this->assertNull($service->interruptedOperation());
        $this->actingAs($this->admin)->get(route('admin.update.index'))->assertInertia(fn ($page) => $page->where('interruptedUpdate', null));

        $status = $this->getJson(route('admin.update.status'))->assertOk();
        $status->assertJson(['record' => ['phase' => 'requested', 'requested_by' => $this->admin->id]]);
        $this->assertSame(90, $status->json('record.age_seconds'));
        $this->assertStringNotContainsString('secret-for-the-test', $status->getContent());
    }

    public function test_discarding_a_request_also_deletes_its_secret(): void
    {
        $service = $this->service();
        $service->requestUpdate($this->admin->id, 'secret-for-the-test');

        $this->actingAs($this->admin)->postJson(route('admin.update.discard'))->assertJson(['success' => true]);

        $this->assertNull($this->state()->read());
        $this->assertFileDoesNotExist($this->secretFile());
    }

    public function test_the_page_withdraws_a_request_the_scheduler_has_not_picked_up(): void
    {
        $service = $this->service();
        $service->requestUpdate($this->admin->id, 'secret-for-the-test');
        $this->actingAs($this->admin);

        $this->postJson(route('admin.update.withdraw'))->assertOk()->assertJson(['success' => true, 'withdrawn' => true]);
        $this->assertNull($this->state()->read());
        $this->assertFileDoesNotExist($this->secretFile());

        // Nothing waiting (it was picked up and finished, say): not withdrawn.
        $this->postJson(route('admin.update.withdraw'))->assertOk()->assertJson(['withdrawn' => false]);
    }

    public function test_a_request_the_scheduler_is_running_is_not_withdrawn(): void
    {
        $service = $this->service();
        $service->requestUpdate($this->admin->id, 'secret-for-the-test');
        $runner = $this->state();
        $this->assertTrue($runner->acquireRunLock());

        try {
            $this->actingAs($this->admin)->postJson(route('admin.update.withdraw'))->assertOk()->assertJson(['withdrawn' => false]);
        } finally {
            $runner->releaseRunLock();
        }

        $this->assertSame('requested', $this->state()->read()['phase']);
    }

    public function test_a_restore_is_refused_while_an_update_waits_for_the_scheduler(): void
    {
        $files = Mockery::mock(FileUpdateService::class);
        $files->shouldReceive('replaceFiles')->never();
        $service = $this->service($files);
        $service->requestUpdate($this->admin->id, 'secret-for-the-test');
        File::put($this->root.'/backup_1.zip', 'zip');

        $result = $service->restoreFromBackup($this->root.'/backup_1.zip');

        $this->assertSame('update_requested', $result['error']);
        $this->assertSame('requested', $this->state()->read()['phase']);
    }

    public function test_a_request_the_scheduler_never_picked_up_no_longer_blocks_a_new_update(): void
    {
        $files = Mockery::mock(FileUpdateService::class);
        $files->shouldReceive('installRelease')->once();
        $service = $this->service($files);
        $service->requestUpdate($this->admin->id, 'secret-for-the-test');
        $this->travel(UpdateService::STALE_REQUEST_SECONDS + 1)->seconds();

        $result = $service->update();

        $this->assertTrue($result['success'], $result['message']);
        $this->assertNull($this->state()->read());
        $this->assertFileDoesNotExist($this->secretFile());
    }

    public function test_a_request_the_scheduler_never_picked_up_no_longer_blocks_a_restore_or_a_new_request(): void
    {
        $service = $this->service();
        $service->shouldReceive('performRestore')->once()->andReturn(['success' => true, 'message' => 'Restored.']);
        File::put($this->root.'/backup_1.zip', 'zip');
        $service->requestUpdate($this->admin->id, 'secret-for-the-test');
        $this->travel(UpdateService::STALE_REQUEST_SECONDS + 1)->seconds();

        $this->assertTrue($service->restoreFromBackup($this->root.'/backup_1.zip')['success']);
        $this->assertFileDoesNotExist($this->secretFile());

        $service->requestUpdate($this->admin->id, 'first-secret');
        $this->travel(UpdateService::STALE_REQUEST_SECONDS + 1)->seconds();

        $this->assertTrue($service->requestUpdate($this->admin->id, 'second-secret')['handed_off'] ?? false);
        $this->assertSame('second-secret', $this->state()->requestSecret());
    }

    public function test_the_updates_page_and_the_status_withdraw_a_request_the_scheduler_never_picked_up(): void
    {
        $service = $this->service();
        $this->actingAs($this->admin);

        $service->requestUpdate($this->admin->id, 'secret-for-the-test');
        $this->travel(UpdateService::STALE_REQUEST_SECONDS + 1)->seconds();
        $this->getJson(route('admin.update.status'))->assertOk()
            ->assertJson(['record' => null, 'last_result' => ['success' => false, 'error' => 'request_expired']]);
        $this->assertFileDoesNotExist($this->secretFile());

        $service->requestUpdate($this->admin->id, 'secret-for-the-test');
        $this->travel(UpdateService::STALE_REQUEST_SECONDS + 1)->seconds();
        $this->get(route('admin.update.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('interruptedUpdate', null)->where('waitingUpdate', null));
        $this->assertNull($this->state()->read());
        $this->assertFileDoesNotExist($this->secretFile());
    }

    public function test_the_scheduler_does_not_start_a_request_it_picks_up_too_late(): void
    {
        $files = Mockery::mock(FileUpdateService::class);
        $files->shouldReceive('downloadRelease')->never();
        $service = $this->service($files);
        $service->requestUpdate($this->admin->id, 'secret-for-the-test');
        $this->travel(UpdateService::STALE_REQUEST_SECONDS + 1)->seconds();

        $this->artisan('app:update', ['--run-requested' => true])->assertExitCode(0);

        $this->assertNull($this->state()->read());
        $this->assertFileDoesNotExist($this->secretFile());
        $this->assertFalse(app()->isDownForMaintenance());

        // The admin who closed the page learns what became of it.
        $result = $this->state()->lastResult();
        $this->assertFalse($result['success']);
        $this->assertSame('request_expired', $result['error']);
        $failed = ActivityLog::where('action', SecurityEvent::UPDATE_FAILED->value)->sole();
        $this->assertSame('request_expired', $failed->properties['reason']);
        $this->assertSame($this->admin->id, $failed->properties['requested_by']);
    }

    public function test_a_fresh_request_is_not_withdrawn(): void
    {
        $service = $this->service();
        $service->requestUpdate($this->admin->id, 'secret-for-the-test');
        $this->travel(UpdateService::STALE_REQUEST_SECONDS - 10)->seconds();
        $this->actingAs($this->admin);

        $this->getJson(route('admin.update.status'))->assertJson(['record' => ['phase' => 'requested']]);
        $this->assertNull($service->interruptedOperation());
        $this->assertSame('update_requested', $service->update()['error'] ?? null);
        $this->assertSame('update_requested', $service->requestUpdate($this->admin->id, 'another')['error'] ?? null);

        $this->assertSame('requested', $this->state()->read()['phase']);
        $this->assertSame('secret-for-the-test', $this->state()->requestSecret());
    }

    public function test_the_updates_page_shows_a_waiting_request_that_its_withdraw_button_removes(): void
    {
        $service = $this->service();
        $this->actingAs($this->admin);
        $this->get(route('admin.update.index'))->assertInertia(fn ($page) => $page->where('waitingUpdate', null));

        $this->freezeSecond();
        $service->requestUpdate($this->admin->id, 'secret-for-the-test');
        $this->travel(200)->seconds();

        $this->get(route('admin.update.index'))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('waitingUpdate.age_seconds', 200)
                ->where('waitingUpdate.requested_by', 'Admin')
                ->where('waitingUpdate.pickup_seconds', UpdateService::PICKUP_SECONDS));

        // The page's Withdraw button.
        $this->postJson(route('admin.update.withdraw'))->assertOk()->assertJson(['withdrawn' => true]);
        $this->assertNull($this->state()->read());
        $this->assertFileDoesNotExist($this->secretFile());
        $this->get(route('admin.update.index'))->assertInertia(fn ($page) => $page->where('waitingUpdate', null));
    }

    public function test_a_requested_update_whose_secret_cannot_be_read_is_not_started(): void
    {
        $files = Mockery::mock(FileUpdateService::class);
        $files->shouldReceive('downloadRelease')->never();
        $files->shouldReceive('installRelease')->never();
        $service = $this->service($files);
        $service->requestUpdate($this->admin->id, 'secret-for-the-test');
        File::delete($this->secretFile());
        $commands = [];
        Events::listen(CommandStarting::class, function (CommandStarting $event) use (&$commands): void {
            $commands[] = $event->command;
        });

        $this->artisan('app:update', ['--run-requested' => true])->assertExitCode(UpdateCommand::REFUSED);

        $this->assertNotContains('down', $commands);
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertNull($this->state()->read());
        $result = $this->state()->lastResult();
        $this->assertFalse($result['success']);
        $this->assertSame('request_secret_missing', $result['error']);
        $failed = ActivityLog::where('action', SecurityEvent::UPDATE_FAILED->value)->sole();
        $this->assertSame($this->admin->id, $failed->properties['requested_by']);
        $this->assertSame('request_secret_missing', $failed->properties['reason']);
    }

    public function test_when_the_scheduler_runs_as_another_user_the_update_runs_in_the_request(): void
    {
        $service = $this->service();
        $health = Mockery::mock(SchedulerHealth::class)->makePartial();
        $health->shouldReceive('processUser')->andReturn('1001');
        $this->app->instance(SchedulerHealth::class, $health);
        $health->beat();
        Cache::forever(SchedulerHealth::PROCESS_USER_KEY, '0');
        $service->shouldReceive('update')->once()->andReturn(['success' => true, 'message' => 'Update completed successfully']);
        $service->shouldNotReceive('requestUpdate');

        $this->actingAs($this->admin)->postJson(route('admin.update.perform'))->assertOk()->assertJsonMissing(['handed_off' => true]);
    }

    public function test_when_the_scheduler_runs_as_the_web_user_the_update_is_handed_off(): void
    {
        $this->service();
        $health = Mockery::mock(SchedulerHealth::class)->makePartial();
        $health->shouldReceive('processUser')->andReturn('1001');
        $this->app->instance(SchedulerHealth::class, $health);
        $health->beat();

        $this->assertSame('1001', Cache::get(SchedulerHealth::PROCESS_USER_KEY));
        $this->actingAs($this->admin)->postJson(route('admin.update.perform'))->assertOk()->assertJson(['handed_off' => true]);
    }

    public function test_a_status_probe_holding_the_run_lock_for_a_moment_does_not_refuse_a_run(): void
    {
        /** @var UpdateState&MockInterface $state */
        $state = Mockery::mock(UpdateState::class, [$this->root.'/update-state.json', $this->root.'/temp/update.lock'])->makePartial();
        // A status poll has the run lock at the first try.
        $state->shouldReceive('acquireRunLock')->once()->andReturnFalse();
        $state->shouldReceive('acquireRunLock')->passthru();
        $service = $this->service(null, $state);

        $this->assertTrue($service->requestUpdate($this->admin->id, 'secret-for-the-test')['handed_off'] ?? false);
    }

    public function test_a_new_request_does_not_show_the_progress_of_the_last_run(): void
    {
        $service = $this->service();
        $this->state()->startProgress();
        $this->state()->appendProgress('Update completed successfully!');

        $service->requestUpdate($this->admin->id, 'secret-for-the-test');

        $this->assertSame([], $this->state()->progress());
    }

    public function test_recovering_a_waiting_request_just_withdraws_it(): void
    {
        $files = Mockery::mock(FileUpdateService::class);
        $files->shouldReceive('replaceFiles')->never();
        $files->shouldReceive('downloadRelease')->never();
        $this->service($files)->requestUpdate($this->admin->id, 'secret-for-the-test');

        $this->artisan('app:update', ['--recover' => true])->assertExitCode(0);

        $this->assertNull($this->state()->read());
        $this->assertFileDoesNotExist($this->secretFile());
        $this->assertFalse(app()->isDownForMaintenance());
    }
}
