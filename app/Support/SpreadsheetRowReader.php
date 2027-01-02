<?php

declare(strict_types=1);

namespace App\Support;

use DateInterval;
use DateTimeInterface;
use Generator;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\DefaultValueBinder;
use Maatwebsite\Excel\Excel;
use Maatwebsite\Excel\Imports\HeadingRowFormatter;
use OpenSpout\Common\Entity\Cell as SpoutCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Exception\OpenSpoutException;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\IValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Exception as ReaderException;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as PhpSpreadsheetXlsx;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Streams an import file's rows, keyed by the heading row, one at a time.
 *
 * It gives each row exactly as Laravel Excel's ToCollection + WithHeadingRow
 * would: the same heading slugs (HeadingRowFormatter), the same cell values
 * (bound by the same value binder, CRs kept or not alike, TRUE/FALSE, serial
 * dates as numbers, formulas as their text), null for empty cells, blank rows
 * inside the data included and trailing ones not. But it never holds more
 * than one row: CSV is read record by record, XLSX with openspout's streaming
 * reader. Other formats (XLS) are not streamed; see streams().
 */
final class SpreadsheetRowReader
{
    private Worksheet $scratch;

    private IValueBinder $binder;

    /** @var array<int, mixed> */
    private array $middleware;

    /**
     * @param  IValueBinder|null  $binder  the import's own value binder (WithCustomValueBinder), if any
     */
    public function __construct(private readonly ?IValueBinder $customBinder = null)
    {
        $book = new Spreadsheet;
        if ($customBinder !== null) {
            $book->setValueBinder($customBinder);
        }
        $this->scratch = $book->getActiveSheet();
        $this->binder = $customBinder ?? app(config('excel.value_binder.default', DefaultValueBinder::class));
        $this->middleware = (array) config('excel.imports.cells.middleware', []);
    }

    /**
     * Whether files of this reader type are streamed.
     */
    public static function streams(string $readerType): bool
    {
        return in_array($readerType, [Excel::CSV, Excel::XLSX], true);
    }

    /**
     * The reader type Laravel Excel would pick for a file given without one:
     * from its content.
     */
    public static function identify(string $localPath): string
    {
        return IOFactory::identify($localPath);
    }

    /**
     * Run $read with a local path to the file, as Laravel Excel finds it: an
     * upload's temporary file, a local path, or a file on a disk (copied to
     * a temporary file a chunk at a time unless the disk is local).
     *
     * @template T
     *
     * @param  callable(string): T  $read
     * @return T
     */
    /**
     * The folder an import keeps its temporary files in: Laravel Excel's
     * own, which exports:prune sweeps for files a killed worker left.
     */
    public static function temporaryDirectory(): string
    {
        $directory = (string) config('excel.temporary_files.local_path', storage_path('framework/cache/laravel-excel'));
        File::ensureDirectoryExists($directory);

        return $directory;
    }

    public static function withLocalFile(string|UploadedFile $file, ?string $disk, callable $read): mixed
    {
        if ($file instanceof UploadedFile) {
            return $read((string) $file->getRealPath());
        }
        if ($disk === null && realpath($file) !== false && is_file($file)) {
            return $read($file);
        }

        $storage = Storage::disk($disk);
        if (! $storage->exists($file)) {
            throw new FileNotFoundException('File ['.$file.']'.($disk ? ' ('.$disk.')' : '').' does not exist and can therefore not be imported.');
        }

        $local = null;
        try {
            $local = $storage->path($file);
        } catch (\Throwable) {
            // Not a local disk.
        }
        if (is_string($local) && is_file($local)) {
            return $read($local);
        }

        // Named so that exports:prune deletes it if the worker is killed
        // before the finally below runs.
        $extension = pathinfo($file, PATHINFO_EXTENSION);
        $copy = self::temporaryDirectory().DIRECTORY_SEPARATOR.'import-'.bin2hex(random_bytes(16)).($extension !== '' ? '.'.$extension : '');
        try {
            $in = $storage->readStream($file);
            $out = fopen($copy, 'wb');
            stream_copy_to_stream($in, $out);
            fclose($out);
            if (is_resource($in)) {
                fclose($in);
            }

            return $read($copy);
        } finally {
            @unlink($copy);
        }
    }

