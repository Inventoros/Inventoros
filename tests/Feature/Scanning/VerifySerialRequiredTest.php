<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Fulfillment\Services\ShipmentService;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Scanning\Models\ScanSessionUnit;
use App\Domains\Stock\Models\ProductSerial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

/**
 * Verify asks for the serial of a serial-tracked product on the document,
 * unless the product accepts its plain barcode (verify_serial_scan
 * "optional").
 */
final class VerifySerialRequiredTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_plain_barcode_of_a_serial_product_on_the_order_is_refused_with_a_code(): void
    {
        [$product] = $this->serialProduct('CAM', 3);
        $order = $this->order([[$product, 2]]);
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 1], 'plain-1')
            ->assertStatus(422)
            ->assertJsonPath('scan.outcome', 'refused')
            ->assertJsonPath('scan.message', 'Scan the serial number of CAM.')
            ->assertJsonPath('scan.refusal_code', 'serial_required')
            ->assertJsonPath('session.lines.0.quantity', 0);

        // A retry of the same scan gets the same answer, code included.
        $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 1], 'plain-1')
            ->assertStatus(422)
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('scan.refusal_code', 'serial_required');

        $this->assertSame('serial_required', Scan::where('client_id', 'plain-1')->sole()->refusal_code);
        $this->assertSame(0, ScanSessionUnit::count());
    }

    public function test_required_setting_refuses_like_the_default(): void
    {
        [$product] = $this->serialProduct('CAM', 3, 'required');
        $order = $this->order([[$product, 1]]);
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('scan.refusal_code', 'serial_required');
    }

    public function test_serial_scan_is_accepted_whatever_the_setting(): void
    {
        foreach ([null, 'required', 'optional'] as $index => $setting) {
            [$product, $serials] = $this->serialProduct('CAM'.$index, 2, $setting);
            $order = $this->order([[$product, 1]]);
            $user = $this->workerFor('verify');
            $session = $this->sessionId($user, 'verify', 'order', $order->id);

            $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[0]->id, 'quantity' => 1])
                ->assertOk()
                ->assertJsonPath('scan.outcome', 'recorded')
                ->assertJsonMissingPath('scan.refusal_code')
                ->assertJsonPath('session.lines.0.quantity', 1);
        }
    }

    public function test_optional_setting_records_the_plain_barcode_as_before(): void
    {
        [$product] = $this->serialProduct('CAM', 3, 'optional');
        $order = $this->order([[$product, 2]]);
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 2])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'recorded')
            ->assertJsonPath('scan.message', 'CAM: 2 of 2.')
            ->assertJsonMissingPath('scan.refusal_code');

        $this->complete($user, $session)->assertOk()->assertJsonPath('session.summary.result', 'match');
    }

    public function test_batch_tracked_and_untracked_products_are_unaffected(): void
    {
        $lot = $this->product('LOT', 'Lot', 10, $this->binA);
        $lot->forceFill(['tracking_type' => 'batch'])->save();
        $order = $this->order([[$lot->fresh(), 2], [$this->bolt, 1]]);
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $lot->id, 'quantity' => 2])
            ->assertOk()->assertJsonPath('scan.outcome', 'recorded');
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 1])
            ->assertOk()->assertJsonPath('scan.outcome', 'recorded');
    }

    public function test_variant_line_of_a_serial_product_is_not_refused(): void
    {
        [$product] = $this->serialProduct('CAM', 2);
        $variant = ProductVariant::create([
            'product_id' => $product->id, 'organization_id' => $this->organization->id, 'sku' => 'CAM-L',
            'option_values' => ['Size' => 'L'], 'stock' => 5, 'min_stock' => 0, 'is_active' => true, 'position' => 0,
        ]);
        $order = $this->order([[$product, 1]]);
        $order->items[0]->forceFill(['product_variant_id' => $variant->id])->save();
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 1])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'recorded');
    }

    public function test_serial_product_not_on_the_document_is_recorded_as_an_extra(): void
    {
        [$product] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$this->bolt, 1]]);
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 1])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'recorded')
            ->assertJsonPath('scan.message', 'CAM is not on '.$order->order_number.'.');

        // Scanned again, it is still an extra, not a line of the document.
        $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 1])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'recorded');
    }

    public function test_verify_of_a_shipment_also_asks_for_the_serial(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $this->actingAs($this->admin);
        $shipment = app(ShipmentService::class)->create($order, ['carrier' => 'manual', 'items' => [['order_item_id' => $order->items[0]->id, 'quantity' => 1]]], $this->admin);
        $this->app['auth']->forgetGuards();

        $user = $this->workerFor('verify', ['view_shipments']);
        $session = $this->sessionId($user, 'verify', 'shipment', $shipment->id);

        $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('scan.refusal_code', 'serial_required');
        $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[0]->id, 'quantity' => 1])
            ->assertOk();
    }

    public function test_other_refusals_carry_no_code(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 2]]);
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[0]->id, 'quantity' => 2])
            ->assertStatus(422)
            ->assertJsonPath('scan.message', 'Scan serials one at a time.')
            ->assertJsonMissingPath('scan.refusal_code');
    }

    public function test_the_history_shows_the_refusal_code(): void
    {
        [$product] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('history.0.refusal_code', 'serial_required');
    }

    /**
     * @return array{0: Product, 1: list<ProductSerial>}
     */
    private function serialProduct(string $sku, int $count, ?string $verifySerialScan = null): array
    {
        $product = $this->product($sku, 'Serial '.$sku, $count, $this->binA);
        $product->forceFill(['tracking_type' => 'serial', 'verify_serial_scan' => $verifySerialScan])->save();

        $serials = [];
        for ($i = 1; $i <= $count; $i++) {
            $serials[] = ProductSerial::create([
                'organization_id' => $this->organization->id,
                'product_id' => $product->id,
                'serial_number' => "{$sku}-{$i}",
                'status' => ProductSerial::STATUS_AVAILABLE,
            ]);
        }

        return [$product->fresh(), $serials];
    }
}
