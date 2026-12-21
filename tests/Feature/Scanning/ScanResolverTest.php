<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Catalog\Services\ScanLookupService;
use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Purchasing\Models\Supplier;
use App\Domains\Sales\Models\Order;
use App\Domains\Scanning\Services\ScanResolver;
use App\Domains\Stock\Models\ProductBatch;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\ProductSerial;
use App\Domains\Stock\Models\StockAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ScanResolverTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private ScanResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create();
        $this->resolver = app(ScanResolver::class);
    }

    private function product(string $sku, ?Organization $org = null, array $extra = []): Product
    {
        return Product::factory()->create(['organization_id' => ($org ?? $this->org)->id, 'sku' => $sku] + $extra);
    }

    private function batch(Product $product, string $number, ?Organization $org = null): ProductBatch
    {
        return ProductBatch::create([
            'organization_id' => ($org ?? $this->org)->id, 'product_id' => $product->id,
            'batch_number' => $number, 'quantity' => 5,
        ]);
    }

    private function order(string $number, ?Organization $org = null): Order
    {
        return Order::create([
            'organization_id' => ($org ?? $this->org)->id, 'order_number' => $number, 'status' => 'pending',
            'customer_name' => 'Buyer', 'order_date' => now()->toDateString(), 'subtotal' => 10, 'total' => 10, 'currency' => 'USD',
        ]);
    }

    public function test_existing_matches_are_unchanged(): void
    {
        $product = $this->product('SKU-ONE', null, ['barcode' => '4006381333931']);
        $other = $this->product('SKU-TWO');
        $variant = ProductVariant::create([
            'organization_id' => $this->org->id, 'product_id' => $other->id, 'sku' => 'VAR-1',
            'barcode' => '9780201379624', 'title' => 'Blue', 'option_values' => [], 'is_active' => true,
        ]);
        $location = ProductLocation::factory()->create(['organization_id' => $this->org->id, 'code' => 'BIN-9']);
        $lookup = app(ScanLookupService::class);

        foreach (['4006381333931', 'SKU-ONE', 'sku-one', '9780201379624', route('products.show', $product->id), 'LOC:BIN-9'] as $code) {
            $expected = $lookup->resolve($this->org->id, $code);
            $this->assertNotNull($expected, $code);
            $actual = $this->resolver->resolve($this->org->id, $code);

            $this->assertSame($expected['type'], $actual['type'], $code);
            if ($expected['type'] === 'location') {
                $this->assertTrue($expected['location']->is($actual['location']), $code);
                $this->assertTrue($actual['location']->is($location));
            } else {
                $this->assertTrue($expected['product']->is($actual['product']), $code);
                $this->assertSame($expected['variant']?->id, $actual['variant']?->id, $code);
                $this->assertNull($actual['batch']);
                $this->assertNull($actual['serial']);
                $this->assertNull($actual['parsed']);
            }
        }
        $this->assertSame($variant->id, $this->resolver->resolve($this->org->id, '9780201379624')['variant']->id);
    }

    public function test_batch_number_resolves_to_product_and_batch(): void
    {
        $product = $this->product('P1');
        $batch = $this->batch($product, 'LOT-77');

        $result = $this->resolver->resolve($this->org->id, ' LOT-77 ');

        $this->assertSame('product', $result['type']);
        $this->assertTrue($result['product']->is($product));
        $this->assertTrue($result['batch']->is($batch));
        $this->assertNull($result['serial']);
    }

    public function test_batch_number_shared_by_two_products_is_no_match(): void
    {
        $this->batch($this->product('P1'), 'SHARED');
        $this->batch($this->product('P2'), 'SHARED');

        $this->assertNull($this->resolver->resolve($this->org->id, 'SHARED'));
    }

    public function test_batch_number_shared_by_two_products_resolves_within_product_scope(): void
    {
        $one = $this->product('P1');
        $two = $this->product('P2');
        $this->batch($one, 'SHARED');
        $wanted = $this->batch($two, 'SHARED');

        $result = $this->resolver->resolve($this->org->id, 'SHARED', null, [$two->id]);

        $this->assertTrue($result['product']->is($two));
        $this->assertTrue($result['batch']->is($wanted));
        $this->assertNull($this->resolver->resolve($this->org->id, 'SHARED', null, [$two->id, $one->id]));
    }

    public function test_serial_number_resolves_to_product_and_serial(): void
    {
        $product = $this->product('P1');
        $serial = ProductSerial::create([
            'organization_id' => $this->org->id, 'product_id' => $product->id, 'serial_number' => 'SN-0001', 'status' => 'available',
        ]);

        $result = $this->resolver->resolve($this->org->id, 'SN-0001');

        $this->assertSame('product', $result['type']);
        $this->assertTrue($result['product']->is($product));
        $this->assertTrue($result['serial']->is($serial));
        $this->assertNull($result['batch']);
    }

    public function test_expected_document_wins_over_product_with_same_code(): void
    {
        $this->product('SAME-1');
        $order = $this->order('SAME-1');

        $expected = $this->resolver->resolve($this->org->id, 'SAME-1', 'order');
        $plain = $this->resolver->resolve($this->org->id, 'SAME-1');

        $this->assertSame('document', $expected['type']);
        $this->assertSame('order', $expected['document_type']);
        $this->assertTrue($expected['document']->is($order));
        $this->assertSame('product', $plain['type']);
    }

    public function test_documents_resolve_after_products_when_not_expected(): void
    {
        $supplier = Supplier::create(['organization_id' => $this->org->id, 'name' => 'Acme']);
        $po = PurchaseOrder::create([
            'organization_id' => $this->org->id, 'supplier_id' => $supplier->id, 'po_number' => 'PO-55',
            'status' => 'draft', 'order_date' => now()->toDateString(), 'subtotal' => 1, 'tax' => 0, 'total' => 1, 'currency' => 'USD',
        ]);
        $order = $this->order('ORD-55');
        $creator = User::factory()->create(['organization_id' => $this->org->id]);
        $audit = StockAudit::create([
            'organization_id' => $this->org->id, 'audit_number' => 'AUD-55', 'name' => 'A', 'status' => 'draft', 'audit_type' => 'full',
            'created_by' => $creator->id,
        ]);
        $shipment = Shipment::create([
            'organization_id' => $this->org->id, 'order_id' => $order->id, 'carrier' => 'manual',
            'status' => 'pending', 'tracking_number' => 'TRK-55',
        ]);

        $cases = [
            'PO-55' => ['purchase_order', $po],
            'ORD-55' => ['order', $order],
            'AUD-55' => ['stock_audit', $audit],
            'TRK-55' => ['shipment', $shipment],
            'SHP:'.$shipment->id => ['shipment', $shipment],
            'shp:'.$shipment->id => ['shipment', $shipment],
        ];
        foreach ($cases as $code => [$type, $model]) {
            $result = $this->resolver->resolve($this->org->id, (string) $code);
            $this->assertSame('document', $result['type'], (string) $code);
            $this->assertSame($type, $result['document_type'], (string) $code);
            $this->assertTrue($result['document']->is($model), (string) $code);
        }
        $this->assertNull($this->resolver->resolve($this->org->id, 'SHP:abc'));
        $this->assertNull($this->resolver->resolve($this->org->id, 'SHP:'.($shipment->id + 100)));
    }

    public function test_parse_hook_runs_only_when_nothing_matched(): void
    {
        $product = $this->product('P1', null, ['barcode' => '0123456789012']);
        $calls = [];
        add_filter('scan_lookup.parse', function ($parsed, $code, $organizationId) use (&$calls, $product) {
            $calls[] = [$code, $organizationId];

            return $code === 'RAW-GS1' ? ['gtin' => $product->barcode, 'lot' => 'L1'] : $parsed;
        });
        $batch = $this->batch($product, 'L1');
        $this->batch($product, 'OTHER');

        $this->resolver->resolve($this->org->id, '0123456789012');
        $this->assertSame([], $calls);

        $result = $this->resolver->resolve($this->org->id, 'RAW-GS1');

        $this->assertSame([['RAW-GS1', $this->org->id]], $calls);
        $this->assertSame('product', $result['type']);
        $this->assertTrue($result['product']->is($product));
        $this->assertTrue($result['batch']->is($batch));
        $this->assertEquals(['gtin' => $product->barcode, 'lot' => 'L1'], $result['parsed']);
    }

    public function test_without_document_types_a_document_number_reaches_the_parse_hook(): void
    {
        $product = $this->product('P1', null, ['barcode' => '0123456789012']);
        $order = $this->order('ORD-77');
        $calls = [];
        add_filter('scan_lookup.parse', function ($parsed, $code) use (&$calls, $product) {
            $calls[] = $code;

            return $code === 'ORD-77' ? ['gtin' => $product->barcode] : $parsed;
        });

        $all = $this->resolver->resolve($this->org->id, 'ORD-77');
        $this->assertSame('document', $all['type']);
        $this->assertTrue($all['document']->is($order));
        $this->assertSame([], $calls);

        $none = $this->resolver->resolve($this->org->id, 'ORD-77', 'order', null, []);
        $this->assertSame(['ORD-77'], $calls);
        $this->assertSame('product', $none['type']);
        $this->assertTrue($none['product']->is($product));

        $poOnly = $this->resolver->resolve($this->org->id, 'ORD-77', null, null, ['purchase_order']);
        $this->assertSame('product', $poOnly['type']);
    }

    public function test_parse_hook_serial_is_looked_up_within_the_product(): void
    {
        $product = $this->product('P1', null, ['barcode' => '0123456789012']);
        $other = $this->product('P2');
        $serial = ProductSerial::create(['organization_id' => $this->org->id, 'product_id' => $product->id, 'serial_number' => 'S1', 'status' => 'available']);
        ProductSerial::create(['organization_id' => $this->org->id, 'product_id' => $other->id, 'serial_number' => 'S2', 'status' => 'available']);
        add_filter('scan_lookup.parse', fn ($parsed, $code) => ['gtin' => '0123456789012', 'serial' => $code === 'X-S1' ? 'S1' : 'S2']);

        $this->assertTrue($this->resolver->resolve($this->org->id, 'X-S1')['serial']->is($serial));
        $this->assertNull($this->resolver->resolve($this->org->id, 'X-S2')['serial']);
    }

    public function test_parse_hook_with_unknown_gtin_is_no_match(): void
    {
        add_filter('scan_lookup.parse', fn () => ['gtin' => '9999999999999']);

        $this->assertNull($this->resolver->resolve($this->org->id, 'RAW'));
    }

    public function test_other_organization_records_never_match(): void
    {
        $other = Organization::factory()->create();
        $product = $this->product('FOREIGN-SKU', $other);
        $this->batch($product, 'FOREIGN-LOT', $other);
        ProductSerial::create(['organization_id' => $other->id, 'product_id' => $product->id, 'serial_number' => 'FOREIGN-SN', 'status' => 'available']);
        $this->order('FOREIGN-ORD', $other);

        foreach (['FOREIGN-SKU', 'FOREIGN-LOT', 'FOREIGN-SN', 'FOREIGN-ORD'] as $code) {
            $this->assertNull($this->resolver->resolve($this->org->id, $code), $code);
            $this->assertNull($this->resolver->resolve($this->org->id, $code, 'order'), $code);
        }
        $this->assertNotNull($this->resolver->resolve($other->id, 'FOREIGN-LOT'));
    }

    public function test_overlong_code_returns_null(): void
    {
        $this->assertNull($this->resolver->resolve($this->org->id, str_repeat('A', 2049)));
        $this->assertNull($this->resolver->resolve($this->org->id, '   '));
    }
}
