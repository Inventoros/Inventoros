<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Catalog\Support\ProductSpreadsheetValueBinder;
use App\Support\SpreadsheetRowReader;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Maatwebsite\Excel\Concerns\Import;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Events\BeforeImport;
use Maatwebsite\Excel\Excel as Format;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * SpreadsheetRowReader gives the rows Laravel Excel's WithHeadingRow gives,
 * one at a time: same keys, same values, same row numbers.
 */
final class SpreadsheetRowReaderTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = storage_path('framework/testing/row-reader-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->directory);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public static function csvFiles(): array
    {
        $rows = "SKU,Name,Price,,Name,Notes\r\n"
            ."00123,Widget,10.50,x,Second name,\"two\r\nlines\"\r\n"
            .",,,,,\r\n"
            ."\r\n"
            ."A-2,TRUE,1e3,,,=1+1,past the headings\r\n"
            ."A-3,false,-0.5,,,\"quoted, comma\"\r\n"
            ."\r\n\r\n";

        return [
            'comma' => [$rows],
            'UTF-8 BOM' => ["\xEF\xBB\xBF".$rows],
            'semicolons' => [str_replace(',', ';', $rows)],
            'sep= line' => ["sep=|\r\n".str_replace(',', '|', $rows)],
            'tabs' => [str_replace(',', "\t", $rows)],
            'UTF-16LE with BOM' => ["\xFF\xFE".mb_convert_encoding("Name,Price\nCafé,2\n", 'UTF-16LE', 'UTF-8')],
            'Windows-1252' => [mb_convert_encoding("Name,Price\nCaf\u{E9} \u{20AC},2\n", 'Windows-1252', 'UTF-8')],
            'heading only' => ["SKU,Name\n"],
            'empty' => [''],
            'no heading' => ["\nA,B\n"],
            'numeric headings' => ["2024,2025\n1,2\n"],
        ];
    }

    #[DataProvider('csvFiles')]
    public function test_a_csv_streams_the_rows_laravel_excel_reads(string $contents): void
    {
        $path = $this->directory.'/file.csv';
        file_put_contents($path, $contents);

        $this->assertSameRows($path, Format::CSV, new HeadedImport);
    }

    #[DataProvider('csvFiles')]
    public function test_a_csv_read_with_the_product_binder_keeps_carriage_returns_alike(string $contents): void
    {
        $path = $this->directory.'/file.csv';
        file_put_contents($path, $contents);

        $this->assertSameRows($path, Format::CSV, new HeadedProductImport);
    }

    public function test_an_xlsx_streams_the_rows_laravel_excel_reads_on_every_sheet(): void
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $values = [
            ['SKU', 'Order date', 'Price', '', 'Price', 'Flag', 2024],
            ['00123', ['date' => 46027], 10.5, 'x', 11, true, "two\r\nlines"],
            [],
            ['A-2', ['date' => 46027.75], 1000, '', '', false, '=1+1', 'past the headings'],
            ['A-3', ['time' => 0.5], -0.5, '', '', '', '=SUM(C2:C4)'],
            ['A-4', 45000, 12345678901234, '', '', '', '#N/A'],
        ];
        $this->fill($sheet, $values);
        $sheet->getStyle('B9')->getFont()->setBold(true);

        $second = $book->createSheet();
        $second->setTitle('More');
        $this->fill($second, [['Name', 'Qty'], ['Second sheet', 3], [], ['Last', 4]]);

        $book->createSheet()->setTitle('Empty');

        $path = $this->directory.'/file.xlsx';
        (new Xlsx($book))->setPreCalculateFormulas(false)->save($path);
        $book->disconnectWorksheets();

        $this->assertSameRows($path, Format::XLSX, new HeadedImport);
        $this->assertSameRows($path, Format::XLSX, new HeadedProductImport);
    }

    public function test_row_numbers_are_the_rows_of_the_sheet_and_trailing_blank_rows_are_left_out(): void
    {
        $path = $this->directory.'/file.csv';
        file_put_contents($path, "a,b\n1,2\n\n3,4\n,\n\n");

        $rows = iterator_to_array((function () use ($path) {
            foreach ((new SpreadsheetRowReader)->rows($path, Format::CSV) as [$sheet, $number, $cells]) {
                yield $number => $cells;
            }
        })());

        $this->assertSame([
            2 => ['a' => 1, 'b' => 2],
            3 => ['a' => null, 'b' => null],
            4 => ['a' => 3, 'b' => 4],
        ], $rows);
    }

    public function test_a_file_on_a_disk_without_local_paths_is_copied_to_a_temporary_file_and_removed(): void
    {
        $root = $this->directory.'/remote';
        File::ensureDirectoryExists($root.'/imports');
        file_put_contents($root.'/imports/orders.csv', "a,b\n1,2\n");
        config(['filesystems.disks.remote-test' => ['driver' => 'remote-test', 'root' => $root]]);
        Storage::extend('remote-test', fn ($app, array $config) => new class(new Filesystem(new LocalFilesystemAdapter($config['root'])), new LocalFilesystemAdapter($config['root']), $config) extends FilesystemAdapter
        {
            public function path($path)
            {
                throw new \RuntimeException('No local paths on this disk.');
            }
        });

        $copy = SpreadsheetRowReader::withLocalFile('imports/orders.csv', 'remote-test', function (string $path): string {
            $this->assertNotSame(realpath($this->directory.'/remote/imports/orders.csv'), realpath($path));
            $this->assertStringEndsWith('.csv', $path);
            // Where exports:prune finds it if the worker is killed.
            $this->assertSame(realpath((string) config('excel.temporary_files.local_path')), realpath(dirname($path)));
            $this->assertStringStartsWith('import-', basename($path));
            $this->assertSame([[0, 2, ['a' => 1, 'b' => 2]]], iterator_to_array((new SpreadsheetRowReader)->rows($path, Format::CSV), false));

            return $path;
        });

        $this->assertFileDoesNotExist($copy);
        $this->expectException(FileNotFoundException::class);
        SpreadsheetRowReader::withLocalFile('imports/missing.csv', 'remote-test', fn () => null);
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function fill($sheet, array $rows): void
    {
        foreach ($rows as $r => $row) {
            foreach ($row as $c => $value) {
                $cell = $sheet->getCell([$c + 1, $r + 1]);
                if (is_array($value)) {
                    $cell->setValueExplicit(reset($value), DataType::TYPE_NUMERIC);
                    $cell->getStyle()->getNumberFormat()->setFormatCode(isset($value['time']) ? '[h]:mm:ss' : 'yyyy-mm-dd hh:mm');
                } elseif ($value === '') {
                    continue;
                } elseif (is_string($value) && str_starts_with($value, '#')) {
                    $cell->setValueExplicit($value, DataType::TYPE_ERROR);
                } elseif (is_string($value) && str_starts_with($value, '=')) {
                    $cell->setValueExplicit($value, DataType::TYPE_FORMULA);
                } elseif (is_string($value)) {
                    $cell->setValueExplicit($value, DataType::TYPE_STRING);
                } else {
                    $cell->setValue($value);
                }
            }
        }
    }

    private function assertSameRows(string $path, string $format, object $import): void
    {
        $expected = array_map(
            fn (array $rows): array => array_map($this->withoutIndexedNulls(...), $rows),
            Excel::toArray($import, $path, null, $format),
        );

        $streamed = [];
        $binder = $import instanceof WithCustomValueBinder ? $import : null;
        foreach ((new SpreadsheetRowReader($binder))->rows($path, $format, allSheets: true) as [$sheet, $number, $cells]) {
            $streamed[$sheet][$number] = $this->withoutIndexedNulls($cells);
        }

        // A sheet with no rows below its headings reads as no rows.
        foreach (array_keys($expected) as $sheet) {
            $streamed[$sheet] ??= [];
            ksort($streamed[$sheet]);
            // Rows are numbered from the one below the headings, with no gaps.
            $count = count($streamed[$sheet]);
            $this->assertSame($count === 0 ? [] : range(2, $count + 1), array_keys($streamed[$sheet]));
            $streamed[$sheet] = array_values($streamed[$sheet]);
        }
        ksort($streamed);

        $this->assertSame(array_values($expected), array_values($streamed));
    }

    /**
     * Laravel Excel gives every row the sheet's full width; the stream stops
     * at the headings or the row's last cell. The extra cells are empty and
     * keyed by index, so leave those out of the comparison.
     *
     * @param  array<int|string, mixed>  $row
     * @return array<int|string, mixed>
     */
    private function withoutIndexedNulls(array $row): array
    {
        return array_filter($row, fn ($value, $key) => ! (is_int($key) && $value === null), ARRAY_FILTER_USE_BOTH);
    }
}

final class HeadedImport implements Import, WithHeadingRow {}

final class HeadedProductImport extends ProductSpreadsheetValueBinder implements Import, WithCustomValueBinder, WithEvents, WithHeadingRow
{
    public function registerEvents(): array
    {
        return [BeforeImport::class => function (BeforeImport $event): void {
            $event->reader->getPhpSpreadsheetReader()->setValueBinder($this);
        }];
    }
}
