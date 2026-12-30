<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Reporting\Exports\StreamingXlsxWriter;
use App\Domains\Reporting\Models\DataExport;
use App\Jobs\GenerateDataExportJob;
use App\Jobs\ProcessOrderImportJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * An export or import that times out or kills its worker reaches the user after
 * one try instead of being repeated.
 */
class StuckBackgroundJobsTest extends TestCase
{
    use RefreshDatabase;

    public function test_exports_and_order_imports_fail_on_the_first_timeout_or_exception(): void
    {
        $jobs = [new GenerateDataExportJob(1), new ProcessOrderImportJob(1, 1, 'local', 'x.csv', false)];

        foreach ($jobs as $job) {
            $this->assertTrue($job->failOnTimeout, $job::class);
            $this->assertSame(1, $job->maxExceptions, $job::class);
        }
    }

    public function test_an_export_whose_worker_was_killed_fails_on_the_next_attempt(): void
    {
        $export = $this->export('processing');
        $this->mock(StreamingXlsxWriter::class)->shouldReceive('store')->never();

        $this->work($export, attemptsAlreadyMade: 1);

        $export->refresh();
        $this->assertSame('failed', $export->status);
        $this->assertStringContainsString('ran out of memory or was stopped', (string) $export->error);
        $this->assertDatabaseHas('notifications', ['user_id' => $export->user_id, 'type' => 'export_failed']);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    public function test_a_later_attempt_that_never_started_the_export_still_runs(): void
    {
        Storage::fake('local');
        $export = $this->export('pending');

        $this->work($export, attemptsAlreadyMade: 1);

        $this->assertSame('completed', $export->fresh()->status);
    }

    public function test_an_export_that_throws_is_not_tried_again(): void
    {
        $export = $this->export('pending');
        $this->mock(StreamingXlsxWriter::class)->shouldReceive('store')->once()->andThrow(new RuntimeException('Disk full.'));

        $this->work($export, attemptsAlreadyMade: 0);

        $this->assertSame('failed', $export->fresh()->status);
        $this->assertSame('Disk full.', $export->fresh()->error);
        $this->assertDatabaseCount('jobs', 0);
    }

    private function export(string $status): DataExport
    {
        $organization = Organization::create([
            'name' => 'Stuck Org', 'email' => 'stuck@org.test', 'currency' => 'USD', 'timezone' => 'UTC',
        ]);
        $user = User::create([
            'name' => 'Exporter', 'email' => 'exporter@stuck.test', 'password' => 'password',
            'organization_id' => $organization->id, 'role' => 'admin',
        ]);

        return DataExport::create([
            'organization_id' => $organization->id, 'user_id' => $user->id, 'type' => 'products',
            'filename' => 'products.xlsx', 'disk' => 'local', 'path' => 'exports/products.xlsx',
            'filters' => [], 'status' => $status, 'row_count' => 0,
        ]);
    }

    /**
     * Queue the export on the database queue and let a worker take it, as if
     * earlier workers had already reserved it the given number of times.
     */
    private function work(DataExport $export, int $attemptsAlreadyMade): void
    {
        GenerateDataExportJob::dispatch($export->id)->onConnection('database');
        DB::table('jobs')->update(['attempts' => $attemptsAlreadyMade]);

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 3]);
    }
}
