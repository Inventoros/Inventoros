<?php

declare(strict_types=1);

namespace App\Domains\Reporting\Exports;

use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\DefaultValueBinder;
use Maatwebsite\Excel\Helpers\ArrayHelper;
use Maatwebsite\Excel\Sheet;
use OpenSpout\Common\Entity\Cell as SpoutCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Properties;
use OpenSpout\Writer\XLSX\Writer;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\IValueBinder;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Writes a Laravel Excel query export to XLSX one row at a time.
 *
 * Laravel Excel builds the whole workbook in memory before saving it, so the
 * memory an export needs grows with its rows. Here each chunk of rows is read,
 * written to the file and dropped, so memory stays flat however large the
 * export is.
 *
 * Pages are read by key, not by offset: each continues after the last row of
 * the one before, in the export's own order. Rows added or deleted while the
 * export runs therefore cannot shift the pages: a row is written at most once,
 * and one that exists and matches for the whole export exactly once. For that
 * the order must end in the model's key, and the columns before it must not
 * change once a row is created.
 *
 * The file reads back the same as Laravel Excel's: the sheet is named
 * "Worksheet", every value goes through the same value binder (so numeric
 * text becomes a number, and so on), and values Laravel Excel leaves out
 * (null, and with loose null comparison anything equal to null) are left out.
 * Exports that use any other Laravel Excel concern are refused rather than
 * written differently.
 */
class StreamingXlsxWriter
{
    public const MIME_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** The Laravel Excel concerns this writer reproduces. */
    private const SUPPORTED_CONCERNS = [
        Export::class,
        FromQuery::class,
        WithHeadings::class,
        WithMapping::class,
        WithStyles::class,
        WithCustomValueBinder::class,
        WithStrictNullComparison::class,
    ];

    /** The only style an export may set: bold headings. */
    private const BOLD_FIRST_ROW = [1 => ['font' => ['bold' => true]]];

