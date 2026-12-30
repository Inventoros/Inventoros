<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Maatwebsite\Excel\Cache\BatchCache;
use Maatwebsite\Excel\Cache\CacheManager;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Cells of a large workbook spill to a file cache instead of staying in memory.
 */
class SpreadsheetCellCacheTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = storage_path('framework/testing/excel-cache-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->directory);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_cells_are_batched_into_their_own_file_store(): void
    {
        $this->assertSame('batch', config('excel.cache.driver'));
        $this->assertSame('excel', config('excel.cache.illuminate.store'));
        $this->assertSame('file', config('cache.stores.excel.driver'));
        $this->assertSame(storage_path('framework/cache/excel'), config('cache.stores.excel.path'));
        $this->assertInstanceOf(BatchCache::class, app(CacheManager::class)->driver());
    }

    public function test_the_nightly_prune_deletes_cell_files_older_than_a_day(): void
    {
        config(['cache.stores.excel.path' => $this->directory]);
        // Laravel Excel already built the store while the application booted.
        Cache::forgetDriver('excel');
        Cache::store('excel')->put('stale', 'a', 600);
        $stale = File::allFiles($this->directory)[0]->getPathname();
        touch($stale, now()->subDays(2)->getTimestamp());
        Cache::store('excel')->put('fresh', 'b', 600);

        $this->artisan('exports:prune')->assertSuccessful();

        $this->assertFileDoesNotExist($stale);
        $this->assertSame('b', Cache::store('excel')->get('fresh'));
    }

    public function test_stale_cell_files_are_swept_when_export_retention_is_off(): void
    {
        config(['cache.stores.excel.path' => $this->directory, 'exports.retention_days' => 0]);
        $stale = $this->directory.'/stale';
        File::put($stale, 'x');
        touch($stale, now()->subDays(2)->getTimestamp());

        $this->artisan('exports:prune')->assertSuccessful();

        $this->assertFileDoesNotExist($stale);
    }

    public function test_a_dry_run_keeps_the_cell_files(): void
    {
        config(['cache.stores.excel.path' => $this->directory]);
        $stale = $this->directory.'/stale';
        File::put($stale, 'x');
        touch($stale, now()->subDays(2)->getTimestamp());

        $this->artisan('exports:prune', ['--dry-run' => true])->assertSuccessful();

        $this->assertFileExists($stale);
    }

    #[Group('memory')]
    public function test_a_50k_line_export_finishes_within_192_mb(): void
    {
        $process = new Process(
            [PHP_BINARY, '-d', 'memory_limit=192M', base_path('tests/Support/export_memory_proof.php'), $this->directory, '50000'],
            base_path(),
        );
        $process->setTimeout(5400);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertStringContainsString('completed', $process->getOutput());
    }
}
