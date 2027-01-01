<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * A queued import's memory does not grow with its rows: a 50,000-row order
 * or product file, CSV or XLSX, imports under a 192 MB limit, using about
 * what a 10,000-row one does.
 *
 * Creating 60,000 rows through the services is slow: each case takes many
 * minutes. Run it with --group memory.
 */
#[Group('memory')]
final class LargeImportMemoryTest extends TestCase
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

    public static function imports(): array
    {
        return [
            'orders from CSV' => ['orders', 'Csv'],
            'orders from XLSX' => ['orders', 'Xlsx'],
            'products from CSV' => ['products', 'Csv'],
            'products from XLSX' => ['products', 'Xlsx'],
        ];
    }

    #[DataProvider('imports')]
    public function test_a_50k_row_import_finishes_within_192_mb_and_memory_stays_flat(string $kind, string $format): void
    {
        $small = $this->import($kind, $format, 10000);
        $large = $this->import($kind, $format, 50000);

        foreach ([$small, $large] as $run) {
            $this->assertSame('completed', $run['status']);
            $this->assertSame(0, $run['errors']);
            // Orders: ten lines each. Products: one per row.
            $this->assertSame($kind === 'orders' ? $run['rows'] / 10 : $run['rows'], $run['imported']);
            $this->assertSame($run['rows'], $run['made']);
        }

        // Five times the rows, about the same memory: what still grows is a
        // few bytes per order or SKU (the index of each order's rows, the
        // SKUs already seen), not the rows themselves.
        $this->assertLessThanOrEqual($small['import_peak_mb'] + 16, $large['import_peak_mb'], json_encode([$small, $large]));
    }

    /**
     * @return array{status: string, rows: int, imported: int, errors: int, made: int, import_peak_mb: float}
     */
    private function import(string $kind, string $format, int $rows): array
    {
        $directory = $this->directories[] = storage_path('framework/testing/import-memory-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($directory);

        $process = new Process(
            [PHP_BINARY, '-d', 'memory_limit=192M', base_path('tests/Support/import_memory_proof.php'), $directory, $kind, $format, (string) $rows],
            base_path(),
        );
        $process->setTimeout(null);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());

        // The peaks, for the record.
        fwrite(STDERR, $process->getOutput());

        return json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
    }
}