    /**
     * Write the export and put the file on the given disk.
     */
    public function store(FromQuery $export, string $path, ?string $disk = null): bool
    {
        $file = $this->write($export);

        try {
            $stream = fopen($file, 'rb');

            try {
                return Storage::disk($disk)->writeStream($path, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        } finally {
            File::delete($file);
        }
    }

    /**
     * Write the export and send it as a download, deleting the file after.
     */
    public function download(FromQuery $export, string $filename): BinaryFileResponse
    {
        return response()
            ->download($this->write($export), $filename, ['Content-Type' => self::MIME_TYPE])
            ->deleteFileAfterSend();
    }

    /**
     * Write the export to a temporary file and return its path.
     */
    private function write(FromQuery $export): string
    {
        $this->ensureSupported($export);

        $directory = (string) config('excel.temporary_files.local_path', storage_path('framework/cache/laravel-excel'));
        File::ensureDirectoryExists($directory);
        $file = $directory.DIRECTORY_SEPARATOR.'export-'.bin2hex(random_bytes(16)).'.xlsx';

        // One reused cell per column: values are bound exactly as Laravel
        // Excel binds them, without keeping the rows.
        $scratch = (new Spreadsheet)->getActiveSheet();
        $binder = $export instanceof WithCustomValueBinder
            ? $export
            // The binder Laravel Excel is configured with, not whatever is set globally.
            : app(config('excel.value_binder.default', DefaultValueBinder::class));
        $strict = $export instanceof WithStrictNullComparison || (bool) config('excel.exports.strict_null_comparison', false);
        $firstRowStyle = $this->firstRowStyle($export, $scratch);

        $writer = new Writer(new Options(
            // PhpSpreadsheet's default font, so columns look the same.
            FALLBACK_STYLE: new Style(fontSize: 11, fontName: 'Calibri'),
            tempFolder: $directory,
            // Shared strings, as Laravel Excel writes them: PhpSpreadsheet reads
            // inline strings back as rich text.
            SHOULD_USE_INLINE_STRINGS: false,
            properties: new Properties(creator: 'Unknown Creator', lastModifiedBy: 'Unknown Creator', application: 'Microsoft Excel'),
        ));

        try {
            $writer->openToFile($file);
            $writer->getCurrentSheet()->setName('Worksheet');

            $rowNumber = 0;
            $add = function (array $values) use ($writer, $scratch, $binder, $strict, $firstRowStyle, &$rowNumber): void {
                $cells = $this->cells($values, $scratch, $binder, $strict, ++$rowNumber === 1 ? $firstRowStyle : null);
                $writer->addRow(new Row($cells));
            };

            if ($export instanceof WithHeadings) {
                foreach (ArrayHelper::ensureMultipleRows($export->headings()) as $heading) {
                    $add($heading);
                }
            }

            $chunkSize = (int) config('excel.exports.chunk_size', 1000);

            foreach ($this->rows($export->query(), $chunkSize) as $model) {
                $mapped = $export instanceof WithMapping ? $export->map($model) : $model;

                foreach (ArrayHelper::ensureMultipleRows(Sheet::mapArraybleRow($mapped)) as $row) {
                    $add($row);
                }
            }

            $writer->close();
        } catch (Throwable $e) {
            try {
                // Removes the writer's own temporary files.
                $writer->close();
            } catch (Throwable) {
                // The first error is the one to report.
            }
            File::delete($file);

            throw $e;
        }

        return $file;
    }

    /**
     * The query's rows in its own order, one page at a time. lazy() would page
     * by offset, and lazyById() would reorder the rows.
     *
     * @return Generator<int, Model>
     */
    private function rows(mixed $query, int $chunkSize): Generator
    {
        if (! $query instanceof Builder || $query->getQuery()->limit !== null || $query->getQuery()->offset !== null) {
            throw new LogicException('The streaming XLSX writer only pages an Eloquent query without a limit or offset.');
        }

        $keys = $this->orderKeys($query);
        $model = $query->getModel();

        // Each row carries the values it was ordered by, read in the same
        // query and as the database holds them.
        $query = clone $query;

        if ($query->getQuery()->columns === null) {
            $query->select($model->qualifyColumn('*'));
        }

        foreach ($keys as $index => [$column]) {
            $query->addSelect("{$column} as export_key_{$index}");
        }

        // PostgreSQL sorts NULL above every value, the others below.
        $nullsAreLargest = $query->getQuery()->getConnection()->getDriverName() === 'pgsql';
        $after = null;

        do {
            $page = clone $query;

            if ($after !== null) {
                $page->where(fn (Builder $q) => $this->whereAfter($q, $keys, $after, $nullsAreLargest));
            }

            $models = $page->limit($chunkSize)->get();
            $last = $models->last();

            if ($last !== null) {
                $attributes = $last->getAttributes();
                $after = array_map(fn (int $index) => $attributes["export_key_{$index}"], array_keys($keys));
            }

            yield from $models->all();
        } while ($models->count() === $chunkSize);
    }

    /**
     * The query's ORDER BY as (column, descending) pairs, ending in the key.
     *
     * @param  Builder<Model>  $query
     * @return array<int, array{0: string, 1: bool}>
     */
    private function orderKeys(Builder $query): array
    {
        $model = $query->getModel();
        $keys = [];

        foreach ($query->getQuery()->orders ?? [] as $order) {
            if (! is_string($order['column'] ?? null)) {
                throw new LogicException('The streaming XLSX writer only pages by plain order columns.');
            }

            $column = str_contains($order['column'], '.') ? $order['column'] : $model->qualifyColumn($order['column']);
            $keys[] = [$column, $order['direction'] === 'desc'];
        }

        if ($keys === [] || $keys[array_key_last($keys)][0] !== $model->getQualifiedKeyName()) {
            throw new LogicException('The streaming XLSX writer needs an order that ends in the key.');
        }

        return $keys;
    }

    /**
     * Keep the rows that sort after the one with these values: past it in the
     * first column, or equal there and past it in the next, and so on.
     *
     * @param  Builder<Model>  $query
     * @param  array<int, array{0: string, 1: bool}>  $keys
     * @param  array<int, mixed>  $values
     */
    private function whereAfter(Builder $query, array $keys, array $values, bool $nullsAreLargest): void
    {
        [$column, $descending] = $keys[0];
        $value = $values[0];
        $nullsLast = $descending !== $nullsAreLargest;
        $tied = count($keys) > 1;

        if ($value !== null) {
            $query->where($column, $descending ? '<' : '>', $value);

            if ($nullsLast) {
                $query->orWhereNull($column);
            }
        } elseif (! $nullsLast) {
            $query->whereNotNull($column);
        } elseif (! $tied) {
            // Nothing sorts after a trailing NULL (a key is never NULL).
            $query->whereRaw('0 = 1');
        }

        if ($tied) {
            $query->orWhere(function (Builder $q) use ($column, $value, $keys, $values, $nullsAreLargest) {
                $q->where($column, $value)
                    ->where(fn (Builder $next) => $this->whereAfter($next, array_slice($keys, 1), array_slice($values, 1), $nullsAreLargest));
            });
        }
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<int, SpoutCell>
     */
    private function cells(array $values, Worksheet $scratch, IValueBinder $binder, bool $strict, ?Style $style): array
    {
        $cells = [];

        foreach (array_values($values) as $index => $value) {
            // Worksheet::fromArray() writes no cell for these.
            if ($strict ? $value === null : $value == null) {
                continue;
            }

            $cell = $scratch->getCell([$index + 1, 1]);
            $cell->setValue($value, $binder);
            $bound = $cell->getValue();

            // PhpSpreadsheet saves an empty string as a value-less cell.
            if ($bound === '' || $bound === null) {
                $cells[$index] = new SpoutCell\EmptyCell(null, $style);

                continue;
            }

            $cells[$index] = match ($cell->getDataType()) {
                DataType::TYPE_STRING, DataType::TYPE_STRING2, DataType::TYPE_INLINE => new SpoutCell\StringCell((string) $bound, $style),
                DataType::TYPE_NUMERIC => new SpoutCell\NumericCell($bound, $style),
                DataType::TYPE_BOOL => new SpoutCell\BooleanCell($bound, $style),
                DataType::TYPE_ERROR => new SpoutCell\ErrorCell($bound, $style),
                DataType::TYPE_FORMULA => new SpoutCell\FormulaCell($bound, null, $style),
                default => throw new LogicException("Cannot stream a {$cell->getDataType()} cell."),
            };
        }

        return $cells;
    }

    private function ensureSupported(FromQuery $export): void
    {
        foreach (class_implements($export) as $interface) {
            if (str_starts_with($interface, 'Maatwebsite\\Excel\\Concerns\\') && ! in_array($interface, self::SUPPORTED_CONCERNS, true)) {
                throw new LogicException('The streaming XLSX writer does not handle '.$interface.'.');
            }
        }

        if (method_exists($export, 'prepareRows')) {
            throw new LogicException('The streaming XLSX writer does not handle prepareRows().');
        }
    }

    private function firstRowStyle(FromQuery $export, Worksheet $scratch): ?Style
    {
        if (! $export instanceof WithStyles) {
            return null;
        }

        $styles = $export->styles($scratch);

        if ($styles === [] || $styles === null) {
            return null;
        }

        if ($styles !== self::BOLD_FIRST_ROW) {
            throw new LogicException('The streaming XLSX writer only handles a bold first row.');
        }

        return new Style(fontBold: true, fontSize: 11, fontName: 'Calibri');
    }
}
