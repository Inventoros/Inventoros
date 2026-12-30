<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * A queued export's memory does not grow with its rows: a 50,000-line order
 * export finishes under a 192 MB limit, using no more than a 10,000-line one.
 *
 * Takes a minute or two; run it with --group memory.
 */
#[Group('memory')]
final class LargeExportMemoryTest extends TestCase
{
    /** @var array<int, string> */
    private array $directories = [];

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            File::deleteDirectory($directory);
        }

        parent::tearDown();
    }

    public function test_a_50k_line_export_finishes_within_192_mb_and_memory_stays_flat(): void
    {
        $small = $this->export(10000);
        $large = $this->export(50000);

        foreach ([$small, $large] as $run) {
            $this->assertSame('completed', $run['status']);
            // One row per line, plus the headings.
            $this->assertSame($run['lines'] + 1, $run['rows']);
            $this->assertSame(['Worksheet'], $run['sheets']);
        }

        // Five times the rows: the same memory, give or take PHP's allocation steps.
        $this->assertLessThanOrEqual($small['export_peak_mb'] + 8, $large['export_peak_mb'], json_encode([$small, $large]));
    }

    /**
     * @return array{status: string, lines: int, rows: int, sheets: array<int, string>, export_peak_mb: float}
     */
    private function export(int $lines): array
    {
        $directory = $this->directories[] = storage_path('framework/testing/export-memory-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($directory);

        $process = new Process(
            [PHP_BINARY, '-d', 'memory_limit=192M', base_path('tests/Support/export_memory_proof.php'), $directory, (string) $lines],
            base_path(),
        );
        $process->setTimeout(900);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());

        // The peaks, for the record.
        fwrite(STDERR, $process->getOutput());

        return json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
    }
}
