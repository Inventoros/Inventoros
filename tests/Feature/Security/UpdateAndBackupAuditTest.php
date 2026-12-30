<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Enums\SecurityEvent;
use App\Models\ActivityLog;
use App\Models\Auth\Organization;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\Update\BackupService;
use App\Services\Update\FileUpdateService;
use App\Services\Update\GitHubReleaseService;
use App\Services\Update\UpdateSecurityEvents;
use App\Services\Update\UpdateState;
use App\Services\UpdateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Updates, backups and restores are recorded in the security log with the
 * administrator who ran them, or with no user when they ran from the
 * console. Nothing secret (the maintenance bypass link) is recorded.
 */
class UpdateAndBackupAuditTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        $this->organization = Organization::create(['name' => 'Install Owner', 'email' => 'owner@example.com']);
        $this->admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
            'role' => 'admin',
        ]);
        $role = Role::firstOrCreate(
            ['slug' => 'system-administrator'],
            ['name' => 'Administrator', 'is_system' => true, 'permissions' => ['manage_organization']],
        );
        $this->admin->roles()->syncWithoutDetaching([$role->id]);

        $this->root = storage_path('framework/testing/update_audit_'.uniqid());
        File::ensureDirectoryExists($this->root.'/temp');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        Mockery::close();

        parent::tearDown();
    }

    /**
     * @return Collection<int, ActivityLog>
     */
    private function logs(SecurityEvent $event): Collection
    {
        return ActivityLog::where('category', SecurityEvent::CATEGORY)->where('action', $event->value)->get();
    }

    /**
     * An UpdateService over mocked release, backup and file services whose
     * subprocess steps do nothing.
     *
     * @return array{0: UpdateService&MockInterface, 1: BackupService&MockInterface, 2: FileUpdateService&MockInterface}
     */
    private function service(): array
    {
        Artisan::shouldReceive('call')->andReturn(0)->byDefault();

        $backups = Mockery::mock(BackupService::class);
        $files = Mockery::mock(FileUpdateService::class);
        $files->shouldReceive('getTempPath')->andReturn($this->root.'/temp');
        $files->shouldReceive('removeTempArtifacts')->andReturn(['removed' => [], 'failed' => [], 'bytes' => 0]);
        $files->shouldReceive('removeStagedCopies')->andReturn([]);
        $files->shouldReceive('cleanup')->andReturnNull();

        $state = new UpdateState($this->root.'/update-state.json', $this->root.'/temp/update.lock');

        /** @var UpdateService&MockInterface $service */
        $service = Mockery::mock(UpdateService::class, [Mockery::mock(GitHubReleaseService::class), $backups, $files, $state])
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('artisan')->andReturnNull()->byDefault();
        $service->shouldReceive('assertEnoughDiskSpace')->andReturnNull()->byDefault();

        return [$service, $backups, $files];
    }

    /**
     * @param  FileUpdateService&MockInterface  $files
     */
    private function expectPackage(MockInterface $files): void
    {
        $files->shouldReceive('downloadRelease')->andReturn($this->root.'/temp/update.zip');
        $files->shouldReceive('verifyArchiveSignature');
        $files->shouldReceive('extractZip')->andReturn($this->root.'/temp/extracted');
        $files->shouldReceive('validateRelease')->andReturn(['version' => '9.9.9', 'layout' => 'cpanel-v1']);
    }

    private const DOWNLOAD = 'https://github.com/Inventoros/Inventoros/releases/download/v9.9.9/inventoros-9.9.9.zip';

    public function test_an_update_records_who_started_it_and_that_it_finished(): void
    {
        [$service, $backups, $files] = $this->service();
        $this->expectPackage($files);
        $backups->shouldReceive('createBackup')->andReturn($this->root.'/backup_before_update.zip');
        $backups->shouldReceive('lastDatabaseBackupMethod')->andReturn('sqlite-snapshot');
        $files->shouldReceive('installRelease');
        $files->shouldReceive('writeVersion');

        $this->actingAs($this->admin);
        $result = $service->update(self::DOWNLOAD, null, 'bypass-secret-value');

        $this->assertTrue($result['success']);

        $started = $this->logs(SecurityEvent::UPDATE_STARTED);
        $this->assertCount(1, $started);
        $this->assertSame($this->admin->id, $started[0]->user_id);
        $this->assertSame($this->organization->id, $started[0]->organization_id);
        $this->assertSame($service->getCurrentVersion(), $started[0]->properties['from_version']);

        $finished = $this->logs(SecurityEvent::UPDATE_FINISHED);
        $this->assertCount(1, $finished);
        $this->assertSame($this->admin->id, $finished[0]->user_id);
        $this->assertSame('9.9.9', $finished[0]->properties['to_version']);
        $this->assertSame('backup_before_update.zip', $finished[0]->properties['backup']);

        $this->assertCount(0, $this->logs(SecurityEvent::UPDATE_FAILED));
        $this->assertStringNotContainsString('bypass-secret-value', ActivityLog::all()->toJson());
    }

    public function test_a_failed_update_records_the_failure_and_the_rollback(): void
    {
        [$service, $backups, $files] = $this->service();
        $this->expectPackage($files);
        $backups->shouldReceive('createBackup')->andReturn($this->root.'/backup_before_update.zip');
        $backups->shouldReceive('lastDatabaseBackupMethod')->andReturn('sqlite-snapshot');
        $files->shouldReceive('installRelease')->andThrow(new \RuntimeException('disk full'));
        $service->shouldReceive('restoreFromBackup')->once()->andReturn(['success' => true, 'message' => 'Backup restored successfully']);

        $this->actingAs($this->admin);
        $result = $service->update(self::DOWNLOAD);

        $this->assertFalse($result['success']);
        $this->assertCount(1, $this->logs(SecurityEvent::UPDATE_STARTED));
        $this->assertCount(0, $this->logs(SecurityEvent::UPDATE_FINISHED));

        $failed = $this->logs(SecurityEvent::UPDATE_FAILED);
        $this->assertCount(1, $failed);
        $this->assertSame($this->admin->id, $failed[0]->user_id);
        $this->assertSame('9.9.9', $failed[0]->properties['to_version']);
        $this->assertTrue($failed[0]->properties['rolled_back']);
        $this->assertStringContainsString('disk full', $failed[0]->properties['error']);
    }

    public function test_an_update_refused_because_another_is_running_records_nothing(): void
    {
        [$service] = $this->service();
        // A live update holds both the cache lock and the run lock.
        $lock = Cache::lock(UpdateService::LOCK, 60);
        $lock->get();
        $running = new UpdateState($this->root.'/update-state.json', $this->root.'/temp/update.lock');
        $this->assertTrue($running->acquireRunLock());

        try {
            $this->actingAs($this->admin);
            $this->assertFalse($service->update(self::DOWNLOAD)['success']);
        } finally {
            $running->releaseRunLock();
            $lock->release();
        }

        $this->assertCount(0, $this->logs(SecurityEvent::UPDATE_STARTED));
        $this->assertCount(0, $this->logs(SecurityEvent::UPDATE_FAILED));
    }

    public function test_an_update_from_the_console_is_recorded_without_a_user(): void
    {
        [$service, $backups, $files] = $this->service();
        $files->shouldReceive('downloadRelease')->andThrow(new \RuntimeException('network down'));

        $service->update(self::DOWNLOAD);

        $started = $this->logs(SecurityEvent::UPDATE_STARTED);
        $this->assertCount(1, $started);
        $this->assertNull($started[0]->user_id);
        $this->assertSame($this->organization->id, $started[0]->organization_id);
        $this->assertSame('console', $started[0]->properties['via']);

        $failed = $this->logs(SecurityEvent::UPDATE_FAILED);
        $this->assertCount(1, $failed);
        $this->assertNull($failed[0]->user_id);
        $this->assertFalse($failed[0]->properties['rolled_back']);
    }

    public function test_creating_a_backup_on_the_updates_page_is_recorded(): void
    {
        $this->mock(BackupService::class, function ($mock) {
            $mock->shouldReceive('createBackup')->once()->andReturn('/var/backups/backup_2026-12-27_120000.zip');
            $mock->shouldReceive('lastDatabaseBackupMethod')->andReturn('pg_dump');
        });

        $this->actingAs($this->admin)->postJson(route('admin.update.backup'))->assertOk();

        $logs = $this->logs(SecurityEvent::BACKUP_CREATED);
        $this->assertCount(1, $logs);
        $this->assertSame($this->admin->id, $logs[0]->user_id);
        $this->assertSame($this->organization->id, $logs[0]->organization_id);
        $this->assertSame('backup_2026-12-27_120000.zip', $logs[0]->properties['backup']);
        $this->assertSame('pg_dump', $logs[0]->properties['database_method']);
        $this->assertSame('web', $logs[0]->properties['via']);
    }

    public function test_creating_a_backup_from_the_console_is_recorded_without_a_user(): void
    {
        $this->mock(BackupService::class, function ($mock) {
            $mock->shouldReceive('createBackup')->once()->andReturn('/var/backups/backup_console.zip');
            $mock->shouldReceive('lastDatabaseBackupMethod')->andReturn('sqlite-snapshot');
        });

        $this->artisan('app:update', ['--backup' => true])->assertSuccessful();

        $logs = $this->logs(SecurityEvent::BACKUP_CREATED);
        $this->assertCount(1, $logs);
        $this->assertNull($logs[0]->user_id);
        $this->assertSame($this->organization->id, $logs[0]->organization_id);
        $this->assertSame('backup_console.zip', $logs[0]->properties['backup']);
        $this->assertSame('console', $logs[0]->properties['via']);
    }

    public function test_a_restore_is_recorded_after_the_database_is_put_back(): void
    {
        [$service] = $this->service();
        $service->shouldReceive('performRestore')->once()->andReturn(['success' => true, 'message' => 'Backup restored successfully']);

        $this->actingAs($this->admin);
        $this->assertTrue($service->restoreFromBackup($this->root.'/backup_restore_me.zip', 'bypass-secret-value')['success']);

        $logs = $this->logs(SecurityEvent::BACKUP_RESTORED);
        $this->assertCount(1, $logs);
        $this->assertSame($this->admin->id, $logs[0]->user_id);
        $this->assertSame('backup_restore_me.zip', $logs[0]->properties['backup']);
        $this->assertStringNotContainsString('bypass-secret-value', ActivityLog::all()->toJson());
    }

    public function test_a_restore_is_copied_to_the_application_log_with_who_ran_it(): void
    {
        [$service] = $this->service();
        $service->shouldReceive('performRestore')->once()->andReturn(['success' => true, 'message' => 'Backup restored successfully']);
        Log::spy();

        $this->actingAs($this->admin);
        $service->restoreFromBackup($this->root.'/backup_restore_me.zip', 'bypass-secret-value');

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context = []) => ($context['event'] ?? null) === 'backup.restored'
            && ($context['actor_id'] ?? null) === $this->admin->id
            && ($context['actor_email'] ?? null) === 'admin@example.com'
            && ($context['actor_name'] ?? null) === 'Admin'
            && ($context['properties']['backup'] ?? null) === 'backup_restore_me.zip'
            && ! str_contains((string) json_encode($context), 'bypass-secret-value'));

        $properties = $this->logs(SecurityEvent::BACKUP_RESTORED)->sole()->properties;
        $this->assertSame($this->admin->id, $properties['actor_id']);
        $this->assertSame('admin@example.com', $properties['actor_email']);
        $this->assertSame('Admin', $properties['actor_name']);
    }

    public function test_a_restore_from_the_console_records_the_operating_system_user_and_host(): void
    {
        [$service] = $this->service();
        $service->shouldReceive('performRestore')->once()->andReturn(['success' => true, 'message' => 'Backup restored successfully']);
        Log::spy();

        $service->restoreFromBackup($this->root.'/backup_restore_me.zip');

        $properties = $this->logs(SecurityEvent::BACKUP_RESTORED)->sole()->properties;
        $this->assertNotEmpty($properties['os_user'] ?? null);
        $this->assertSame(gethostname(), $properties['host'] ?? null);
        $this->assertArrayNotHasKey('actor_email', $properties);

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context = []) => ($context['event'] ?? null) === 'backup.restored'
            && ($context['os_user'] ?? null) === $properties['os_user']
            && ($context['host'] ?? null) === $properties['host']);
    }

    public function test_a_failed_restore_is_recorded(): void
    {
        [$service] = $this->service();
        $service->shouldReceive('performRestore')->once()->andReturn(['success' => false, 'message' => 'Restore failed: Could not open backup file', 'error' => 'Could not open backup file']);

        $this->actingAs($this->admin);
        $service->restoreFromBackup($this->root.'/backup_broken.zip');

        $this->assertCount(0, $this->logs(SecurityEvent::BACKUP_RESTORED));
        $logs = $this->logs(SecurityEvent::BACKUP_RESTORE_FAILED);
        $this->assertCount(1, $logs);
        $this->assertSame('backup_broken.zip', $logs[0]->properties['backup']);
        $this->assertStringContainsString('Could not open backup file', $logs[0]->properties['error']);
    }

    public function test_a_recovery_that_puts_back_a_backup_is_recorded_as_a_restore(): void
    {
        [$service] = $this->service();
        (new UpdateState($this->root.'/update-state.json', $this->root.'/temp/update.lock'))
            ->begin('update', 'install', $this->root.'/backup_interrupted.zip', '3.1.4', '9.9.9');
        $service->shouldReceive('performRestore')->once()->andReturn(['success' => true, 'message' => 'Backup restored successfully']);
        app()->maintenanceMode()->activate(['secret' => null, 'retry' => null, 'status' => 503, 'template' => null, 'redirect' => null, 'refresh' => null, 'except' => []]);

        try {
            $this->actingAs($this->admin);
            $this->assertTrue($service->recover()['recovered']);
        } finally {
            app()->maintenanceMode()->deactivate();
        }

        $logs = $this->logs(SecurityEvent::BACKUP_RESTORED);
        $this->assertCount(1, $logs);
        $this->assertSame($this->admin->id, $logs[0]->user_id);
        $this->assertSame('backup_interrupted.zip', $logs[0]->properties['backup']);
        $this->assertSame('update', $logs[0]->properties['recovered_operation']);
    }

    public function test_a_failure_is_recorded_without_server_paths(): void
    {
        [$service, $backups, $files] = $this->service();
        $this->expectPackage($files);
        $backupPath = storage_path('app/backups/backup_before_update.zip');
        $backups->shouldReceive('createBackup')->andReturn($backupPath);
        $backups->shouldReceive('lastDatabaseBackupMethod')->andReturn('sqlite-snapshot');
        $files->shouldReceive('installRelease')->andThrow(new \RuntimeException('Could not write '.base_path('public/index.php')));
        $service->shouldReceive('restoreFromBackup')->once()->andReturn(['success' => false, 'message' => 'Restore failed: Could not open '.$backupPath]);

        $this->actingAs($this->admin);
        $service->update(self::DOWNLOAD);

        $failed = $this->logs(SecurityEvent::UPDATE_FAILED)->first();
        $this->assertNotNull($failed);
        $this->assertSame('RuntimeException', $failed->properties['error_class']);
        $this->assertStringContainsString('public', $failed->properties['error']);
        $this->assertStringContainsString('backup_before_update.zip', $failed->properties['error']);
        $this->assertServerPathsAbsent($failed->properties);
    }

    public function test_a_failed_restore_is_recorded_without_server_paths(): void
    {
        [$service] = $this->service();
        $path = storage_path('app/backups/backup_broken.zip');
        $service->shouldReceive('performRestore')->once()->andReturn(['success' => false, 'message' => 'Restore failed: Could not open '.$path, 'error' => 'Could not open '.$path]);

        $this->actingAs($this->admin);
        $service->restoreFromBackup($path);

        $logged = $this->logs(SecurityEvent::BACKUP_RESTORE_FAILED)->first();
        $this->assertNotNull($logged);
        $this->assertStringContainsString('backup_broken.zip', $logged->properties['error']);
        $this->assertServerPathsAbsent($logged->properties);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function assertServerPathsAbsent(array $properties): void
    {
        $text = implode("\n", array_map(fn ($value) => is_scalar($value) ? (string) $value : (string) json_encode($value), $properties));

        foreach ([base_path(), storage_path()] as $path) {
            $this->assertStringNotContainsString(str_replace('\\', '/', $path), str_replace('\\', '/', $text));
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function serverPathMessages(): array
    {
        return [
            'docker: a backup under storage' => ['/app', '/app/storage', 'Restore failed: Could not open /app/storage/app/backups/b.zip', 'Restore failed: Could not open storage/app/backups/b.zip'],
            'docker: a file in the install' => ['/app', '/app/storage', '/app/public/index.php is not writable', 'public/index.php is not writable'],
            'docker: a class name is left alone' => ['/app', '/app/storage', 'Class Illuminate\\Foundation\\Application could not boot', 'Class Illuminate\\Foundation\\Application could not boot'],
            'docker: a longer name is not the install' => ['/app', '/app/storage', 'Sent to /application/x and /apps/y, see "/app/vendor/z"', 'Sent to /application/x and /apps/y, see "vendor/z"'],
            'windows: both separators and drive letter case' => ['C:\\inetpub\\inventoros', 'C:\\inetpub\\inventoros\\storage', 'Cannot write C:\\inetpub\\inventoros\\public\\index.php or c:/inetpub/inventoros/storage/app/temp/x.zip', 'Cannot write public\\index.php or storage/app/temp/x.zip'],
            'storage outside the install' => ['/var/www/inventoros', '/data/storage', 'Missing /data/storage/app/backups/b.zip for /var/www/inventoros/.env', 'Missing storage/app/backups/b.zip for .env'],
        ];
    }

    #[DataProvider('serverPathMessages')]
    public function test_server_paths_are_cut_only_where_a_path_starts(string $base, string $storage, string $message, string $recorded): void
    {
        $this->assertSame($recorded, UpdateSecurityEvents::withoutServerPaths($message, $storage, $base));
    }

    public function test_deleting_a_backup_is_recorded(): void
    {
        $name = 'backup_audit_delete_'.uniqid().'.zip';
        $path = storage_path('app/backups/'.$name);
        File::ensureDirectoryExists(dirname($path));
        File::put($path, 'zip');

        try {
            $this->mock(BackupService::class, fn ($mock) => $mock->shouldReceive('listBackups')->andReturn([['filename' => $name]]));

            $this->actingAs($this->admin)->deleteJson(route('admin.update.backup.delete'), ['backup_file' => $name])->assertOk();
        } finally {
            File::delete($path);
        }

        $logs = $this->logs(SecurityEvent::BACKUP_DELETED);
        $this->assertCount(1, $logs);
        $this->assertSame($this->admin->id, $logs[0]->user_id);
        $this->assertSame($name, $logs[0]->properties['backup']);
    }
}
