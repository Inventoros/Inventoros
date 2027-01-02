<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Models\SystemSetting;
use App\Domains\Purchasing\Models\Supplier;
use App\Jobs\ProcessOrderImportJob;
use App\Jobs\ProcessProductImportJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Excel as Format;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What a queued order or product import does with a file: the rows it
 * creates, and the errors and warnings it reports with their row numbers.
 *
 * The fixtures hold the awkward cases (rows of one order apart, blank rows,
 * unknown columns, a missing reference, booleans, serial dates, leading zeros,
 * line breaks in a cell, a formula, a duplicate SKU), in CSV and in XLSX.
 * The expected results (tests/Fixtures/imports) were recorded from the
 * importer before it streamed the file, and must not change.
 *
 * Values are compared as the same thing on every database: keys as their
 * place in the table, numbers as numbers, booleans as 0 or 1, JSON decoded,
 * moments in one format and columns by name. The clock is fixed, so order
 * numbers, which carry the date, do not change from day to day.
 *
 * To record the results again, run this test against the importer to
 * compare with, with RECORD_IMPORT_EQUIVALENCE=1 in the environment.
 */
final class QueuedImportEquivalenceTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    /** @var array<int, array<string, mixed>> */
    private array $finished = [];

    /**
     * The table each key column points at, where the schema has no foreign
     * key for it. Other columns ending in _id hold text, not keys.
     */
    private const KEYS = [
        'organization_id' => 'organizations', 'user_id' => 'users', 'created_by' => 'users',
        'customer_id' => 'customers', 'order_id' => 'orders', 'product_id' => 'products',
        'product_variant_id' => 'product_variants', 'category_id' => 'product_categories',
        'location_id' => 'product_locations', 'supplier_id' => 'suppliers', 'warehouse_id' => 'warehouses',
    ];

    private const NOT_KEYS = ['external_id', 'tax_id'];

    private const FIXTURE = 'tests/Fixtures/imports/queued-import-equivalence.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-01 12:00:00', 'UTC'));
        SystemSetting::set('installed', true, 'boolean');
        Storage::fake('imports');

        $this->org = Organization::create(['name' => 'Org', 'email' => 'o@org.com', 'currency' => 'USD', 'timezone' => 'UTC']);
        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@org.com', 'password' => bcrypt('x'),
            'organization_id' => $this->org->id, 'role' => 'admin',
        ]);

        add_action('import_finished', function (string $type, int $organizationId, $user, array $result): void {
            $this->finished[] = $result;
        });
    }

    public static function formats(): array
    {
        return ['csv' => [Format::CSV], 'xlsx' => [Format::XLSX]];
    }

    #[DataProvider('formats')]
    public function test_an_order_import_creates_and_reports_what_it_did_before(string $format): void
    {
        $widget = Product::create([
            'organization_id' => $this->org->id, 'sku' => 'WID-1', 'name' => 'Widget',
            'price' => 10, 'currency' => 'USD', 'stock' => 50, 'min_stock' => 0,
        ]);
        Product::create([
            'organization_id' => $this->org->id, 'sku' => '00123', 'name' => 'Leading zero',
            'price' => 4, 'currency' => 'USD', 'stock' => 10, 'min_stock' => 0,
        ]);
        $shirt = Product::create([
            'organization_id' => $this->org->id, 'sku' => 'SHIRT', 'name' => 'Shirt',
            'price' => 25, 'currency' => 'USD', 'stock' => 0, 'min_stock' => 0, 'has_variants' => true,
        ]);
        ProductVariant::create([
            'organization_id' => $this->org->id, 'product_id' => $shirt->id, 'sku' => 'SHIRT-L',
            'title' => 'Large', 'option_values' => ['Size' => 'L'], 'price' => 25, 'stock' => 8,
        ]);

        // An order imported earlier: importing its reference again is skipped.
        $this->runOrderImport(Format::CSV, [
            ['external_reference', 'order_date', 'product_sku', 'quantity'],
            ['OLD-1', '2025-12-01', 'WID-1', '1'],
        ]);
        $this->finished = [];

        $this->runOrderImport($format, $this->orderRows($format));

        $this->check('orders', $format, $this->finished[0]['stats'], [
            'orders' => $this->snapshot('orders'),
            'order_items' => $this->snapshot('order_items'),
            'customers' => $this->snapshot('customers'),
            'stock' => array_map('intval', Product::withoutGlobalScopes()->orderBy('id')->pluck('stock', 'sku')->all()),
            'variant_stock' => array_map('intval', ProductVariant::withoutGlobalScopes()->orderBy('id')->pluck('stock', 'sku')->all()),
        ]);
    }

    #[DataProvider('formats')]
    public function test_a_product_import_creates_and_reports_what_it_did_before(string $format): void
    {
        Supplier::create(['organization_id' => $this->org->id, 'name' => 'Parts Co', 'code' => 'SUP-1', 'currency' => 'USD']);
        Product::create([
            'organization_id' => $this->org->id, 'sku' => 'EXIST-1', 'name' => 'Existing',
            'price' => 3, 'currency' => 'USD', 'stock' => 3, 'min_stock' => 1, 'notes' => 'keep me',
        ]);

        $path = $this->store($format, $this->productRows($format), styledTrailingRow: true);
        (new ProcessProductImportJob($this->org->id, $this->admin->id, 'imports', $path, $format))->handle();

        $this->check('products', $format, $this->finished[0]['stats'], [
            'products' => $this->snapshot('products'),
            'product_categories' => $this->snapshot('product_categories'),
            'product_locations' => $this->snapshot('product_locations'),
            'product_supplier' => $this->snapshot('product_supplier'),
            'stock_adjustments' => $this->snapshot('stock_adjustments'),
        ]);
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    private function orderRows(string $format): array
    {
        $xlsx = $format === Format::XLSX;
        // A spreadsheet date: a serial number in a date-formatted cell.
        $date = fn (string $csv, int $serial) => $xlsx ? ['date' => $serial] : $csv;
        $number = fn (string $csv) => $xlsx ? 0 + $csv : $csv;

        return [
            ['external_reference', 'order_date', 'status', 'customer_name', 'customer_email', 'product_sku', 'variant_sku', 'quantity', 'unit_price', 'line_tax', 'unit_cost', 'order_tax', 'order_shipping', 'currency', 'shipped_at', 'delivered_at', 'notes', 'Some Other Column'],
            ['A-1', $date('2026-01-05', 46027), 'Processing', 'Acme Ltd', 'AP@acme.test', 'WID-1', '', $number('3'), $number('9.50'), '', '', $number('2'), $number('5.00'), 'usd', '', '', "Line one\r\nline two", 'ignored'],
            ['B-1', $date('2026-01-06', 46028), 'pending', 'Bob', '', '00123', '', $number('1'), '', '', '', '', '', '', '', '', '=1+1'],
            ['A-1', '', '', '', '', '', 'SHIRT-L', $number('2'), $number('24'), $number('0.5'), $number('12.00'), '', '', '', '', '', ''],
            [],
            ['', $date('2026-01-07', 46029), 'pending', 'No reference', '', 'WID-1', '', $number('1')],
            ['C-1', $date('2026-01-08', 46030), 'pending', 'Carol', '', 'NOPE', '', $number('1')],
            ['C-1', '', '', '', '', 'WID-1', '', $number('0')],
            ['OLD-1', $date('2026-01-09', 46031), 'pending', 'Old', '', 'WID-1', '', $number('1')],
            ['D-1', $date('2026-01-10', 46032), 'pending', 'Dan', 'dan@example.test', 'WID-1', '', $number('100')],
            ['E-1', $date('2026-01-11', 46033), 'pending', 'Eve', '', 'WID-1', '', $number('1'), '', '', '', '', '', '', $date('2026-01-12', 46034)],
            ['B-1', '', '', '', '', 'WID-1', '', $number('2'), '', '', '', '', '', '', '', '', ''],
            ['F-1', $date('2026-01-12', 46034), 'pending', $xlsx ? true : 'TRUE', '', 'WID-1', '', $number('1')],
            ['G-1', $xlsx ? 46035 : '46035', 'delivered', 'Gail', 'gail@example.test', 'SHIRT', 'SHIRT-L', $number('1'), $number('30'), '', '', '', '', 'EUR', $date('2026-01-14', 46036), '', 'note'],
            ['', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', 'beyond the headings'],
            ['H-1', 'not a date', 'shipped', '', 'bad-email', 'WID-1', '', '1.5'],
            [],
            [],
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    private function productRows(string $format): array
    {
        $xlsx = $format === Format::XLSX;
        $number = fn (string $csv) => $xlsx ? 0 + $csv : $csv;

        return [
            ['SKU', 'Name', 'Price', 'Stock', 'Purchase Price', 'Tax Rate', 'Min Stock', 'Category', 'Location', 'Status', 'Notes', 'Price EUR', 'Price XYZ', 'Supplier Code', 'Supplier SKU', 'Supplier Cost', 'Tracking Type', ''],
            ['P-1', 'Widget', $number('10.50'), $number('5'), $number('4.25'), '', $number('2'), 'Tools', 'Main Shelf', 'Active', "multi\r\nline", $number('9.99'), $number('1'), 'SUP-1', 'SUP-P1', $number('3.5'), '', ''],
            ['P-2', 'Gadget', 'abc', $number('1')],
            [],
            ['P-1', 'Duplicate', $number('1'), $number('1')],
            ['00777', 'Leading zero', $number('1'), $number('0'), '', $number('7.125'), '', 'Tools', '', 'inactive'],
            ['EXIST-1', 'Existing renamed', $number('20'), $number('7')],
            ['P-3', 'Bad tracking', $number('1'), $number('0'), '', '', '', '', '', '', '', '', '', '', '', '', 'weird'],
            ['P-4', $xlsx ? true : 'TRUE', $number('1'), $number('1')],
            ['P-5', 'Serial thing', $number('2'), $number('0'), '', '', '', '', '', '', '=A1', '', '', 'NOPE', '', '', 'serial', 'unheaded'],
            ['P-6', 'Negative', $number('-1'), $number('-2')],
            [],
        ];
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function runOrderImport(string $format, array $rows): void
    {
        $path = $this->store($format, $rows);
        (new ProcessOrderImportJob($this->org->id, $this->admin->id, 'imports', $path, false, true, $format))->handle();
    }

    /**
     * Write the rows as a CSV (every cell as text) or an XLSX (typed cells:
     * numbers, booleans, a formula, serial dates in a date format).
     *
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function store(string $format, array $rows, bool $styledTrailingRow = false): string
    {
        $path = 'imports/'.$this->org->id.'/'.uniqid('equivalence-', true).($format === Format::XLSX ? '.xlsx' : '.csv');

        if ($format === Format::CSV) {
            $handle = fopen('php://temp', 'w+b');
            foreach ($rows as $row) {
                fputcsv($handle, $row, escape: '');
            }
            rewind($handle);
            Storage::disk('imports')->put($path, stream_get_contents($handle));
            fclose($handle);

            return $path;
        }

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        foreach ($rows as $r => $row) {
            foreach ($row as $c => $value) {
                $cell = $sheet->getCell([$c + 1, $r + 1]);
                if (is_array($value)) {
                    $cell->setValueExplicit($value['date'], DataType::TYPE_NUMERIC);
                    $cell->getStyle()->getNumberFormat()->setFormatCode('yyyy-mm-dd');
                } elseif ($value === '') {
                    continue;
                } elseif (is_int($value) || is_float($value)) {
                    $cell->setValueExplicit($value, DataType::TYPE_NUMERIC);
                } elseif (is_bool($value)) {
                    $cell->setValueExplicit($value, DataType::TYPE_BOOL);
                } elseif (str_starts_with($value, '=')) {
                    $cell->setValueExplicit($value, DataType::TYPE_FORMULA);
                } else {
                    $cell->setValueExplicit($value, DataType::TYPE_STRING);
                }
            }
        }
        if ($styledTrailingRow) {
            // Formatted but empty: the reader still sees the row.
            $sheet->getStyle('B'.(count($rows) + 2))->getFont()->setBold(true);
        }

        $file = tempnam(sys_get_temp_dir(), 'equivalence-');
        (new Xlsx($book))->setPreCalculateFormulas(false)->save($file);
        $book->disconnectWorksheets();
        Storage::disk('imports')->put($path, (string) file_get_contents($file));
        unlink($file);

        return $path;
    }

    /**
     * The table's rows, without the timestamps every write sets. Other
     * moments are reduced to whether they are set.
     *
     * @return array<int, array<string, mixed>>
     */
    private function snapshot(string $table): array
    {
        $kept = ['order_date', 'shipped_at', 'delivered_at'];
        $types = collect(Schema::getColumns($table))->mapWithKeys(fn (array $column): array => [$column['name'] => strtolower($column['type_name'])])->all();
        $keys = ['id' => $table] + self::KEYS;
        foreach (Schema::getForeignKeys($table) as $key) {
            if (count($key['columns']) === 1) {
                $keys[$key['columns'][0]] = $key['foreign_table'];
            }
        }

        return DB::table($table)->orderBy('id')->get()->map(function ($row) use ($table, $kept, $types, $keys): array {
            $values = [];
            foreach ((array) $row as $column => $value) {
                if (in_array($column, ['created_at', 'updated_at'], true)) {
                    continue;
                }
                if (str_ends_with($column, '_at') && ! in_array($column, $kept, true)) {
                    $values[$column] = $value !== null;

                    continue;
                }
                $values[$column] = $value !== null && isset($keys[$column])
                    ? $this->place($keys[$column], $value)
                    : $this->normalise($table, $column, $types[$column] ?? '', $value);
            }
            ksort($values);

            return $values;
        })->all();
    }

    private function normalise(string $table, string $column, string $type, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (str_ends_with($column, '_id') && ! in_array($column, self::NOT_KEYS, true)) {
            $this->fail("{$table}.{$column} holds {$value}: say which table it points at.");
        }

        return match (true) {
            in_array($type, ['bool', 'boolean', 'tinyint'], true) => (int) $value,
            preg_match('/int/', $type) === 1 => (int) $value,
            preg_match('/decimal|numeric|float|double|real/', $type) === 1 => (float) $value,
            // SQLite keeps JSON as text, so it is known by its content.
            is_string($value) && preg_match('/^\s*[\[{]/', $value) === 1 && json_validate($value) => self::sortKeys(json_decode($value, true)),
            $type === 'date' => Carbon::parse($value)->format('Y-m-d'),
            preg_match('/timestamp|datetime/', $type) === 1 => Carbon::parse($value)->format('Y-m-d H:i:s'),
            default => $value,
        };
    }

    /** Where the row with this key comes in its table, from 1. */
    private function place(string $table, mixed $id): int
    {
        $ids = DB::table($table)->orderBy('id')->pluck('id')->map(fn ($key): int => (int) $key)->all();
        $place = array_search((int) $id, $ids, true);
        $this->assertNotFalse($place, "{$table} has no row {$id}.");

        return $place + 1;
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sortKeys(...), $value);
    }

    /**
     * @param  array<string, mixed>  $stats
     * @param  array<string, mixed>  $rows
     */
    private function check(string $kind, string $format, array $stats, array $rows): void
    {
        if (getenv('RECORD_IMPORT_EQUIVALENCE')) {
            $file = base_path(self::FIXTURE);
            $all = is_file($file) ? require $file : [];
            $all[$kind][$format] = ['stats' => $stats, 'rows' => $rows];
            ksort($all);
            ksort($all[$kind]);
            file_put_contents($file, "<?php\n\nreturn ".self::export($all).";\n");
            $this->markTestSkipped("Recorded {$kind} {$format}.");
        }

        $expected = (require base_path(self::FIXTURE))[$kind][$format];

        $this->assertSame($expected['stats'], $stats);
        $this->assertSame($expected['rows'], $rows);
    }

    /**
     * PHP source for the value. Text with control characters is written
     * escaped in double quotes, so a carriage return in it survives Git's
     * line-ending normalisation.
     */
    private static function export(mixed $value, int $depth = 0): string
    {
        if (is_array($value)) {
            if ($value === []) {
                return '[]';
            }
            $indent = str_repeat('    ', $depth + 1);
            $lines = [];
            foreach ($value as $key => $item) {
                $lines[] = $indent.(array_is_list($value) ? '' : self::export($key).' => ').self::export($item, $depth + 1).',';
            }

            return "[\n".implode("\n", $lines)."\n".str_repeat('    ', $depth).']';
        }
        if (is_string($value) && preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return '"'.preg_replace_callback('/[\x00-\x1F\x7F"\\\\$]/', fn (array $match): string => match ($match[0]) {
                "\n" => '\\n', "\r" => '\\r', "\t" => '\\t', '"' => '\\"', '\\' => '\\\\', '$' => '\\$',
                default => sprintf('\\x%02X', ord($match[0])),
            }, $value).'"';
        }

        return $value === null || is_bool($value) ? strtolower(var_export($value, true)) : var_export($value, true);
    }
}
