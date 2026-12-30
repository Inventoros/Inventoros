<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Stock\Models\InventoryResetRun;
use App\Models\ActivityLog;
use App\Models\Auth\Organization;
use App\Services\Update\BackgroundWork;
use App\Services\Update\BackupService;
use App\Services\Update\FileUpdateService;
use App\Services\Update\GitHubReleaseService;
use App\Services\Update\UpdateState;
use App\Services\UpdateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;
use ZipArchive;

/**
 * An update or a manual restore waits for the background jobs that are
 * running when maintenance mode starts, and is refused (with nothing
 * changed) when they do not finish in time.
 */
final class UpdateDrainTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://github.com/Inventoros/Inventoros/releases/download/v9.9.9/x.zip';

    private string $root;

    /** @var list<int> */
    private array $sleeps = [];

    /** Called on each wait, after it is recorded. */
    private ?\Closure $onSleep = null;

    private MockInterface $backups;

    private MockInterface $files;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = storage_path('framework/testing/update_drain_'.uniqid());
        File::ensureDirectoryExists($this->root.'/temp');

        $this->app->instance(BackgroundWork::class, new BackgroundWork(function (int $seconds): void {
            $this->sleeps[] = $seconds;
            $this->travel($seconds)->seconds();
            if ($this->onSleep !== null) {
                ($this->onSleep)();
            }
        }));
        config(['update.drain_seconds' => 120]);

        // down and up really change maintenance mode.
        Artisan::shouldReceive('call')->andReturnUsing(function (string $command) {
            if ($command === 'down') {
                app()->maintenanceMode()->activate(['secret' => null, 'retry' => null, 'status' => 503, 'template' => null, 'redirect' => null, 'refresh' => null, 'except' => []]);
            }
            if ($command === 'up') {
                app()->maintenanceMode()->deactivate();
            }

            return 0;
        })->byDefault();

        $this->backups = Mockery::mock(BackupService::class);
        $this->backups->shouldReceive('lastDatabaseBackupMethod')->andReturn('php-dump');
        $this->files = Mockery::mock(FileUpdateService::class);
        $this->files->shouldReceive('downloadRelease')->andReturn($this->root.'/temp/update.zip');
        $this->files->shouldReceive('verifyArchiveSignature');
        $this->files->shouldReceive('extractZip')->andReturn($this->root.'/temp/extracted');
        $this->files->shouldReceive('validateRelease')->andReturn(['version' => '9.9.9']);
        $this->files->shouldReceive('cleanup');
        $this->files->shouldReceive('getTempPath')->andReturn($this->root.'/temp');
        $this->files->shouldReceive('unrestorablePaths')->andReturn([]);
        $this->files->shouldReceive('removeStagedCopies')->andReturn([]);
        $this->files->shouldReceive('removeTempArtifacts')->andReturn(['removed' => [], 'failed' => [], 'bytes' => 0]);
        $this->backups->shouldReceive('removeStrayDatabaseDumps')->andReturn([]);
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

    private function reservedJob(int $secondsAgo, string $queue = 'default'): int
    {
        return (int) DB::table('jobs')->insertGetId([
            'queue' => $queue,
            'payload' => '{}',
            'attempts' => 1,
            'reserved_at' => now()->getTimestamp() - $secondsAgo,
            'available_at' => now()->getTimestamp() - $secondsAgo,
            'created_at' => now()->getTimestamp() - $secondsAgo,
        ]);
    }

    private function resetRun(string $status, int $secondsAgo): InventoryResetRun
    {
        $organization = Organization::create(['name' => 'Org '.uniqid(), 'currency' => 'USD', 'timezone' => 'UTC']);

        $run = new InventoryResetRun([
            'public_id' => (string) Str::uuid(),
            'organization_id' => $organization->id,
            'status' => $status,
            'signature' => str_repeat('a', 64),
            'reason' => 'Year end',
            'counts' => [],
        ]);
        $run->timestamps = false;
        $run->created_at = $run->updated_at = now()->subSeconds($secondsAgo);
        $run->save();

        return $run;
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

    public function test_an_update_is_refused_while_a_job_is_running_and_nothing_is_changed(): void
    {
        config(['update.drain_seconds' => 12]);
        // Console runs are recorded in the installation's first organization.
        Organization::create(['name' => 'Install Owner', 'currency' => 'USD', 'timezone' => 'UTC']);
        $this->reservedJob(0);
        $this->backups->shouldReceive('createBackup')->never();
        $this->files->shouldReceive('installRelease')->never();

        $result = $this->service()->update(self::URL);

        $this->assertFalse($result['success']);
        $this->assertSame('jobs_running', $result['error']);
        $this->assertSame('1 background job is still running; try again in a few minutes.', $result['message']);
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertNull($this->state()->read());
        $this->assertFalse($this->state()->isRunning());
        // Checked every five seconds for up to twelve.
        $this->assertSame([5, 5, 2], $this->sleeps);
        $this->assertSame('jobs_running', $this->state()->lastResult()['error']);
        $this->assertSame(1, ActivityLog::where('action', SecurityEvent::UPDATE_FAILED->value)->count());
    }

    public function test_a_reservation_older_than_the_queues_retry_after_does_not_block(): void
    {
        // Left by a killed worker: the queue retries it anyway.
        $this->reservedJob((int) config('queue.connections.database.retry_after') + 1);
        $this->reservedJob(1201, 'inventory-resets');
        $this->backups->shouldReceive('createBackup')->once()->andReturn($this->root.'/backup_pre-update_1.zip');
        $this->files->shouldReceive('installRelease')->once();
        $this->files->shouldReceive('writeVersion')->once();

        $result = $this->service()->update(self::URL);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame([], $this->sleeps);
    }

    public function test_each_queue_has_its_own_retry_after(): void
    {
        // A reset job reserved 700 s ago is still within its 1200 s.
        config(['update.drain_seconds' => 0]);
        $this->reservedJob(700, 'inventory-resets');

        $this->assertSame(1, app(BackgroundWork::class)->runningCount());
    }

    public function test_the_update_goes_ahead_once_the_running_job_finishes(): void
    {
        $job = $this->reservedJob(0);
        $this->onSleep = fn () => DB::table('jobs')->where('id', $job)->delete();
        $this->backups->shouldReceive('createBackup')->once()->andReturn($this->root.'/backup_pre-update_1.zip');
        $this->files->shouldReceive('installRelease')->once();
        $this->files->shouldReceive('writeVersion')->once();

        $this->assertTrue($this->service()->update(self::URL)['success']);
        $this->assertSame([5], $this->sleeps);
    }

    public function test_with_no_wait_configured_the_jobs_are_checked_once(): void
    {
        config(['update.drain_seconds' => 0]);
        $this->reservedJob(0);
        $this->backups->shouldReceive('createBackup')->never();

        $this->assertSame('jobs_running', $this->service()->update(self::URL)['error']);
        $this->assertSame([], $this->sleeps);
    }

    public function test_a_running_inventory_reset_blocks_only_while_it_is_recent(): void
    {
        config(['update.drain_seconds' => 0]);
        $stale = $this->resetRun('running', 1201);
        $this->resetRun('pending', 0);

        $this->assertSame(0, app(BackgroundWork::class)->runningCount());

        $stale->delete();
        $this->resetRun('running', 30);

        $this->assertSame(1, app(BackgroundWork::class)->runningCount());
    }

    public function test_a_manual_restore_is_refused_the_same_way(): void
    {
        config(['update.drain_seconds' => 0]);
        $this->reservedJob(0);
        $this->files->shouldReceive('replaceFiles')->never();
        $this->backups->shouldReceive('restoreDatabase')->never();

        $result = $this->service()->restoreFromBackup($this->backupZip());

        $this->assertFalse($result['success']);
        $this->assertSame('jobs_running', $result['error']);
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertNull($this->state()->read());
    }

    public function test_the_rollback_of_a_failed_update_never_waits_for_jobs(): void
    {
        $this->backups->shouldReceive('createBackup')->once()->andReturn($this->backupZip());
        // A job starts after the check (a worker that ignores maintenance).
        $this->files->shouldReceive('installRelease')->once()->andReturnUsing(function () {
            $this->reservedJob(0);

            throw new \RuntimeException('disk full');
        });
        $this->files->shouldReceive('replaceFiles')->once();
        $this->backups->shouldReceive('restoreDatabase')->once()->andReturn('php-dump');

        $result = $this->service()->update(self::URL);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('previous version was restored', $result['message']);
        $this->assertSame([], $this->sleeps);
        $this->assertFalse(app()->isDownForMaintenance());
    }

    public function test_a_recovery_never_waits_for_jobs(): void
    {
        $this->reservedJob(0);
        $this->state()->begin('update', 'migrate', $this->backupZip(), '3.2.7', '3.3.0');
        app()->maintenanceMode()->activate(['secret' => null, 'retry' => null, 'status' => 503, 'template' => null, 'redirect' => null, 'refresh' => null, 'except' => []]);
        $this->files->shouldReceive('replaceFiles')->once();
        $this->backups->shouldReceive('restoreDatabase')->once()->andReturn('php-dump');

        $result = $this->service()->recover();

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame([], $this->sleeps);
    }

    public function test_jobs_on_another_driver_cannot_be_counted_so_the_update_warns_and_goes_ahead(): void
    {
        config(['queue.default' => 'redis']);
        $this->backups->shouldReceive('createBackup')->once()->andReturn($this->root.'/backup_pre-update_1.zip');
        $this->files->shouldReceive('installRelease')->once();
        $this->files->shouldReceive('writeVersion')->once();

        $result = $this->service()->update(self::URL);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertCount(1, $result['warnings']);
        $this->assertStringContainsString('redis', $result['warnings'][0]);
    }

    public function test_a_manual_restore_reports_jobs_it_could_not_count(): void
    {
        config(['queue.default' => 'redis']);
        $this->files->shouldReceive('replaceFiles')->once();
        $this->backups->shouldReceive('restoreDatabase')->once()->andReturn('php-dump');

        $result = $this->service()->restoreFromBackup($this->backupZip());

        $this->assertTrue($result['success'], $result['message']);
        $this->assertCount(1, $result['warnings']);
        $this->assertStringContainsString('redis', $result['warnings'][0]);
    }
}
