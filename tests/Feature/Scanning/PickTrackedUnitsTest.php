<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Fulfillment\Services\ShipmentService;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Models\ActivityLog;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Models\OrderItem;
use App\Domains\Sales\Models\OrderItemBatchAllocation;
use App\Domains\Sales\Services\OrderService;
use App\Domains\Scanning\Models\ScanSession;
use App\Domains\Scanning\Models\ScanSessionLine;
use App\Domains\Scanning\Models\ScanSessionUnit;
use App\Domains\Stock\Models\ProductBatch;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\ProductLocationStock;
use App\Domains\Stock\Models\ProductSerial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

/**
 * Serial and lot capture at pick: the scanned serial or batch is recorded on
 * the session at scan time, and written to the order line's allocation only
 * when the pick is handed off.
 */
final class PickTrackedUnitsTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_product_barcode_on_serial_line_asks_for_serial(): void
    {
        [$product] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $user = $this->workerFor('pick');
        $session = $this->sessionId($user, 'pick', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $product->id, 'location_id' => $this->binA->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('scan.outcome', 'refused')
            ->assertJsonPath('scan.message', 'Scan the serial number of CAM.')
            ->assertJsonPath('session.lines.0.quantity', 0)
            ->assertJsonPath('session.lines.0.tracking', 'serial');

        $this->assertSame(0, ScanSessionUnit::count());
    }

    public function test_scanning_assigned_serial_confirms_without_edit_products(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $item = $order->items[0];
        $this->assertSame([$serials[0]->id, $serials[1]->id], $this->pinned($item));

        $user = $this->workerFor('pick');
        $session = $this->sessionId($user, 'pick', 'order', $order->id);

        $this->pickSerial($user, $session, $serials[0])->assertOk()
            ->assertJsonPath('scan.outcome', 'recorded')
            ->assertJsonPath('session.lines.0.quantity', 1)
            ->assertJsonPath('session.lines.0.units.0.serial', 'CAM-1');
        $this->pickSerial($user, $session, $serials[1])->assertOk();

        $this->complete($user, $session)->assertOk()->assertJsonPath('session.status', 'completed');

        $this->assertSame([$serials[0]->id, $serials[1]->id], $this->pinned($item));
        $this->assertSame(0, ActivityLog::where('action', 'like', 'scanned_%')->count());
        $this->assertSame(2, ScanSessionUnit::count());
        $this->assertSame(1, Shipment::count());
    }

    public function test_scanning_other_serial_swaps_on_completion(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $item = $order->items[0];
        $user = $this->workerFor('pick', ['edit_products']);
        $session = $this->sessionId($user, 'pick', 'order', $order->id);

        $this->pickSerial($user, $session, $serials[2])->assertOk()->assertJsonPath('scan.outcome', 'recorded');
        $this->pickSerial($user, $session, $serials[0])->assertOk();

        // Scanning changes nothing in core: the swap waits for completion.
        $this->assertSame(ProductSerial::STATUS_AVAILABLE, $serials[2]->fresh()->status);
        $this->assertSame([$serials[0]->id, $serials[1]->id], $this->pinned($item));

        $this->complete($user, $session)->assertOk();

        // CAM-1 was scanned too, so CAM-2 is the one swapped out.
        $this->assertSame([$serials[0]->id, $serials[2]->id], $this->pinned($item));
        $this->assertSame(ProductSerial::STATUS_AVAILABLE, $serials[1]->fresh()->status);
        $this->assertNull($serials[1]->fresh()->order_item_id);
        $this->assertSame(1, ActivityLog::where('action', 'scanned_serial_swapped')->count());
        $this->assertSame(1, Shipment::count());
    }

    public function test_swap_refused_without_edit_products(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $user = $this->workerFor('pick');
        $session = $this->sessionId($user, 'pick', 'order', $order->id);

        $response = $this->pickSerial($user, $session, $serials[2])
            ->assertStatus(422)
            ->assertJsonPath('scan.outcome', 'refused');
        $this->assertStringContainsString('CAM-1, CAM-2', (string) $response->json('scan.message'));

        $this->assertSame(0, ScanSessionUnit::count());
        $this->assertSame(0, (int) ScanSessionLine::where('scan_session_id', $session)->sum('quantity'));
    }

    public function test_same_serial_in_two_open_sessions_is_refused(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $first = $this->workerFor('pick');
        $second = $this->workerFor('pick');
        $a = $this->sessionId($first, 'pick', 'order', $order->id);
        $b = $this->sessionId($second, 'pick', 'order', $order->id);

        $this->pickSerial($first, $a, $serials[0])->assertOk();
        $this->pickSerial($second, $b, $serials[0])
            ->assertStatus(422)
            ->assertJsonPath('scan.outcome', 'refused');
        $this->pickSerial($first, $a, $serials[0])->assertStatus(422);

        // A race got the same serial into both sessions anyway.
        $line = ScanSessionLine::where('scan_session_id', $b)->sole();
        $line->forceFill(['quantity' => 1])->save();
        ScanSessionUnit::create([
            'organization_id' => $this->organization->id,
            'scan_session_line_id' => $line->id,
            'product_serial_id' => $serials[0]->id,
            'quantity' => 1,
        ]);

        $this->complete($first, $a)->assertOk();
        $this->complete($second, $b)
            ->assertStatus(422)
            ->assertJsonPath('rescan.0.code', 'CAM-1');

        $this->assertSame(1, Shipment::count());
        $this->assertSame(ScanSession::OPEN, ScanSession::find($b)->status);
    }

    public function test_restricted_user_cannot_swap_into_hidden_warehouse_stock(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        // Half the stock sits in the annex, a warehouse the picker cannot see.
        ProductLocationStock::where('product_id', $product->id)->update(['quantity' => 2]);
        ProductLocationStock::create([
            'organization_id' => $this->organization->id,
            'product_id' => $product->id,
            'location_id' => $this->annexBin->id,
            'quantity' => 2,
        ]);
        $order = $this->order([[$product, 2]], ['warehouse_id' => $this->main->id]);
        $item = $order->items[0];
        $user = $this->restrictTo($this->workerFor('pick', ['edit_products']), $this->main);
        $session = $this->sessionId($user, 'pick', 'order', $order->id);
        $before = $this->serialState();

        $this->pickSerial($user, $session, $serials[3])
            ->assertStatus(422)
            ->assertJsonPath('scan.outcome', 'refused')
            ->assertJsonPath('scan.message', 'Scan an assigned unit of CAM (CAM-1, CAM-2). Its stock is also in warehouses you cannot access.');
        $this->assertSame(0, ScanSessionUnit::count());

        // The serials core assigned can still be picked.
        $this->pickSerial($user, $session, $serials[0])->assertOk();
        $this->pickSerial($user, $session, $serials[1])->assertOk();
        $this->complete($user, $session)->assertOk();

        $this->assertSame($before, $this->serialState());
        $this->assertSame([$serials[0]->id, $serials[1]->id], $this->pinned($item));
    }

    public function test_completion_refused_when_order_cancelled_meanwhile(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $user = $this->workerFor('pick', ['edit_products']);
        $session = $this->sessionId($user, 'pick', 'order', $order->id);

        $this->pickSerial($user, $session, $serials[0])->assertOk();
        $this->pickSerial($user, $session, $serials[2])->assertOk();

        app(OrderService::class)->cancel($order->fresh(), $this->admin);
        $afterCancel = $this->serialState();

        $this->complete($user, $session)->assertStatus(422);

        $this->assertSame(0, Shipment::count());
        $this->assertSame($afterCancel, $this->serialState());
        $this->assertSame(ScanSession::OPEN, ScanSession::find($session)->status);
    }

    public function test_completion_rolls_back_when_a_unit_became_invalid(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $user = $this->workerFor('pick', ['edit_products']);
        $session = $this->sessionId($user, 'pick', 'order', $order->id);

        // Both scans swap: CAM-3 is applied first, then CAM-4 fails.
        $this->pickSerial($user, $session, $serials[2])->assertOk();
        $this->pickSerial($user, $session, $serials[3])->assertOk();
        $serials[3]->fresh()->forceFill(['status' => ProductSerial::STATUS_DAMAGED])->save();
        $before = $this->serialState();

        $this->complete($user, $session)
            ->assertStatus(422)
            ->assertJsonPath('refused', true)
            ->assertJsonCount(1, 'rescan')
            ->assertJsonPath('rescan.0.code', 'CAM-4');

        $this->assertSame(0, Shipment::count());
        $this->assertSame($before, $this->serialState());
        $this->assertSame(0, ActivityLog::where('action', 'like', 'scanned_%')->count());
        $this->assertSame(ScanSession::OPEN, ScanSession::find($session)->status);
    }

    public function test_cancelled_session_units_do_not_protect_serials(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $item = $order->items[0];
        $first = $this->workerFor('pick');
        $a = $this->sessionId($first, 'pick', 'order', $order->id);
        $this->pickSerial($first, $a, $serials[0])->assertOk();
        $this->cancel($first, $a)->assertOk();

        $second = $this->workerFor('pick', ['edit_products']);
        $b = $this->sessionId($second, 'pick', 'order', $order->id);
        $this->pickSerial($second, $b, $serials[2])->assertOk();
        $this->complete($second, $b)->assertOk();

        // CAM-1 was only scanned in the cancelled session, so it was free to
        // be swapped out (the lowest unprotected pin).
        $this->assertSame(ProductSerial::STATUS_AVAILABLE, $serials[0]->fresh()->status);
        $this->assertSame([$serials[1]->id, $serials[2]->id], $this->pinned($item));
    }

    public function test_swap_refused_on_line_partly_shipped_elsewhere(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $this->actingAs($this->admin);
        app(ShipmentService::class)->create($order, ['carrier' => 'manual', 'items' => [['order_item_id' => $order->items[0]->id, 'quantity' => 1]]], $this->admin);
        $this->app['auth']->forgetGuards();

        $user = $this->workerFor('pick', ['edit_products']);
        $session = $this->sessionId($user, 'pick', 'order', $order->id);

        $this->pickSerial($user, $session, $serials[2])
            ->assertStatus(422)
            ->assertJsonPath('scan.outcome', 'refused');
        $this->assertSame(0, ScanSessionUnit::count());

        // Confirming an assigned serial is still fine.
        $this->pickSerial($user, $session, $serials[1])->assertOk();
    }

    public function test_batch_scan_moves_allocation_on_completion(): void
    {
        $product = $this->batchProduct('MILK');
        $early = $this->batch($product, 'L-EARLY', 5, now()->addMonth());
        $late = $this->batch($product, 'L-LATE', 5, now()->addMonths(6));
        $order = $this->order([[$product, 3]]);
        $item = $order->items[0];
        $this->assertSame([$early->id => 3], $this->allocations($item));

        $user = $this->workerFor('pick', ['edit_products']);
        $session = $this->sessionId($user, 'pick', 'order', $order->id);

        // A product barcode alone does not count on a batch line.
        $this->scan($user, $session, ['product_id' => $product->id, 'location_id' => $this->binA->id, 'quantity' => 3])
            ->assertStatus(422)
            ->assertJsonPath('scan.message', 'Scan the batch number of MILK.');

        $this->scan($user, $session, ['product_id' => $product->id, 'batch_id' => $late->id, 'location_id' => $this->binA->id, 'quantity' => 3])
            ->assertOk()
            ->assertJsonPath('session.lines.0.quantity', 3)
            ->assertJsonPath('session.lines.0.units.0.batch', 'L-LATE')
            ->assertJsonPath('session.lines.0.units.0.quantity', 3);
        $this->assertSame([$early->id => 3], $this->allocations($item));

        $this->complete($user, $session)->assertOk();

        $this->assertSame([$late->id => 3], $this->allocations($item));
        $this->assertSame(5, (int) $early->fresh()->quantity);
        $this->assertSame(2, (int) $late->fresh()->quantity);
    }

    public function test_batch_number_shared_with_another_product_resolves_within_the_order(): void
    {
        $product = $this->batchProduct('MILK');
        $this->batch($product, 'LOT-7', 5, now()->addMonth());
        $other = $this->batchProduct('CREAM');
        $this->batch($other, 'LOT-7', 5, now()->addMonth());
        $order = $this->order([[$product, 2]]);
        $user = $this->workerFor('pick');
        $session = $this->sessionId($user, 'pick', 'order', $order->id);

        // Without the order to narrow it, the shared number matches nothing.
        $this->resolveCode($user, 'LOT-7')->assertNotFound();

        $this->resolveCode($user, 'LOT-7', ['session_id' => $session])
            ->assertOk()
            ->assertJsonPath('product.id', $product->id)
            ->assertJsonPath('batch.batch_number', 'LOT-7');
    }

    public function test_batch_confirmed_in_the_session_is_not_taken_back(): void
    {
        $product = $this->batchProduct('MILK');
        $early = $this->batch($product, 'L-EARLY', 3, now()->addMonth());
        $mid = $this->batch($product, 'L-MID', 2, now()->addMonths(2));
        $late = $this->batch($product, 'L-LATE', 5, now()->addMonths(6));
        $order = $this->order([[$product, 5]]);
        $item = $order->items[0];
        $this->assertSame([$early->id => 3, $mid->id => 2], $this->allocations($item));

        $user = $this->workerFor('pick', ['edit_products']);
        $session = $this->sessionId($user, 'pick', 'order', $order->id);
        $this->scan($user, $session, ['product_id' => $product->id, 'batch_id' => $mid->id, 'location_id' => $this->binA->id, 'quantity' => 2])->assertOk();
        $this->scan($user, $session, ['product_id' => $product->id, 'batch_id' => $late->id, 'location_id' => $this->binA->id, 'quantity' => 3])->assertOk();

        $this->complete($user, $session)->assertOk();

        // L-MID (latest expiry of the two) would be given back first if it
        // were not scanned; the move takes from L-EARLY instead.
        $this->assertSame([$mid->id => 2, $late->id => 3], $this->allocations($item));
        $this->assertSame(10, (int) ProductBatch::sum('quantity') + (int) OrderItemBatchAllocation::sum('quantity'));
    }

    public function test_partly_scanned_batch_gives_up_only_its_surplus(): void
    {
        $product = $this->batchProduct('MILK');
        $early = $this->batch($product, 'L-EARLY', 5, now()->addMonth());
        $late = $this->batch($product, 'L-LATE', 5, now()->addMonths(6));
        $order = $this->order([[$product, 5]]);
        $item = $order->items[0];
        $this->assertSame([$early->id => 5], $this->allocations($item));

        // Only two of the five were on the shelf; the rest came from L-LATE.
        $user = $this->workerFor('pick', ['edit_products']);
        $session = $this->sessionId($user, 'pick', 'order', $order->id);
        $this->scan($user, $session, ['product_id' => $product->id, 'batch_id' => $early->id, 'location_id' => $this->binA->id, 'quantity' => 2])->assertOk();
        $this->scan($user, $session, ['product_id' => $product->id, 'batch_id' => $late->id, 'location_id' => $this->binA->id, 'quantity' => 3])->assertOk();

        $this->complete($user, $session)->assertOk();

        $this->assertSame([$early->id => 2, $late->id => 3], $this->allocations($item));
        $this->assertSame(3, (int) $early->fresh()->quantity);
        $this->assertSame(2, (int) $late->fresh()->quantity);
    }

    public function test_another_open_sessions_batch_units_are_not_written_by_this_completion(): void
    {
        $product = $this->batchProduct('MILK');
        $first = $this->batch($product, 'L1', 5, now()->addMonth());
        $order = $this->order([[$product, 5]]);
        $item = $order->items[0];
        $second = $this->batch($product, 'L2', 5, now()->addMonths(6));
        $this->assertSame([$first->id => 5], $this->allocations($item));

        $b = $this->workerFor('pick', ['edit_products']);
        $a = $this->workerFor('pick', ['edit_products']);
        $sessionB = $this->sessionId($b, 'pick', 'order', $order->id);
        $sessionA = $this->sessionId($a, 'pick', 'order', $order->id);
        $this->scan($b, $sessionB, ['product_id' => $product->id, 'batch_id' => $second->id, 'location_id' => $this->binA->id, 'quantity' => 2])->assertOk();
        $this->scan($a, $sessionA, ['product_id' => $product->id, 'batch_id' => $second->id, 'location_id' => $this->binA->id, 'quantity' => 1])->assertOk();

        $this->complete($a, $sessionA)->assertOk();
        $this->cancel($b, $sessionB)->assertOk();

        // Only the one unit A picked moved to L2.
        $this->assertSame([$first->id => 4, $second->id => 1], $this->allocations($item));
        $this->assertSame(1, (int) $first->fresh()->quantity);
        $this->assertSame(4, (int) $second->fresh()->quantity);
        $this->assertEquals(['L1' => 1], ActivityLog::where('action', 'scanned_batch_moved')->sole()->properties['removed']);
    }

    public function test_large_batch_move_is_written_in_one_call(): void
    {
        $product = $this->batchProduct('MILK', 200);
        $b1 = $this->batch($product, 'B1', 1, now()->addMonth());
        $b2 = $this->batch($product, 'B2', 99, now()->addMonths(2));
        $order = $this->order([[$product, 100]]);
        $item = $order->items[0];
        $b3 = $this->batch($product, 'B3', 99, now()->addMonths(6));
        $this->assertSame([$b1->id => 1, $b2->id => 99], $this->allocations($item));

        $user = $this->workerFor('pick', ['edit_products']);
        $session = $this->sessionId($user, 'pick', 'order', $order->id);
        $this->scan($user, $session, ['product_id' => $product->id, 'batch_id' => $b3->id, 'location_id' => $this->binA->id, 'quantity' => 99])->assertOk();

        $this->complete($user, $session)->assertOk();

        $this->assertSame([$b1->id => 1, $b3->id => 99], $this->allocations($item));
        $this->assertSame(1, ActivityLog::where('action', 'like', 'scanned_batch_%')->count());
        $this->assertSame([0, 99, 0], [(int) $b1->fresh()->quantity, (int) $b2->fresh()->quantity, (int) $b3->fresh()->quantity]);
    }

    public function test_unit_on_a_line_whose_tracking_changed_must_be_rescanned(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $user = $this->workerFor('pick');
        $session = $this->sessionId($user, 'pick', 'order', $order->id);
        $this->pickSerial($user, $session, $serials[0])->assertOk();

        $product->forceFill(['tracking_type' => 'batch'])->save();

        $this->complete($user, $session)
            ->assertStatus(422)
            ->assertJsonPath('rescan.0.code', 'CAM-1')
            ->assertJsonPath('rescan.0.reason', 'This order line does not record serials.');
        $this->assertSame(0, Shipment::count());
    }

    public function test_serial_is_picked_on_a_line_freed_after_the_session_opened(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $other = $this->product('CABLE', 'Cable', 5, $this->binA);
        $order = $this->order([[$product, 2], [$other, 1]]);
        $item = $order->items[0];
        $shipments = app(ShipmentService::class);
        $shipment = $shipments->create($order, ['carrier' => 'manual', 'items' => [['order_item_id' => $item->id, 'quantity' => 2]]], $this->admin);

        $user = $this->workerFor('pick');
        $session = $this->sessionId($user, 'pick', 'order', $order->id);
        $this->assertSame(0, ScanSessionLine::where('scan_session_id', $session)->where('source_id', $item->id)->count());

        $shipments->cancel($shipment);

        $this->pickSerial($user, $session, $serials[0])->assertOk()
            ->assertJsonPath('scan.outcome', 'recorded')
            ->assertJsonPath('scan.message', 'Picked CAM serial CAM-1 from A-01 for '.$order->order_number.'.');

        $line = ScanSessionLine::where('scan_session_id', $session)->where('source_id', $item->id)->sole();
        $this->assertSame(1, (int) $line->quantity);
        $this->assertSame($serials[0]->id, (int) ScanSessionUnit::where('scan_session_line_id', $line->id)->sole()->product_serial_id);
    }

    public function test_undo_removes_recorded_unit(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $user = $this->workerFor('pick');
        $session = $this->sessionId($user, 'pick', 'order', $order->id);

        $scanId = $this->pickSerial($user, $session, $serials[0])->assertOk()->json('scan.id');
        $this->assertSame(1, ScanSessionUnit::count());

        $this->undo($user, $scanId)->assertOk()
            ->assertJsonPath('session.lines.0.quantity', 0)
            ->assertJsonPath('session.lines.0.units', []);
        $this->assertSame(0, ScanSessionUnit::count());

        // The serial is free to be picked again.
        $this->pickSerial($user, $session, $serials[0])->assertOk();
    }

    public function test_variant_line_of_tracked_product_picks_as_before(): void
    {
        [$product] = $this->serialProduct('CAM', 4);
        $variant = ProductVariant::create([
            'product_id' => $product->id, 'organization_id' => $this->organization->id, 'sku' => 'CAM-L',
            'option_values' => ['Size' => 'L'], 'stock' => 5, 'min_stock' => 0, 'is_active' => true, 'position' => 0,
        ]);
        $order = $this->order([[$product, 1]]);
        $order->items[0]->forceFill(['product_variant_id' => $variant->id])->save();
        $user = $this->workerFor('pick');
        $session = $this->sessionId($user, 'pick', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $product->id, 'variant_id' => $variant->id, 'location_id' => $this->binA->id, 'quantity' => 1])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'recorded');
        $this->complete($user, $session)->assertOk();

        $this->assertSame(0, ScanSessionUnit::count());
        $this->assertSame(0, ActivityLog::where('action', 'like', 'scanned_%')->count());
    }

    // ---------- verify ----------

    public function test_verify_reports_unit_not_on_order(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[0]->id, 'quantity' => 1])->assertOk();
        $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[3]->id, 'quantity' => 1])
            ->assertOk()
            ->assertJsonPath('scan.message', 'Serial CAM-4 is not allocated to '.$order->order_number.'. It is free: record it on Done.');

        // CAM-4 is free, so it could be recorded (VerifyFreeSerialTest); a
        // plain Done changes nothing and reports it.
        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'mismatch')
            ->assertJsonCount(1, 'session.summary.mismatched_units')
            ->assertJsonPath('session.summary.mismatched_units.0.code', 'CAM-4')
            ->assertJsonPath('session.summary.mismatched_units.0.type', 'serial')
            ->assertJsonPath('session.summary.mismatched_units.0.kind', 'free');
    }

    public function test_verify_does_not_flag_unit_shipped_separately(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $this->actingAs($this->admin);
        $shipments = app(ShipmentService::class);
        $shipments->create($order, ['carrier' => 'manual', 'items' => [['order_item_id' => $order->items[0]->id, 'quantity' => 1]]], $this->admin);
        $second = $shipments->create($order->fresh(), ['carrier' => 'manual', 'items' => [['order_item_id' => $order->items[0]->id, 'quantity' => 1]]], $this->admin);
        $this->app['auth']->forgetGuards();

        $user = $this->workerFor('verify', ['view_shipments']);
        $session = $this->sessionId($user, 'verify', 'shipment', $second->id);

        // Core does not know which serial went in which shipment: any serial
        // of the order is fine.
        $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[0]->id, 'quantity' => 1])->assertOk();

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'match')
            ->assertJsonPath('session.summary.mismatched_units', []);
    }

    public function test_verify_reports_batch_not_on_order(): void
    {
        $product = $this->batchProduct('MILK');
        $early = $this->batch($product, 'L-EARLY', 5, now()->addMonth());
        $order = $this->order([[$product, 2]]);
        $late = $this->batch($product, 'L-LATE', 5, now()->addMonths(6));
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $product->id, 'batch_id' => $early->id, 'quantity' => 1])->assertOk();
        $this->scan($user, $session, ['product_id' => $product->id, 'batch_id' => $late->id, 'quantity' => 1])
            ->assertOk()
            ->assertJsonPath('scan.message', 'Batch L-LATE is not allocated to '.$order->order_number.'.');

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'mismatch')
            ->assertJsonCount(1, 'session.summary.mismatched_units')
            ->assertJsonPath('session.summary.mismatched_units.0.type', 'batch')
            ->assertJsonPath('session.summary.mismatched_units.0.code', 'L-LATE')
            ->assertJsonPath('session.summary.mismatched_units.0.quantity', 1)
            ->assertJsonPath('session.summary.mismatched_units.0.kind', 'not_allocated');
    }

    public function test_verify_reports_batch_scanned_beyond_its_allocation(): void
    {
        $product = $this->batchProduct('MILK');
        $lotA = $this->batch($product, 'LOT-A', 1, now()->addMonth());
        $lotB = $this->batch($product, 'LOT-B', 20, now()->addMonths(6));
        $order = $this->order([[$product, 10]]);
        $this->assertSame([$lotA->id => 1, $lotB->id => 9], $this->allocations($order->items[0]));

        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $this->scan($user, $session, ['product_id' => $product->id, 'batch_id' => $lotA->id, 'quantity' => 10])->assertOk();

        // The line count matches; the lot does not.
        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'mismatch')
            ->assertJsonPath('session.summary.short', [])
            ->assertJsonPath('session.summary.over', [])
            ->assertJsonCount(1, 'session.summary.mismatched_units')
            ->assertJsonPath('session.summary.mismatched_units.0.type', 'batch')
            ->assertJsonPath('session.summary.mismatched_units.0.code', 'LOT-A')
            ->assertJsonPath('session.summary.mismatched_units.0.kind', 'surplus')
            ->assertJsonPath('session.summary.mismatched_units.0.scanned', 10)
            ->assertJsonPath('session.summary.mismatched_units.0.recorded', 1)
            ->assertJsonPath('session.summary.mismatched_units.0.surplus', 9)
            ->assertJsonPath('session.summary.mismatched_units.0.quantity', 9);
    }

    public function test_verify_still_checks_batches_scanned_before_the_order_was_edited(): void
    {
        $product = $this->batchProduct('MILK');
        $lotA = $this->batch($product, 'LOT-A', 1, now()->addMonth());
        $this->batch($product, 'LOT-B', 20, now()->addMonths(6));
        $order = $this->order([[$product, 10]]);

        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $this->scan($user, $session, ['product_id' => $product->id, 'batch_id' => $lotA->id, 'quantity' => 10])->assertOk();

        // The edit replaces the line (new id, allocated LOT-A 1 + LOT-B 8).
        \DB::transaction(fn () => app(OrderService::class)->replaceItems(
            Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail(),
            [['product_id' => $product->id, 'quantity' => 9, 'unit_price' => 10]],
        ));

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'mismatch')
            ->assertJsonPath('session.summary.document_changed', true)
            ->assertJsonPath('session.summary.extra', [])
            ->assertJsonCount(1, 'session.summary.over')
            ->assertJsonPath('session.summary.over.0.expected', 9)
            ->assertJsonPath('session.summary.over.0.scanned', 10)
            ->assertJsonCount(1, 'session.summary.mismatched_units')
            ->assertJsonPath('session.summary.mismatched_units.0.code', 'LOT-A')
            ->assertJsonPath('session.summary.mismatched_units.0.kind', 'surplus')
            ->assertJsonPath('session.summary.mismatched_units.0.scanned', 10)
            ->assertJsonPath('session.summary.mismatched_units.0.recorded', 1);

        // The units moved with the count to the current line.
        $current = ScanSessionLine::where('scan_session_id', $session)->where('quantity', '>', 0)->sole();
        $this->assertSame(10, (int) ScanSessionUnit::where('scan_session_line_id', $current->id)->sum('quantity'));
    }

    public function test_verify_matches_batches_scanned_as_allocated(): void
    {
        $product = $this->batchProduct('MILK');
        $lotA = $this->batch($product, 'LOT-A', 1, now()->addMonth());
        $lotB = $this->batch($product, 'LOT-B', 20, now()->addMonths(6));
        $order = $this->order([[$product, 10]]);

        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $this->scan($user, $session, ['product_id' => $product->id, 'batch_id' => $lotA->id, 'quantity' => 1])->assertOk();
        // Scanned in two goes: the batch is compared as a total.
        $this->scan($user, $session, ['product_id' => $product->id, 'batch_id' => $lotB->id, 'quantity' => 4])->assertOk();
        $this->scan($user, $session, ['product_id' => $product->id, 'batch_id' => $lotB->id, 'quantity' => 5])->assertOk();

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'match')
            ->assertJsonPath('session.summary.mismatched_units', []);
    }

    public function test_verify_of_a_picked_shipment_compares_with_the_batches_picked_into_it(): void
    {
        $product = $this->batchProduct('MILK');
        $lotA = $this->batch($product, 'LOT-A', 1, now()->addMonth());
        $lotB = $this->batch($product, 'LOT-B', 20, now()->addMonths(6));
        $order = $this->order([[$product, 10]]);

        $picker = $this->workerFor('pick');
        $pick = $this->sessionId($picker, 'pick', 'order', $order->id);
        $this->scan($picker, $pick, ['product_id' => $product->id, 'batch_id' => $lotA->id, 'location_id' => $this->binA->id, 'quantity' => 1])->assertOk();
        $this->scan($picker, $pick, ['product_id' => $product->id, 'batch_id' => $lotB->id, 'location_id' => $this->binA->id, 'quantity' => 4])->assertOk();
        $shipmentId = $this->complete($picker, $pick)->assertOk()->json('session.summary.shipment_id');

        $user = $this->workerFor('verify', ['view_shipments']);
        $session = $this->sessionId($user, 'verify', 'shipment', $shipmentId);
        $this->scan($user, $session, ['product_id' => $product->id, 'batch_id' => $lotB->id, 'quantity' => 5])->assertOk();

        // The order holds 9 of LOT-B, but this box was picked with 4.
        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'mismatch')
            ->assertJsonCount(1, 'session.summary.mismatched_units')
            ->assertJsonPath('session.summary.mismatched_units.0.code', 'LOT-B')
            ->assertJsonPath('session.summary.mismatched_units.0.kind', 'surplus')
            ->assertJsonPath('session.summary.mismatched_units.0.scanned', 5)
            ->assertJsonPath('session.summary.mismatched_units.0.recorded', 4)
            ->assertJsonPath('session.summary.mismatched_units.0.surplus', 1);
    }

    public function test_verify_of_a_picked_shipment_matches_the_batches_picked_into_it(): void
    {
        $product = $this->batchProduct('MILK');
        $lotA = $this->batch($product, 'LOT-A', 1, now()->addMonth());
        $lotB = $this->batch($product, 'LOT-B', 20, now()->addMonths(6));
        $order = $this->order([[$product, 10]]);

        $picker = $this->workerFor('pick');
        $pick = $this->sessionId($picker, 'pick', 'order', $order->id);
        $this->scan($picker, $pick, ['product_id' => $product->id, 'batch_id' => $lotA->id, 'location_id' => $this->binA->id, 'quantity' => 1])->assertOk();
        $this->scan($picker, $pick, ['product_id' => $product->id, 'batch_id' => $lotB->id, 'location_id' => $this->binA->id, 'quantity' => 4])->assertOk();
        $shipmentId = $this->complete($picker, $pick)->assertOk()->json('session.summary.shipment_id');

        $user = $this->workerFor('verify', ['view_shipments']);
        $session = $this->sessionId($user, 'verify', 'shipment', $shipmentId);
        $this->scan($user, $session, ['product_id' => $product->id, 'batch_id' => $lotB->id, 'quantity' => 4])->assertOk();
        $this->scan($user, $session, ['product_id' => $product->id, 'batch_id' => $lotA->id, 'quantity' => 1])->assertOk();

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'match')
            ->assertJsonPath('session.summary.mismatched_units', []);
    }

    public function test_verify_of_a_core_shipment_compares_with_the_order_allocation(): void
    {
        $product = $this->batchProduct('MILK');
        $lotA = $this->batch($product, 'LOT-A', 1, now()->addMonth());
        $lotB = $this->batch($product, 'LOT-B', 20, now()->addMonths(6));
        $order = $this->order([[$product, 10]]);
        $this->actingAs($this->admin);
        $shipment = app(ShipmentService::class)->create($order, ['carrier' => 'manual', 'items' => [['order_item_id' => $order->items[0]->id, 'quantity' => 5]]], $this->admin);
        $this->app['auth']->forgetGuards();

        $user = $this->workerFor('verify', ['view_shipments']);
        $session = $this->sessionId($user, 'verify', 'shipment', $shipment->id);
        $this->scan($user, $session, ['product_id' => $product->id, 'batch_id' => $lotA->id, 'quantity' => 2])->assertOk();
        $this->scan($user, $session, ['product_id' => $product->id, 'batch_id' => $lotB->id, 'quantity' => 3])->assertOk();

        // Core does not record which lots went in the box: the order's
        // allocation is the most any lot can account for.
        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'mismatch')
            ->assertJsonCount(1, 'session.summary.mismatched_units')
            ->assertJsonPath('session.summary.mismatched_units.0.code', 'LOT-A')
            ->assertJsonPath('session.summary.mismatched_units.0.scanned', 2)
            ->assertJsonPath('session.summary.mismatched_units.0.recorded', 1)
            ->assertJsonPath('session.summary.mismatched_units.0.surplus', 1);
    }

    public function test_verify_of_a_picked_shipment_flags_a_serial_picked_into_another_shipment(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $first = $this->pickedShipment($order, $serials[0]);
        $second = $this->pickedShipment($order, $serials[1]);

        $user = $this->workerFor('verify', ['view_shipments']);
        $session = $this->sessionId($user, 'verify', 'shipment', $first);

        $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[1]->id, 'quantity' => 1])
            ->assertOk()
            ->assertJsonPath('scan.message', 'Serial CAM-2 belongs to SHP:'.$second.', not SHP:'.$first.'.');

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'mismatch')
            ->assertJsonPath('session.summary.short', [])
            ->assertJsonCount(1, 'session.summary.mismatched_units')
            ->assertJsonPath('session.summary.mismatched_units.0.type', 'serial')
            ->assertJsonPath('session.summary.mismatched_units.0.code', 'CAM-2')
            ->assertJsonPath('session.summary.mismatched_units.0.kind', 'other_shipment')
            ->assertJsonPath('session.summary.mismatched_units.0.shipment', 'SHP:'.$second);
    }

    public function test_verify_of_a_picked_shipment_matches_its_own_serial(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $first = $this->pickedShipment($order, $serials[0]);
        $this->pickedShipment($order, $serials[1]);

        $user = $this->workerFor('verify', ['view_shipments']);
        $session = $this->sessionId($user, 'verify', 'shipment', $first);

        $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[0]->id, 'quantity' => 1])
            ->assertOk()
            ->assertJsonPath('scan.message', 'CAM: 1 of 1.');

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'match')
            ->assertJsonPath('session.summary.mismatched_units', []);
    }

    public function test_verify_treats_a_serial_of_a_cancelled_sibling_shipment_as_the_orders(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $cancelled = $this->pickedShipment($order, $serials[1]);
        app(ShipmentService::class)->cancel(Shipment::findOrFail($cancelled));
        $live = $this->pickedShipment($order, $serials[0]);

        $user = $this->workerFor('verify', ['view_shipments']);
        $session = $this->sessionId($user, 'verify', 'shipment', $live);

        // CAM-2 is still pinned to the order, and the shipment it was picked
        // into no longer exists: the order-level check accepts it.
        $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[1]->id, 'quantity' => 1])
            ->assertOk()
            ->assertJsonPath('scan.message', 'CAM: 1 of 1.');

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'match')
            ->assertJsonPath('session.summary.mismatched_units', []);
    }

    public function test_verify_checks_serials_of_core_shipments_against_the_order(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $this->actingAs($this->admin);
        $core = app(ShipmentService::class)->create($order, ['carrier' => 'manual', 'items' => [['order_item_id' => $order->items[0]->id, 'quantity' => 1]]], $this->admin);
        $this->app['auth']->forgetGuards();
        $picked = $this->pickedShipment($order, $serials[1]);

        // Core does not record which serial left in the shipment it created:
        // any serial of the order not picked into another shipment is fine.
        $user = $this->workerFor('verify', ['view_shipments']);
        $session = $this->sessionId($user, 'verify', 'shipment', $picked);
        $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[0]->id, 'quantity' => 1])
            ->assertOk()
            ->assertJsonPath('scan.message', 'CAM: 1 of 1.');
        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.mismatched_units', []);

        // The serial the station picked into the other shipment is not.
        $session = $this->sessionId($user, 'verify', 'shipment', $core->id);
        $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[1]->id, 'quantity' => 1])
            ->assertOk()
            ->assertJsonPath('scan.message', 'Serial CAM-2 belongs to SHP:'.$picked.', not SHP:'.$core->id.'.');
        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.mismatched_units.0.kind', 'other_shipment');
    }

    public function test_verify_of_the_order_accepts_serials_of_all_its_shipments(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $this->pickedShipment($order, $serials[0]);
        $this->pickedShipment($order, $serials[1]);

        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[0]->id, 'quantity' => 1])->assertOk();
        $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[1]->id, 'quantity' => 1])
            ->assertOk()
            ->assertJsonPath('scan.message', 'CAM: 2 of 2.');

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'match')
            ->assertJsonPath('session.summary.mismatched_units', []);
    }

    public function test_verify_ignores_shipments_of_another_order(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $orderA = $this->order([[$product, 1]]);
        $orderB = $this->order([[$product, 1]]);
        $this->pickedShipment($orderA, $serials[0]);

        // Core moved CAM-1 to order B after it was picked for order A.
        $serials[0]->forceFill(['order_item_id' => $orderB->items[0]->id])->save();

        $this->actingAs($this->admin);
        $shipment = app(ShipmentService::class)->create($orderB, ['carrier' => 'manual', 'items' => [['order_item_id' => $orderB->items[0]->id, 'quantity' => 1]]], $this->admin);
        $this->app['auth']->forgetGuards();

        $user = $this->workerFor('verify', ['view_shipments']);
        $session = $this->sessionId($user, 'verify', 'shipment', $shipment->id);
        $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[0]->id, 'quantity' => 1])
            ->assertOk()
            ->assertJsonPath('scan.message', 'CAM: 1 of 1.');

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'match')
            ->assertJsonPath('session.summary.mismatched_units', []);
    }

    public function test_verify_of_a_picked_shipment_still_flags_an_unallocated_serial(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $first = $this->pickedShipment($order, $serials[0]);

        $user = $this->workerFor('verify', ['view_shipments']);
        $session = $this->sessionId($user, 'verify', 'shipment', $first);
        $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[3]->id, 'quantity' => 1])
            ->assertOk()
            ->assertJsonPath('scan.message', 'Serial CAM-4 is not allocated to SHP:'.$first.'.');

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.mismatched_units.0.kind', 'not_allocated');
    }

    // ---------- helpers ----------

    /**
     * Pick one serial of the order at the station and hand it off: the
     * shipment the pick created.
     */
    private function pickedShipment(Order $order, ProductSerial $serial): int
    {
        $picker = $this->workerFor('pick');
        $pick = $this->sessionId($picker, 'pick', 'order', $order->id);
        $this->pickSerial($picker, $pick, $serial)->assertOk();

        return (int) $this->complete($picker, $pick)->assertOk()->json('session.summary.shipment_id');
    }

    /**
     * @return array{0: Product, 1: list<ProductSerial>}
     */
    private function serialProduct(string $sku, int $count, ?ProductLocation $bin = null): array
    {
        $product = $this->product($sku, 'Serial '.$sku, $count, $bin ?? $this->binA);
        $product->forceFill(['tracking_type' => 'serial'])->save();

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

    private function batchProduct(string $sku, int $stock = 40): Product
    {
        $product = $this->product($sku, 'Batch '.$sku, $stock, $this->binA);
        $product->forceFill(['tracking_type' => 'batch'])->save();

        return $product->fresh();
    }

    private function batch(Product $product, string $number, int $quantity, \DateTimeInterface $expiry): ProductBatch
    {
        return ProductBatch::create([
            'organization_id' => $this->organization->id,
            'product_id' => $product->id,
            'batch_number' => $number,
            'quantity' => $quantity,
            'expiry_date' => $expiry->format('Y-m-d'),
        ]);
    }

    private function pickSerial(User $user, int $session, ProductSerial $serial): TestResponse
    {
        return $this->scan($user, $session, [
            'product_id' => $serial->product_id,
            'serial_id' => $serial->id,
            'location_id' => $this->binA->id,
            'quantity' => 1,
        ]);
    }

    /**
     * @return list<int>
     */
    private function pinned(OrderItem $item): array
    {
        return ProductSerial::where('order_item_id', $item->id)->where('status', ProductSerial::STATUS_SOLD)
            ->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @return array<int, int> batch id => quantity
     */
    private function allocations(OrderItem $item): array
    {
        return OrderItemBatchAllocation::where('order_item_id', $item->id)->orderBy('product_batch_id')->get()
            ->mapWithKeys(fn ($a) => [(int) $a->product_batch_id => (int) $a->quantity])->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serialState(): array
    {
        return ProductSerial::orderBy('id')->get(['id', 'status', 'order_item_id'])->toArray();
    }
}