    /**
     * The rows below each sheet's heading row, keyed by heading.
     *
     * Yields [sheet index, row number, cells]. A CSV has one sheet. With
     * $allSheets false only the first sheet is read.
     *
     * @return Generator<int, array{0: int, 1: int, 2: array<int|string, mixed>}>
     */
    public function rows(string $localPath, string $readerType, bool $allSheets = false): Generator
    {
        $sheets = match ($readerType) {
            Excel::CSV => $this->csvSheets($localPath),
            Excel::XLSX => $this->xlsxSheets($localPath, $allSheets),
            default => throw new ReaderException("Files of type {$readerType} are not streamed."),
        };

        foreach ($sheets as $index => $records) {
            yield from $this->headed($index, $records);
        }
    }

    /**
     * Key a sheet's records by its first row, as WithHeadingRow does, and
     * drop the blank rows after its last used one (they are past the
     * worksheet's highest row).
     *
     * @param  iterable<int, array{0: bool, 1: array<int, mixed>}>  $records  row number => [has cells, values]
     * @return Generator<int, array{0: int, 1: int, 2: array<int|string, mixed>}>
     */
    private function headed(int $sheet, iterable $records): Generator
    {
        $rawHeadings = [];
        $headings = [];
        /** @var array<int, int> $blank Row numbers of rows without cells, waiting for a later used row. */
        $blank = [];

        foreach ($records as $number => [$used, $values]) {
            if ($number === 1) {
                $rawHeadings = $this->middleware === [] ? $values : array_map($this->throughMiddleware(...), $values);
                $headings = HeadingRowFormatter::format($rawHeadings);

                continue;
            }

            if (! $used) {
                $blank[] = $number;

                continue;
            }

            // A heading column without a heading, or a value past the last
            // heading, is keyed by its index, as the worksheet's full width
            // is in Laravel Excel.
            if (count($values) > count($rawHeadings)) {
                $rawHeadings = $rawHeadings + array_fill(0, count($values), null);
                ksort($rawHeadings);
                $headings = HeadingRowFormatter::format($rawHeadings);
            }

            foreach ($blank as $blankNumber) {
                yield [$sheet, $blankNumber, $this->keyed($headings, [])];
            }
            $blank = [];

            yield [$sheet, $number, $this->keyed($headings, $values)];
        }
    }

    /**
     * @param  array<int, int|string>  $headings
     * @param  array<int, mixed>  $values
     * @return array<int|string, mixed>
     */
    private function keyed(array $headings, array $values): array
    {
        $cells = [];
        $width = max(count($headings), $values === [] ? 0 : max(array_keys($values)) + 1);

        for ($i = 0; $i < $width; $i++) {
            $value = $this->middleware === [] ? ($values[$i] ?? null) : $this->throughMiddleware($values[$i] ?? null);

            if (isset($headings[$i])) {
                $cells[$headings[$i]] = $value;
            } else {
                $cells[] = $value;
            }
        }

        return $cells;
    }

    private function throughMiddleware(mixed $value): mixed
    {
        return app(Pipeline::class)->send($value)->through($this->middleware)->thenReturn();
    }

    /**
     * @return Generator<int, Generator<int, array{0: bool, 1: array<int, mixed>}>>
     */
    private function csvSheets(string $path): Generator
    {
        yield 0 => $this->csvRecords($path);
    }

    /**
     * @return Generator<int, array{0: bool, 1: array<int, mixed>}>
     */
    private function csvRecords(string $path): Generator
    {
        foreach (StreamingCsvReader::fromConfig()->records($path, $this->binder) as $number => $fields) {
            $values = [];
            foreach ($fields as $index => $field) {
                $values[$index] = $field === null ? null : $this->bound($field);
            }

            yield $number => [$fields !== [], $values];
        }
    }

    /**
     * @return Generator<int, Generator<int, array{0: bool, 1: array<int, mixed>}>>
     */
    private function xlsxSheets(string $path, bool $allSheets): Generator
    {
        $reader = self::xlsxReader();

        try {
            try {
                $reader->open($path);
            } catch (OpenSpoutException $e) {
                throw new ReaderException($e->getMessage(), 0, $e);
            }

            $index = 0;
            foreach ($reader->getSheetIterator() as $sheet) {
                yield $index++ => $this->xlsxRecords($sheet->getRowIterator());

                if (! $allSheets) {
                    break;
                }
            }
        } catch (OpenSpoutException $e) {
            throw new ReaderException($e->getMessage(), 0, $e);
        } finally {
            $reader->close();
        }
    }

