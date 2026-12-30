<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Role;
use App\Domains\Organizations\Models\User;
use App\Domains\Reporting\Exports\ExportFactory;
use App\Domains\Reporting\Exports\StreamingXlsxWriter;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Models\OrderItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Queued exports are written row by row instead of being built in memory. The
 * file must read back exactly as the one Laravel Excel writes for the same
 * export: sheet name, headings, column order, cell types and values.
 */
final class StreamingXlsxWriterTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    /** @var array<int, string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::create(['name' => 'Org', 'email' => 'o@org.test', 'currency' => 'USD', 'timezone' => 'UTC']);
        $this->seedTrickyValues();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            File::delete($file);
        }

        parent::tearDown();
    }

    /** @return array<string, array{0: string}> */
    public static function types(): array
    {
        return array_combine(ExportFactory::TYPES, array_map(fn (string $type) => [$type], ExportFactory::TYPES));
    }

    #[DataProvider('types')]
    public function test_the_file_reads_back_as_the_laravel_excel_one(string $type): void
    {
        $export = ExportFactory::make($type, $this->org->id);
        // Chunk boundaries inside the data, as on a real export.
        config(['excel.exports.chunk_size' => 2]);

        $expected = $this->read($this->file(Excel::raw($export, ExcelWriter::XLSX)));
        Storage::fake('local');
        $this->assertTrue(app(StreamingXlsxWriter::class)->store($export, 'exports/out.xlsx', 'local'));
        $actual = $this->read($this->file(Storage::disk('local')->get('exports/out.xlsx')));

        $this->assertGreaterThan(count($export->headings()) * 2, count($expected['cells']));
        $this->assertSame($expected, $actual);
    }

    public function test_a_small_export_downloads_through_the_same_writer(): void
    {
        $response = app(StreamingXlsxWriter::class)->download(ExportFactory::make('orders', $this->org->id), 'orders.xlsx');
        // Deleted once sent, which a test never does.
        $this->files[] = $response->getFile()->getPathname();

        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('content-type'));
        $this->assertSame(
            $this->read($this->file(Excel::raw(ExportFactory::make('orders', $this->org->id), ExcelWriter::XLSX))),
            $this->read($response->getFile()->getPathname()),
        );
    }

    public function test_an_export_using_a_concern_the_writer_does_not_handle_is_refused(): void
    {
        $export = new class implements FromQuery, WithTitle
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function title(): string
            {
                return 'Orders';
            }
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(WithTitle::class);

        app(StreamingXlsxWriter::class)->store($export, 'exports/out.xlsx', 'local');
    }

    /**
     * Values that each take a different path through the value binder.
     */
    private function seedTrickyValues(): void
    {
        $admin = User::create([
            'name' => '=cmd', 'email' => 'admin@org.test', 'password' => 'password',
            'organization_id' => $this->org->id, 'role' => 'admin',
        ]);
        $role = Role::create(['slug' => 'packer', 'name' => 'Packer', 'organization_id' => $this->org->id, 'permissions' => []]);
        $admin->roles()->attach($role->id);
        User::create([
            'name' => 'Inactive', 'email' => 'off@org.test', 'password' => 'password',
            'organization_id' => $this->org->id, 'role' => 'member', 'is_active' => false,
        ]);

        $products = [];
        foreach ([
            ['sku' => '00123', 'name' => "Two\r\nlines", 'price' => 0, 'stock' => 0, 'barcode' => '12345678901234567890'],
            ['sku' => '-100-BLK', 'name' => '#N/A', 'price' => 5.5, 'stock' => 7, 'description' => 'Ünïcode ✓', 'tax_rate' => 20],
            ['sku' => "'quoted", 'name' => '1e5', 'price' => 12.345, 'stock' => -3, 'notes' => ''],
        ] as $attributes) {
            $products[] = Product::create(array_merge([
                'organization_id' => $this->org->id, 'currency' => 'USD', 'min_stock' => 0, 'is_active' => true,
            ], $attributes));
        }

        foreach ([
            ['order_number' => '0042', 'customer_name' => '#N/A', 'notes' => "a\r\nb", 'tax' => 0, 'shipping' => 0],
            ['order_number' => 'ORD-2', 'customer_name' => '+44 20', 'notes' => null, 'tax' => 1.5, 'shipping' => 2],
            ['order_number' => 'ORD-3', 'customer_name' => 'True', 'notes' => '', 'tax' => 0.1, 'shipping' => 0],
        ] as $index => $attributes) {
            $order = Order::create(array_merge([
                'organization_id' => $this->org->id, 'status' => 'pending', 'subtotal' => 10, 'total' => 10,
                'currency' => 'USD', 'order_date' => '2026-03-0'.($index + 1).' 10:00:00',
            ], $attributes));

            foreach ($products as $line => $product) {
                OrderItem::create([
                    'order_id' => $order->id, 'product_id' => $line === 2 ? null : $product->id,
                    'product_name' => $product->name, 'sku' => $product->sku,
                    'quantity' => $line, 'unit_price' => $product->price, 'subtotal' => 1, 'tax' => 0, 'total' => 1,
                ]);
            }
        }
    }

    private function file(string $contents): string
    {
        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, $contents);

        return $this->files[] = $file;
    }

    /**
     * @return array{sheets: array<int, string>, cells: array<string, array{0: string, 1: mixed}>, bold: array<int, string>}
     */
    private function read(string $file): array
    {
        $book = IOFactory::createReader('Xlsx')->load($file);
        $sheet = $book->getActiveSheet();
        $cells = [];
        $bold = [];

        foreach ($sheet->getCellCollection()->getCoordinates() as $coordinate) {
            $cell = $sheet->getCell($coordinate);
            if ($cell->getValue() === null) {
                continue;
            }
            // Laravel Excel writes a whole float as "10.0", this writer as
            // "10": the same number, which PhpSpreadsheet reads back as a
            // float and an int.
            $value = $cell->getDataType() === 'n' ? (float) $cell->getValue() : $cell->getValue();
            $cells[$coordinate] = [$cell->getDataType(), $value];
            if ($cell->getStyle()->getFont()->getBold()) {
                $bold[] = $coordinate;
            }
        }

        ksort($cells, SORT_NATURAL);
        sort($bold, SORT_NATURAL);

        return ['sheets' => $book->getSheetNames(), 'cells' => $cells, 'bold' => $bold];
    }
}
