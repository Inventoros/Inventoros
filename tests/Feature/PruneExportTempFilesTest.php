<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * A killed worker leaves its half-written export and the writer's temp folder
 * behind, or an import's copy of its upload and the reader's temp folder.
 * exports:prune removes them once they are a day old; anything newer may
 * belong to a running export or import.
 */
class PruneExportTempFilesTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = storage_path('framework/testing/export-temp-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->directory);
        config(['excel.temporary_files.local_path' => $this->directory]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_day_old_export_files_and_writer_folders_are_deleted(): void
    {
        $file = $this->file('export-abc.xlsx', days: 2);
        $inside = $this->file('xlsx123.45/xl/worksheets/sheet1.xml', days: 2);
        $this->age('xlsx123.45/xl/worksheets', 2);
        $this->age('xlsx123.45/xl', 2);
        $this->age('xlsx123.45', 2);

        $this->artisan('exports:prune')->assertSuccessful();

        $this->assertFileDoesNotExist($file);
        $this->assertFileDoesNotExist($inside);
        $this->assertDirectoryDoesNotExist($this->directory.'/xlsx123.45');
    }

    public function test_day_old_import_copies_and_reader_folders_are_deleted(): void
    {
        // A copy of an upload from a disk without local paths, and the
        // folder the XLSX reader keeps a large file's shared strings in.
        $copy = $this->file('import-abc.xlsx', days: 2);
        $inside = $this->file('sharedstrings6789/sharedstrings0', days: 2);
        $this->age('sharedstrings6789', 2);
        $newCopy = $this->file('import-new.csv', days: 0);

        $this->artisan('exports:prune')->assertSuccessful();

        $this->assertFileDoesNotExist($copy);
        $this->assertFileDoesNotExist($inside);
        $this->assertDirectoryDoesNotExist($this->directory.'/sharedstrings6789');
        $this->assertFileExists($newCopy);
    }

    public function test_anything_newer_than_a_day_is_left_alone(): void
    {
        $file = $this->file('export-new.xlsx', days: 0);
        // An old folder that a running export is still writing inside.
        $old = $this->file('xlsx9/xl/old.xml', days: 2);
        $new = $this->file('xlsx9/xl/sheet1.xml', days: 0);
        $this->age('xlsx9/xl', 2);
        $this->age('xlsx9', 2);
        // Not ours to delete.
        $other = $this->file('laravel-excel-abc.xlsx', days: 2);

        $this->artisan('exports:prune')->assertSuccessful();

        $this->assertFileExists($file);
        $this->assertFileExists($old);
        $this->assertFileExists($new);
        $this->assertFileExists($other);
    }

    public function test_they_are_swept_when_export_retention_is_off(): void
    {
        config(['exports.retention_days' => 0]);
        $file = $this->file('export-abc.xlsx', days: 2);

        $this->artisan('exports:prune')->assertSuccessful();

        $this->assertFileDoesNotExist($file);
    }

    public function test_a_dry_run_keeps_them(): void
    {
        $file = $this->file('export-abc.xlsx', days: 2);

        $this->artisan('exports:prune', ['--dry-run' => true])->assertSuccessful();

        $this->assertFileExists($file);
    }

    private function file(string $name, int $days): string
    {
        $path = $this->directory.'/'.$name;
        File::ensureDirectoryExists(dirname($path));
        File::put($path, 'x');
        $this->age($name, $days);

        return $path;
    }

    private function age(string $name, int $days): void
    {
        touch($this->directory.'/'.$name, now()->subDays($days)->getTimestamp());
    }
}