    /**
     * @param  iterable<int, Row>  $rows
     * @return Generator<int, array{0: bool, 1: array<int, mixed>}>
     */
    private function xlsxRecords(iterable $rows): Generator
    {
        $number = 0;
        // The sheet is parsed as the rows are read, so a damaged one fails
        // here, while xlsxSheets() waits for the next sheet.
        try {
            foreach ($rows as $row) {
                $number++;
                $values = [];
                foreach ($row->cells as $index => $cell) {
                    $values[$index] = $this->xlsxValue($cell);
                }

                yield $number => [$row->cells !== [], $values];
            }
        } catch (OpenSpoutException $e) {
            throw new ReaderException($e->getMessage(), 0, $e);
        }
    }

    /**
     * A large workbook's shared strings go to files in a sharedstrings*
     * folder, in the import folder so that exports:prune finds them.
     */
    private static function xlsxReader(): XlsxReader
    {
        return new XlsxReader(new Options(SHOULD_FORMAT_DATES: false, SHOULD_PRESERVE_EMPTY_ROWS: true, tempFolder: self::temporaryDirectory()));
    }

    /**
     * Read the whole of an XLSX without keeping anything, so that a file
     * damaged partway is found before anything is saved from it. CSV files
     * are read whatever they hold, so there is nothing to check.
     *
     * @throws ReaderException
     */
    public static function check(string $localPath, string $readerType, bool $allSheets = false): void
    {
        if ($readerType !== Excel::XLSX) {
            return;
        }

        $reader = self::xlsxReader();
        try {
            $reader->open($localPath);
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    // Only reading.
                }
                if (! $allSheets) {
                    break;
                }
            }
        } catch (OpenSpoutException $e) {
            throw new ReaderException($e->getMessage(), 0, $e);
        } finally {
            $reader->close();
        }
    }

    /**
     * A cell's value as PhpSpreadsheet's XLSX reader stores it (read-only,
     * formulas not calculated): numbers for dates and times, the formula's
     * text for a formula.
     */
    private function xlsxValue(SpoutCell $cell): mixed
    {
        if ($cell instanceof SpoutCell\FormulaCell) {
            return $this->explicit(PhpSpreadsheetXlsx::replacePrefixes($cell->getValue()), DataType::TYPE_FORMULA);
        }
        if ($cell instanceof SpoutCell\TextRunCell) {
            return $this->explicit($cell->getStringValue(), DataType::TYPE_STRING);
        }
        if ($cell instanceof SpoutCell\ErrorCell) {
            $error = $cell->getRawValue();

            // openspout reports a date outside Excel's range as an error; the
            // cell held that number.
            return is_numeric($error) ? $this->explicit(0 + $error, DataType::TYPE_NUMERIC) : $this->explicit($error, DataType::TYPE_ERROR);
        }

        $value = $cell->getValue();

        return match (true) {
            $value === null || $value === '' => null,
            is_bool($value) => $this->explicit($value, DataType::TYPE_BOOL),
            is_int($value), is_float($value) => $this->explicit($value, DataType::TYPE_NUMERIC),
            $value instanceof DateTimeInterface => $this->explicit(self::wholeIfWhole((float) ExcelDate::dateTimeToExcel($value)), DataType::TYPE_NUMERIC),
            $value instanceof DateInterval => $this->explicit(self::wholeIfWhole(self::intervalToDays($value)), DataType::TYPE_NUMERIC),
            default => $this->explicit((string) $value, DataType::TYPE_STRING),
        };
    }

    private static function intervalToDays(DateInterval $interval): float
    {
        $seconds = (($interval->days !== false ? $interval->days : $interval->d) * 86400)
            + $interval->h * 3600 + $interval->i * 60 + $interval->s + $interval->f;

        return ($interval->invert === 1 ? -1 : 1) * $seconds / 86400;
    }

    /**
     * "45678" in a file is read as the integer 45678, "45678.5" as a float.
     */
    private static function wholeIfWhole(float $value): int|float
    {
        return floor($value) === $value && abs($value) < PHP_INT_MAX ? (int) $value : $value;
    }

    /**
     * A CSV field bound as the CSV reader binds it (Cell::setValue).
     */
    private function bound(mixed $value): mixed
    {
        return $this->valueOf($this->cell()->setValue($value, $this->binder));
    }

    /**
     * A value stored with its type, as the XLSX reader stores it.
     */
    private function explicit(mixed $value, string $type): mixed
    {
        return $this->valueOf($this->cell()->setValueExplicit($value, $type));
    }

    private function cell(): Cell
    {
        return $this->scratch->getCell('A1');
    }

    private function valueOf(Cell $cell): mixed
    {
        $value = $this->scratch->getCell('A1')->getValue();

        return $value instanceof RichText ? $value->getPlainText() : $value;
    }
}
