<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Catalog\Imports\ProductsImport;
use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Models\SystemSetting;
use App\Domains\Sales\Imports\OrdersImport;
use App\Domains\Sales\Models\Order;
use App\Support\SpreadsheetRowReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Maatwebsite\Excel\Excel as Format;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use PhpOffice\PhpSpreadsheet\Reader\Exception as ReaderException;
use Tests\TestCase;
use ZipArchive;

/**
 * An XLSX whose sheet is cut off partway (a broken upload or a damaged
 * file) is an unreadable file: the import stops with a reader error, which
 * the queued jobs fail at once on, and saves nothing.
 */
final class DamagedSpreadsheetImportTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');
        $this->directory = storage_path('framework/testing/damaged-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->directory);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_reading_a_sheet_cut_off_partway_is_a_reader_error(): void
    {
        $path = $this->damaged([['sku', 'name', 'price', 'stock']], 1300, fn (int $n): array => ["P-{$n}", "Product {$n}", 1, 0]);

        $this->expectException(ReaderException::class);
        iterator_to_array((new SpreadsheetRowReader)->rows($path, Format::XLSX), false);
    }

    public function test_a_product_import_of_a_sheet_cut_off_partway_saves_nothing(): void
    {
        $org = Organization::create(['name' => 'Org', 'email' => 'o@org.com', 'currency' => 'USD', 'timezone' => 'UTC']);
        $path = $this->damaged([['sku', 'name', 'price', 'stock']], 1300, fn (int $n): array => ["P-{$n}", "Product {$n}", 1, 0]);

        try {
            (new ProductsImport($org->id))->importFile($path, null, Format::XLSX);
            $this->fail('The damaged file should not import.');
        } catch (SpreadsheetException) {
        }

        $this->assertSame(0, Product::withoutGlobalScopes()->count());
    }

    public function test_an_order_import_of_a_sheet_cut_off_partway_creates_no_order(): void
    {
        $org = Organization::create(['name' => 'Org', 'email' => 'o@org.com', 'currency' => 'USD', 'timezone' => 'UTC']);
        $admin = User::create([
            'name' => 'Admin', 'email' => 'admin@org.com', 'password' => bcrypt('x'),
            'organization_id' => $org->id, 'role' => 'admin',
        ]);
        Product::create(['organization_id' => $org->id, 'sku' => 'WID-1', 'name' => 'Widget', 'price' => 10, 'currency' => 'USD', 'stock' => 5000, 'min_stock' => 0]);
        $path = $this->damaged([['external_reference', 'order_date', 'product_sku', 'quantity']], 1300, fn (int $n): array => ["SHOP-{$n}", '2026-01-05', 'WID-1', 1]);

        try {
            (new OrdersImport($admin))->importFile($path, null, Format::XLSX);
            $this->fail('The damaged file should not import.');
        } catch (SpreadsheetException) {
        }

        $this->assertSame(0, Order::withoutGlobalScopes()->count());
    }

    /**
     * An XLSX with the heading and $rows rows, its sheet cut off at row 1200.
     *
     * @param  array<int, array<int, mixed>>  $heading
     * @param  callable(int): array<int, mixed>  $row
     */
    private function damaged(array $heading, int $rows, callable $row): string
    {
        $path = $this->directory.'/damaged.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues($heading[0]));
        for ($n = 2; $n <= $rows + 1; $n++) {
            $writer->addRow(Row::fromValues($row($n)));
        }
        $writer->close();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $cut = strpos($sheet, '<row r="1200"');
        $this->assertNotFalse($cut);
        $zip->addFromString('xl/worksheets/sheet1.xml', substr($sheet, 0, $cut + 30));
        $zip->close();

        return $path;
    }
}
