<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Catalog\Exports\ProductsExport;
use App\Domains\Catalog\Imports\ProductsImport;
use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Models\SystemSetting;
use App\Domains\Stock\Models\ProductSerial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The product CSV carries the tracking type (none, batch, serial) and the
 * "Serial scan at Verify" setting (verify_serial_scan: required, optional),
 * so an exported file imports back unchanged. A missing column or blank cell
 * keeps the product's value; anything else is a row error, never a guess.
 */
final class ProductsTrackingImportExportTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $importer;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');
        $this->org = Organization::create(['name' => 'Org', 'email' => 'o@org.com', 'currency' => 'USD', 'timezone' => 'UTC']);
        $this->importer = User::create([
            'email' => 'importer@org.com', 'name' => 'Importer', 'password' => bcrypt('x'),
            'organization_id' => $this->org->id, 'role' => 'admin',
        ]);
    }

    public function test_export_has_the_tracking_type_and_the_verify_setting(): void
    {
        $this->product('PLAIN');
        $this->product('BATCH', ['tracking_type' => 'batch']);
        $this->product('SER-DEFAULT', ['tracking_type' => 'serial']);
        $this->product('SER-OPT', ['tracking_type' => 'serial', 'verify_serial_scan' => 'optional']);

        $export = new ProductsExport($this->org->id);
        $headings = $export->headings();
        $this->assertContains('Tracking Type', $headings);
        $this->assertContains('Verify Serial Scan', $headings);
        // Added last, before the text-encoding marker, so files mapped by
        // position keep their old columns where they were.
        $this->assertSame(['Tracking Type', 'Verify Serial Scan', 'Inventoros Text Encoding'], array_slice($headings, -3));

        $rows = $export->query()->get()->keyBy('sku')->map(fn ($p) => array_combine($headings, $export->map($p)));
        $this->assertSame(['none', ''], [$rows['PLAIN']['Tracking Type'], $rows['PLAIN']['Verify Serial Scan']]);
        $this->assertSame(['batch', ''], [$rows['BATCH']['Tracking Type'], $rows['BATCH']['Verify Serial Scan']]);
        // Unset means required, and the file says so.
        $this->assertSame(['serial', 'required'], [$rows['SER-DEFAULT']['Tracking Type'], $rows['SER-DEFAULT']['Verify Serial Scan']]);
        $this->assertSame(['serial', 'optional'], [$rows['SER-OPT']['Tracking Type'], $rows['SER-OPT']['Verify Serial Scan']]);
    }

    public function test_import_creates_products_with_their_tracking_and_setting(): void
    {
        $import = $this->import([
            $this->row('NEW-SER', ['tracking_type' => ' Serial ', 'verify_serial_scan' => 'OPTIONAL']),
            // "lot" is what several other systems call a batch.
            $this->row('NEW-LOT', ['tracking_type' => 'lot']),
            $this->row('NEW-PLAIN', ['tracking_type' => '', 'verify_serial_scan' => '']),
        ]);

        $this->assertSame([], $import->getStats()['errors']);
        $this->assertSame(['serial', 'optional'], $this->tracking('NEW-SER'));
        $this->assertSame(['batch', null], $this->tracking('NEW-LOT'));
        $this->assertSame(['none', null], $this->tracking('NEW-PLAIN'));
    }

    public function test_a_new_tracked_product_with_opening_stock_imports_with_a_warning(): void
    {
        // Allowed, as PO receiving allows it, but the units have no serial or
        // batch records behind them, so the row says so.
        $import = $this->import([
            $this->row('NEW-SER', ['tracking_type' => 'serial', 'stock' => 10]),
            $this->row('NEW-BATCH', ['tracking_type' => 'batch', 'stock' => 4]),
            $this->row('NEW-SER-EMPTY', ['tracking_type' => 'serial', 'stock' => 0]),
            $this->row('NEW-PLAIN', ['tracking_type' => 'none', 'stock' => 7]),
        ]);

        $stats = $import->getStats();
        $this->assertSame([], $stats['errors']);
        $this->assertSame(10, (int) Product::where('sku', 'NEW-SER')->sole()->stock);
        $this->assertSame(4, (int) Product::where('sku', 'NEW-BATCH')->sole()->stock);

        $warnings = collect($stats['warnings'])->keyBy('row');
        $this->assertSame([2, 3], $warnings->keys()->sort()->values()->all());
        $this->assertCount(1, $warnings[2]['warnings']);
        $this->assertStringContainsString('10', $warnings[2]['warnings'][0]);
        $this->assertStringContainsString('serial records', $warnings[2]['warnings'][0]);
        $this->assertCount(1, $warnings[3]['warnings']);
        $this->assertStringContainsString('batch records', $warnings[3]['warnings'][0]);
    }

    public function test_a_missing_column_or_blank_cell_keeps_the_products_values(): void
    {
        $this->product('SER', ['tracking_type' => 'serial', 'verify_serial_scan' => 'optional', 'stock' => 0]);

        $this->import([$this->row('SER')]);
        $this->assertSame(['serial', 'optional'], $this->tracking('SER'));

        $this->import([$this->row('SER', ['tracking_type' => '  ', 'verify_serial_scan' => ''])]);
        $this->assertSame(['serial', 'optional'], $this->tracking('SER'));
    }

    public function test_the_verify_setting_can_change_at_any_time(): void
    {
        $product = $this->product('SER', ['tracking_type' => 'serial', 'stock' => 4]);
        $this->serial($product, 'SER-1');

        $import = $this->import([$this->row('SER', ['verify_serial_scan' => 'optional', 'stock' => 4])]);

        $this->assertSame([], $import->getStats()['errors']);
        $this->assertSame(['serial', 'optional'], $this->tracking('SER'));
    }

    public function test_required_on_a_product_with_no_setting_changes_nothing(): void
    {
        // An exported file says "required" for an unset product; importing it
        // back leaves the setting unset rather than rewriting every product.
        $this->product('SER', ['tracking_type' => 'serial', 'stock' => 0]);

        $import = $this->import([$this->row('SER', ['tracking_type' => 'serial', 'verify_serial_scan' => 'required', 'stock' => 0])]);

        $this->assertSame([], $import->getStats()['errors']);
        $this->assertSame(['serial', null], $this->tracking('SER'));
    }

    public function test_an_unknown_value_is_a_row_error(): void
    {
        $this->product('KEEP', ['tracking_type' => 'none', 'stock' => 0]);

        $import = $this->import([
            $this->row('BAD-TYPE', ['tracking_type' => 'yes']),
            $this->row('BAD-SCAN', ['verify_serial_scan' => 'sometimes']),
            $this->row('KEEP', ['tracking_type' => 'serialised', 'stock' => 0]),
        ]);

        $errors = collect($import->getStats()['errors'])->keyBy('row');
        $this->assertSame(['Tracking type must be none, batch or serial.'], $errors[2]['errors']);
        $this->assertSame(['Verify serial scan must be required or optional.'], $errors[3]['errors']);
        $this->assertSame(['Tracking type must be none, batch or serial.'], $errors[4]['errors']);
        $this->assertFalse(Product::where('sku', 'BAD-TYPE')->exists());
        $this->assertFalse(Product::where('sku', 'BAD-SCAN')->exists());
        $this->assertSame(['none', null], $this->tracking('KEEP'));
    }

    public function test_the_tracking_type_cannot_change_on_a_product_with_stock(): void
    {
        $this->product('STOCKED', ['stock' => 5]);

        $import = $this->import([$this->row('STOCKED', ['tracking_type' => 'serial', 'stock' => 5])]);

        $this->assertSame(
            ['The tracking type cannot change from none to serial while the product has stock or serial or batch records; the row was skipped.'],
            $import->getStats()['errors'][0]['errors'],
        );
        $this->assertSame(['none', null], $this->tracking('STOCKED'));
    }

    public function test_the_tracking_type_cannot_change_on_a_product_with_serial_records(): void
    {
        $product = $this->product('SER', ['tracking_type' => 'serial', 'stock' => 0]);
        $this->serial($product, 'SER-1');

        $import = $this->import([$this->row('SER', ['tracking_type' => 'none', 'stock' => 0])]);

        $this->assertCount(1, $import->getStats()['errors']);
        $this->assertSame(['serial', null], $this->tracking('SER'));
    }

    public function test_the_tracking_type_cannot_change_while_a_variant_holds_stock(): void
    {
        // A product sold by variant keeps its units on the variants.
        $product = $this->product('VAR', ['stock' => 0, 'has_variants' => true]);
        ProductVariant::create([
            'product_id' => $product->id, 'organization_id' => $this->org->id, 'sku' => 'VAR-L',
            'option_values' => ['Size' => 'L'], 'stock' => 7, 'min_stock' => 0, 'is_active' => true, 'position' => 0,
        ]);

        $import = $this->import([$this->row('VAR', ['tracking_type' => 'serial', 'stock' => 0])]);

        $this->assertCount(1, $import->getStats()['errors']);
        $this->assertSame(['none', null], $this->tracking('VAR'));
    }

    public function test_a_row_cannot_switch_to_serial_and_book_stock_at_once(): void
    {
        $this->product('EMPTY', ['stock' => 0]);

        $import = $this->import([$this->row('EMPTY', ['tracking_type' => 'serial', 'stock' => 5])]);

        $this->assertSame(
            ['The tracking type cannot change to serial in a row that also sets stock: import it with stock 0, then add the stock with its serial records. The row was skipped.'],
            $import->getStats()['errors'][0]['errors'],
        );
        $product = Product::where('sku', 'EMPTY')->sole();
        $this->assertSame('none', $product->tracking_type->value);
        $this->assertSame(0, (int) $product->stock);
    }

    public function test_a_spreadsheet_true_or_false_is_a_row_error(): void
    {
        $this->product('SER', ['tracking_type' => 'serial', 'verify_serial_scan' => 'optional', 'stock' => 0]);

        $import = $this->import([
            $this->row('SER', ['verify_serial_scan' => false, 'stock' => 0]),
            $this->row('BOOL', ['tracking_type' => true]),
        ]);

        $errors = collect($import->getStats()['errors'])->keyBy('row');
        $this->assertSame(['Verify serial scan must be required or optional.'], $errors[2]['errors']);
        $this->assertSame(['Tracking type must be none, batch or serial.'], $errors[3]['errors']);
        $this->assertSame(['serial', 'optional'], $this->tracking('SER'));
    }

    public function test_the_tracking_type_can_change_on_a_product_with_nothing_on_hand(): void
    {
        $this->product('EMPTY', ['stock' => 0]);

        $import = $this->import([$this->row('EMPTY', ['tracking_type' => 'serial', 'stock' => 0])]);

        $this->assertSame([], $import->getStats()['errors']);
        $this->assertSame(['serial', null], $this->tracking('EMPTY'));
    }

    public function test_the_same_tracking_type_is_accepted_on_a_stocked_product(): void
    {
        $this->product('SER', ['tracking_type' => 'serial', 'stock' => 3]);

        $import = $this->import([$this->row('SER', ['tracking_type' => 'SERIAL', 'stock' => 3])]);

        $this->assertSame([], $import->getStats()['errors']);
        $this->assertSame(['serial', null], $this->tracking('SER'));
    }

    public function test_an_exported_file_imports_back_unchanged(): void
    {
        $this->product('SER-OPT', ['tracking_type' => 'serial', 'verify_serial_scan' => 'optional', 'stock' => 2]);
        $this->product('SER-DEFAULT', ['tracking_type' => 'serial', 'stock' => 2]);
        $this->product('BATCH', ['tracking_type' => 'batch', 'stock' => 2]);

        $export = new ProductsExport($this->org->id);
        $headings = array_map(fn (string $h) => Str::slug($h, '_'), $export->headings());
        $rows = $export->query()->get()->map(fn ($p) => array_combine($headings, $export->map($p)))->all();

        $import = $this->import($rows);

        $this->assertSame([], $import->getStats()['errors']);
        $this->assertSame(['serial', 'optional'], $this->tracking('SER-OPT'));
        $this->assertSame(['serial', null], $this->tracking('SER-DEFAULT'));
        $this->assertSame(['batch', null], $this->tracking('BATCH'));
    }

    public function test_the_import_template_lists_both_columns(): void
    {
        $csv = $this->actingAs($this->importer)->get(route('import-export.download-template'))->streamedContent();
        $header = str_getcsv(strtok($csv, "\n"), escape: '');

        $this->assertContains('tracking_type', $header);
        $this->assertContains('verify_serial_scan', $header);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(string $sku, array $attributes = []): Product
    {
        return Product::create(array_merge([
            'organization_id' => $this->org->id, 'sku' => $sku, 'name' => 'Product '.$sku,
            'price' => 10, 'currency' => 'USD', 'stock' => 1, 'min_stock' => 0,
        ], $attributes));
    }

    private function serial(Product $product, string $number): void
    {
        ProductSerial::create([
            'organization_id' => $this->org->id,
            'product_id' => $product->id,
            'serial_number' => $number,
            'status' => ProductSerial::STATUS_AVAILABLE,
        ]);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function row(string $sku, array $values = []): array
    {
        return array_merge(['sku' => $sku, 'name' => 'Product '.$sku, 'price' => 10, 'stock' => 1], $values);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function import(array $rows): ProductsImport
    {
        $import = new ProductsImport($this->org->id, $this->importer);
        $import->collection(new Collection(array_map(fn (array $row) => collect($row), $rows)));

        return $import;
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    private function tracking(string $sku): array
    {
        $product = Product::where('sku', $sku)->sole();

        return [$product->tracking_type->value, $product->verify_serial_scan];
    }
}
