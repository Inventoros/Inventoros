<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Catalog\Models\Product;
use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Fulfillment\Services\ShipmentService;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Models\ActivityLog;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Models\OrderItem;
use App\Domains\Sales\Models\ReturnOrder;
use App\Domains\Sales\Models\ReturnOrderItem;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Scanning\Models\ScanSession;
use App\Domains\Scanning\Models\ScanSessionUnit;
use App\Domains\Scanning\Support\ScanningSettings;
use App\Domains\Stock\Models\ProductSerial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

/**
 * A unit verified without its serial (Unreadable) can have its serial
 * recorded later, on the finished verification: the serial is confirmed when
 * the line already holds it, or recorded on the line under the rules of
 * "Record scanned serials". The override's own log entry is never changed; a
 * new one points at it.
 */
final class VerifyUnreadableResolveTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_the_assigned_serial_confirms_the_unit(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $this->assertSame([$serials[0]->id], $this->pinned($order->items[0]));
        $user = $this->resolver();
        [$session, $scanId] = $this->verifiedUnreadable($user, $order, $product);
        $override = ActivityLog::where('action', 'serial_unreadable')->sole();
        $overrideBefore = $override->only(['description', 'properties', 'user_id', 'created_at']);
        $before = $this->serialState();

        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[0]->id])
            ->assertOk()
            ->assertJsonPath('scan.action', 'resolve_serial')
            ->assertJsonPath('scan.outcome', 'recorded')
            ->assertJsonPath('scan.message', 'Serial CAM-1 confirmed for CAM, verified without its serial in scan #'.$scanId.'.')
            ->assertJsonPath('session.summary.without_serial', [])
            ->assertJsonPath('session.summary.result', 'match');

        // Core is unchanged; the unit's serial is now known to the session.
        $this->assertSame($before, $this->serialState());
        $this->assertSame([$serials[0]->id], ScanSessionUnit::pluck('product_serial_id')->map(fn ($id) => (int) $id)->all());

        $entry = ActivityLog::where('action', 'serial_unreadable_resolved')->sole();
        $this->assertSame($user->id, (int) $entry->user_id);
        $this->assertSame((new ScanSession)->getMorphClass(), $entry->subject_type);
        $this->assertSame($session, (int) $entry->subject_id);
        $this->assertSame($override->id, (int) $entry->properties['reverses_activity_id']);
        $this->assertSame($scanId, (int) $entry->properties['resolves_scan_id']);
        $this->assertSame('CAM-1', $entry->properties['serial']);
        $this->assertSame('confirm', $entry->properties['outcome']);
        $this->assertNull($entry->properties['replaced']);
        $this->assertStringContainsString('#'.$session, $entry->description);
        $this->assertStringContainsString('#'.$scanId, $entry->description);
        $this->assertStringContainsString($order->order_number, $entry->description);

        // The override's entry is left as it was.
        $this->assertEquals($overrideBefore, $override->fresh()->only(['description', 'properties', 'user_id', 'created_at']));
    }

    public function test_a_free_serial_is_swapped_onto_the_line(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $line = $order->items[0];
        $user = $this->resolver();
        [$session, $scanId] = $this->verifiedUnreadable($user, $order, $product);

        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[1]->id])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'applied')
            ->assertJsonPath('scan.message', 'Serial CAM-2 recorded for CAM, verified without its serial in scan #'.$scanId.'. It replaced CAM-1 on the line.')
            ->assertJsonPath('session.summary.without_serial', [])
            ->assertJsonPath('session.summary.resolved_serials.0.serial', 'CAM-2')
            ->assertJsonPath('session.summary.resolved_serials.0.replaced', 'CAM-1');

        $this->assertSame([$serials[1]->id], $this->pinned($line));
        $this->assertSame(ProductSerial::STATUS_AVAILABLE, $serials[0]->fresh()->status);
        $this->assertNull($serials[0]->fresh()->order_item_id);

        $entry = ActivityLog::where('action', 'serial_unreadable_resolved')->sole();
        $this->assertSame('swap', $entry->properties['outcome']);
        $this->assertSame('CAM-1', $entry->properties['replaced']);

        // The swap's own entry names the verification that recorded it.
        $swap = ActivityLog::where('action', 'scanned_serial_swapped')->sole();
        $this->assertSame($session, (int) $swap->properties['scan_session_id']);
        $this->assertStringContainsString('scan session #'.$session, $swap->description);
    }

    public function test_a_serial_number_can_be_sent_instead_of_its_id(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $user = $this->resolver();
        [$session, $scanId] = $this->verifiedUnreadable($user, $order, $product);

        $this->resolve($user, $session, $scanId, ['serial' => ' CAM-1 '])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'recorded');

        [$session, $scanId] = $this->verifiedUnreadable($user, $this->order([[$product, 1]]), $product);
        $this->resolve($user, $session, $scanId, ['serial' => 'NOPE'])
            ->assertStatus(422)
            ->assertJsonPath('scan.message', 'That serial or batch was not found.');
    }

    public function test_another_unit_still_without_its_serial_blocks_a_swap(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 3);
        $order = $this->order([[$product, 2]]);
        $line = $order->items[0];
        $this->assertSame([$serials[0]->id, $serials[1]->id], $this->pinned($line));
        $user = $this->resolver();
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $first = $this->unreadableScan($user, $session, $product);
        $second = $this->unreadableScan($user, $session, $product);
        $this->complete($user, $session)->assertOk()->assertJsonPath('session.summary.without_serial.0.count', 2);
        $before = $this->serialState();

        // The other unit may be CAM-1 or CAM-2: neither may be released for
        // CAM-3 while it is unknown.
        $this->resolve($user, $session, $first, ['serial_id' => $serials[2]->id])
            ->assertStatus(422)
            ->assertJsonPath('scan.outcome', 'refused')
            ->assertJsonPath('scan.message', 'A unit of CAM was verified without its serial, so its serials cannot be recorded here.')
            ->assertJsonPath('session.summary.without_serial.0.count', 2);
        $this->assertSame($before, $this->serialState());
        $this->assertSame(0, ScanSessionUnit::count());

        // Once the other unit is known to be CAM-1, CAM-2 is the one that was
        // not in the box.
        $this->resolve($user, $session, $second, ['serial_id' => $serials[0]->id])
            ->assertOk()
            ->assertJsonPath('session.summary.without_serial.0.count', 1);
        $this->resolve($user, $session, $first, ['serial_id' => $serials[2]->id])
            ->assertOk()
            ->assertJsonPath('session.summary.without_serial', []);

        $this->assertSame([$serials[0]->id, $serials[2]->id], $this->pinned($line));
        $this->assertSame(ProductSerial::STATUS_AVAILABLE, $serials[1]->fresh()->status);
    }

    public function test_the_serial_of_a_line_still_short_cannot_be_swapped_in(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 3);
        $order = $this->order([[$product, 2]]);
        $user = $this->resolver();
        [$session, $scanId] = $this->verifiedUnreadable($user, $order, $product);
        $before = $this->serialState();

        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[2]->id])
            ->assertStatus(422)
            ->assertJsonPath('scan.message', 'Scan every unit of CAM before recording its serials.');
        $this->assertSame($before, $this->serialState());

        // The assigned serial is still confirmed.
        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[1]->id])->assertOk();
    }

    public function test_it_needs_both_permissions(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $user = $this->resolver();
        [$session, $scanId] = $this->verifiedUnreadable($user, $order, $product);

        $this->resolve($this->workerFor('verify', ['verify_without_serial']), $session, $scanId, ['serial_id' => $serials[0]->id])
            ->assertForbidden();
        $this->resolve($this->workerFor('verify', ['edit_products']), $session, $scanId, ['serial_id' => $serials[0]->id])
            ->assertForbidden();

        $this->assertFalse(ActivityLog::where('action', 'serial_unreadable_resolved')->exists());
        $this->assertSame(0, Scan::where('action', 'resolve_serial')->count());

        // Another permitted user may record it: it need not be the verifier.
        $this->resolve($this->resolver(), $session, $scanId, ['serial_id' => $serials[0]->id])->assertOk();
    }

    public function test_a_user_of_another_organization_cannot_reach_it(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        [$session, $scanId] = $this->verifiedUnreadable($this->resolver(), $order, $product);

        $other = $this->makeOrganization('Other');
        $stranger = $this->worker(['view_orders', 'verify_without_serial', 'edit_products'], $other);

        $this->resolve($stranger, $session, $scanId, ['serial_id' => $serials[0]->id])->assertNotFound();
    }

    public function test_only_a_finished_verification_can_be_resolved(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $user = $this->resolver();
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $scanId = $this->unreadableScan($user, $session, $product);

        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[0]->id])
            ->assertStatus(422)
            ->assertJsonPath('scan.message', 'Finish the verification first, or undo the scan and scan the serial.');

        $this->cancel($user, $session)->assertOk();
        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[0]->id])
            ->assertStatus(422)
            ->assertJsonPath('scan.message', 'This verification was cancelled.');

        $this->assertFalse(ActivityLog::where('action', 'serial_unreadable_resolved')->exists());
    }

    public function test_only_a_unit_verified_without_its_serial_can_be_resolved_and_only_once(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 3);
        $order = $this->order([[$product, 2]]);
        $user = $this->resolver();
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $byserial = (int) $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[0]->id, 'quantity' => 1])->assertOk()->json('scan.id');
        $undone = $this->unreadableScan($user, $session, $product);
        $this->undo($user, $undone)->assertOk();
        $scanId = $this->unreadableScan($user, $session, $product);
        $this->complete($user, $session)->assertOk();

        $this->resolve($user, $session, $byserial, ['serial_id' => $serials[1]->id])
            ->assertStatus(422)
            ->assertJsonPath('scan.message', 'This scan did not verify a unit without its serial.');
        $this->resolve($user, $session, $undone, ['serial_id' => $serials[1]->id])
            ->assertStatus(422)
            ->assertJsonPath('scan.message', 'This scan did not verify a unit without its serial.');

        // A serial already scanned in the session is another unit.
        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[0]->id])
            ->assertStatus(422)
            ->assertJsonPath('scan.message', 'Serial CAM-1 was already scanned in this session.');

        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[1]->id], clientId: 'resolve-1')->assertOk();
        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[1]->id], clientId: 'resolve-1')
            ->assertOk()
            ->assertJsonPath('duplicate', true);
        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[1]->id])
            ->assertStatus(422)
            ->assertJsonPath('scan.message', 'The serial of this unit was already recorded.');

        $this->assertSame(1, ActivityLog::where('action', 'serial_unreadable_resolved')->count());
    }

    public function test_a_cancelled_order_is_refused(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $user = $this->resolver();
        [$session, $scanId] = $this->verifiedUnreadable($user, $order, $product);
        Order::whereKey($order->id)->update(['status' => 'cancelled']);

        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[0]->id])
            ->assertStatus(422)
            ->assertJsonPath('scan.message', $order->order_number.' is cancelled, so the serial cannot be recorded.');
    }

    public function test_a_line_on_a_return_is_refused(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $user = $this->resolver();
        [$session, $scanId] = $this->verifiedUnreadable($user, $order, $product);

        $return = ReturnOrder::create([
            'organization_id' => $this->organization->id, 'order_id' => $order->id, 'return_number' => 'RMA-1',
            'type' => 'return', 'status' => 'rejected', 'reason' => 'Broken', 'refund_amount' => 0,
        ]);
        ReturnOrderItem::create(['return_order_id' => $return->id, 'order_item_id' => $order->items[0]->id, 'product_id' => $product->id, 'quantity' => 1, 'refund_amount' => 0]);

        // A rejected return does not count; a pending one does.
        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[1]->id], clientId: 'try-1')
            ->assertOk();

        [$session, $scanId] = $this->verifiedUnreadable($user, $order2 = $this->order([[$product, 1]]), $product);
        $pending = ReturnOrder::create([
            'organization_id' => $this->organization->id, 'order_id' => $order2->id, 'return_number' => 'RMA-2',
            'type' => 'return', 'status' => 'pending', 'reason' => 'Broken', 'refund_amount' => 0,
        ]);
        ReturnOrderItem::create(['return_order_id' => $pending->id, 'order_item_id' => $order2->items[0]->id, 'product_id' => $product->id, 'quantity' => 1, 'refund_amount' => 0]);

        $this->resolve($user, $session, $scanId, ['serial_id' => ProductSerial::where('order_item_id', $order2->items[0]->id)->value('id')])
            ->assertStatus(422)
            ->assertJsonPath('scan.message', 'CAM is on a return, so its serials cannot be recorded here.');
    }

    public function test_with_the_setting_off_the_assigned_serial_is_still_confirmed(): void
    {
        $this->setting(false);
        [$product, $serials] = $this->serialProduct('CAM', 3);
        $order = $this->order([[$product, 1]]);
        $user = $this->resolver();
        [$session, $scanId] = $this->verifiedUnreadable($user, $order, $product);
        $before = $this->serialState();

        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[1]->id])
            ->assertStatus(422)
            ->assertJsonPath('scan.message', 'Recording scanned serials at Verify is turned off for this organization.');
        $this->assertSame($before, $this->serialState());

        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[0]->id])->assertOk();
    }

    public function test_the_override_keeps_the_id_of_its_log_entry(): void
    {
        [$product] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $user = $this->resolver();
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $scanId = $this->unreadableScan($user, $session, $product);

        $scan = Scan::findOrFail($scanId);
        $this->assertSame(ActivityLog::where('action', 'serial_unreadable')->sole()->id, $scan->undo_data['activity_id']);
        $this->assertTrue($scan->undo_data['unreadable']);
        $this->assertSame(['item:'.$order->items[0]->id => 1], $scan->undo_data['lines']);
    }

    public function test_an_override_recorded_before_the_link_is_still_found(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 2]]);
        $user = $this->resolver();
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $undone = $this->unreadableScan($user, $session, $product);
        $scanId = $this->unreadableScan($user, $session, $product);
        foreach ([$undone, $scanId] as $id) {
            $this->forgetActivityLink($id);
        }
        [$first, $second] = ActivityLog::where('action', 'serial_unreadable')->orderBy('id')->get()->all();

        $this->undo($user, $undone)->assertOk();
        $this->assertSame($first->id, (int) ActivityLog::where('action', 'serial_unreadable_undone')->sole()->properties['reverses_activity_id']);

        $this->complete($user, $session)->assertOk();
        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[0]->id])->assertOk();
        $this->assertSame($second->id, (int) ActivityLog::where('action', 'serial_unreadable_resolved')->sole()->properties['reverses_activity_id']);
    }

    public function test_the_history_offers_it_for_units_that_can_be_resolved(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 3);
        $order = $this->order([[$product, 2]]);
        $user = $this->resolver();
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $done = $this->unreadableScan($user, $session, $product);
        $open = $this->unreadableScan($user, $session, $product);
        $this->complete($user, $session)->assertOk();
        $this->resolve($user, $session, $done, ['serial_id' => $serials[0]->id])->assertOk();

        $url = route('scan.sessions.unreadable.serial', ['session' => $session, 'scan' => $open]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($user)->get(route('scan.history'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('scans', fn ($scans) => collect($scans)->firstWhere('id', $open)['resolve_url'] === $url
                    && ! isset(collect($scans)->firstWhere('id', $done)['resolve_url'])));

        // Without edit_products the history offers nothing.
        $viewer = $this->workerFor('verify', ['verify_without_serial']);
        $other = $this->sessionId($viewer, 'verify', 'order', $this->order([[$product, 1]])->id);
        $this->unreadableScan($viewer, $other, $product);
        $this->complete($viewer, $other)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->actingAs($viewer)->get(route('scan.history'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('scans', fn ($scans) => collect($scans)->every(fn ($scan) => ! isset($scan['resolve_url']))));
    }

    public function test_it_takes_the_order_lock_first(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'pgsql'], true)) {
            $this->markTestSkipped('Row locks show in the SQL on MySQL and PostgreSQL only.');
        }

        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $user = $this->resolver();
        [$session, $scanId] = $this->verifiedUnreadable($user, $order, $product);

        DB::enableQueryLog();
        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[1]->id])->assertOk();
        $locked = collect(DB::getQueryLog())
            ->pluck('query')
            ->filter(fn (string $sql) => str_contains(strtolower($sql), 'for update'))
            ->map(fn (string $sql) => preg_match('/from\s+["`]?(\w+)["`]?/i', $sql, $m) ? $m[1] : '?')
            ->values()
            ->all();
        DB::disableQueryLog();

        // The order, then the override scan (an undo locks the scan before
        // the session), then the session, products and serials.
        $first = fn (string $table) => array_search($table, $locked, true);
        $this->assertSame('orders', $locked[0]);
        $this->assertLessThan($first('scan_sessions'), $first('scans'));
        $this->assertLessThan($first('products'), $first('scan_sessions'));
        $this->assertLessThan($first('product_serials'), $first('products'));
        $this->assertNotContains('orders', array_slice($locked, 1));
    }

    public function test_on_a_shipment_made_outside_the_station_the_serial_is_confirmed_or_swapped(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 3);
        $order = $this->order([[$product, 2]]);
        $line = $order->items[0];
        $shipment = $this->coreShipment($order, 2);
        $user = $this->shipmentResolver();

        // Both units of the shipment were verified without their serial.
        $session = $this->sessionId($user, 'verify', 'shipment', $shipment);
        $first = $this->unreadableScan($user, $session, $product);
        $second = $this->unreadableScan($user, $session, $product);
        $this->complete($user, $session)->assertOk()->assertJsonPath('session.summary.without_serial.0.count', 2);

        // CAM-1 is assigned to the line: confirmed, nothing changes.
        $this->resolve($user, $session, $first, ['serial_id' => $serials[0]->id])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'recorded')
            ->assertJsonPath('session.summary.without_serial.0.count', 1);

        // CAM-3 is free and every other unit is known: it takes CAM-2's place.
        $this->resolve($user, $session, $second, ['serial_id' => $serials[2]->id])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'applied')
            ->assertJsonPath('session.summary.without_serial', [])
            ->assertJsonPath('session.summary.resolved_serials.1.replaced', 'CAM-2');

        $this->assertSame([$serials[0]->id, $serials[2]->id], $this->pinned($line));
        $this->assertSame(ProductSerial::STATUS_AVAILABLE, $serials[1]->fresh()->status);
        $this->assertSame('SHP:'.$shipment, ActivityLog::where('action', 'serial_unreadable_resolved')->latest('id')->first()->properties['document']);
    }

    public function test_on_a_shipment_picked_at_the_station_only_the_assigned_serial_is_confirmed(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 3);
        $order = $this->order([[$product, 1]]);
        $picked = $this->pickedShipment($order, $serials[0]);
        $user = $this->shipmentResolver();
        $session = $this->sessionId($user, 'verify', 'shipment', $picked);
        $scanId = $this->unreadableScan($user, $session, $product);
        $this->complete($user, $session)->assertOk();
        $before = $this->serialState();

        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[2]->id])
            ->assertStatus(422)
            ->assertJsonPath('scan.message', 'SHP:'.$picked.' was picked at the scan station, so its serials cannot be changed at Verify. A serial that is not allocated to it was packed by mistake.');
        $this->assertSame($before, $this->serialState());

        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[0]->id])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'recorded')
            ->assertJsonPath('session.summary.without_serial', []);
        $this->assertSame($before, $this->serialState());
    }

    public function test_on_a_shipment_a_serial_a_station_pick_put_into_another_shipment_is_refused(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 2]]);
        $first = $this->pickedShipment($order, $serials[0]);
        $second = $this->pickedShipment($order, $serials[1]);
        $user = $this->shipmentResolver();
        $session = $this->sessionId($user, 'verify', 'shipment', $second);
        $scanId = $this->unreadableScan($user, $session, $product);
        $this->complete($user, $session)->assertOk();

        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[0]->id])
            ->assertStatus(422)
            ->assertJsonPath('scan.message', 'Serial CAM-1 belongs to SHP:'.$first.', not SHP:'.$second.'.');

        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[1]->id])->assertOk();
    }

    public function test_a_cancelled_shipment_is_refused(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $shipment = $this->coreShipment($order, 1);
        $user = $this->shipmentResolver();
        $session = $this->sessionId($user, 'verify', 'shipment', $shipment);
        $scanId = $this->unreadableScan($user, $session, $product);
        $this->complete($user, $session)->assertOk();
        Shipment::whereKey($shipment)->update(['status' => 'cancelled']);

        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[0]->id])
            ->assertStatus(422)
            ->assertJsonPath('scan.message', 'SHP:'.$shipment.' is cancelled, so the serial cannot be recorded.');
    }

    public function test_a_scan_of_another_session_is_not_found(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 3);
        $user = $this->resolver();
        [$session] = $this->verifiedUnreadable($user, $this->order([[$product, 1]]), $product);
        [, $otherScan] = $this->verifiedUnreadable($user, $this->order([[$product, 1]]), $product);

        $this->resolve($user, $session, $otherScan, ['serial_id' => $serials[0]->id])->assertNotFound();
    }

    public function test_a_user_outside_the_documents_warehouse_is_refused_and_not_offered_it(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]], ['warehouse_id' => $this->main->id]);
        $user = $this->resolver();
        [$session, $scanId] = $this->verifiedUnreadable($user, $order, $product);

        // The verifier was moved to the annex since.
        $user = $this->restrictTo($user, $this->annex);
        $this->resolve($user, $session, $scanId, ['serial_id' => $serials[0]->id])->assertForbidden();
        $this->assertFalse(ActivityLog::where('action', 'serial_unreadable_resolved')->exists());

        $this->app['auth']->forgetGuards();
        $this->actingAs($user)->get(route('scan.history'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('scans', fn ($scans) => collect($scans)->firstWhere('id', $scanId) !== null
                    && ! isset(collect($scans)->firstWhere('id', $scanId)['resolve_url'])));
    }

    // ---------- helpers ----------

    private function shipmentResolver(): User
    {
        return $this->workerFor('verify', ['view_shipments', 'verify_without_serial', 'edit_products']);
    }

    private function coreShipment(Order $order, int $quantity): int
    {
        $this->actingAs($this->admin);
        $shipment = app(ShipmentService::class)->create($order, ['carrier' => 'manual', 'items' => [['order_item_id' => $order->items[0]->id, 'quantity' => $quantity]]], $this->admin);
        $this->app['auth']->forgetGuards();

        return (int) $shipment->id;
    }

    private function pickedShipment(Order $order, ProductSerial $serial): int
    {
        $picker = $this->workerFor('pick');
        $pick = $this->sessionId($picker, 'pick', 'order', $order->id);
        $this->scan($picker, $pick, ['product_id' => $serial->product_id, 'serial_id' => $serial->id, 'location_id' => $this->binA->id, 'quantity' => 1])->assertOk();

        return (int) $this->complete($picker, $pick)->assertOk()->json('session.summary.shipment_id');
    }

    private function resolver(): User
    {
        return $this->workerFor('verify', ['verify_without_serial', 'edit_products']);
    }

    /**
     * Verify one unit of $product on $order as Unreadable and finish.
     *
     * @return array{0: int, 1: int} session id, scan id
     */
    private function verifiedUnreadable(User $user, Order $order, Product $product): array
    {
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $scanId = $this->unreadableScan($user, $session, $product);
        $this->complete($user, $session)->assertOk();

        return [$session, $scanId];
    }

    private function unreadableScan(User $user, int $session, Product $product): int
    {
        return (int) $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 1, 'serial_unreadable' => true])
            ->assertOk()
            ->json('scan.id');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolve(User $user, int $session, int $scanId, array $payload, ?string $clientId = null): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->postJson("/scan/sessions/{$session}/unreadable/{$scanId}/serial", array_merge([
            'client_id' => $clientId ?? 'r'.bin2hex(random_bytes(6)),
        ], $payload));
    }

    /**
     * A scan made before the override's entry id was kept on it.
     */
    private function forgetActivityLink(int $scanId): void
    {
        $scan = Scan::findOrFail($scanId);
        $data = $scan->undo_data;
        unset($data['activity_id']);
        $scan->forceFill(['undo_data' => $data])->save();
    }

    private function setting(bool $on): void
    {
        $organization = Organization::findOrFail($this->organization->id);
        $organization->settings = array_merge((array) ($organization->settings ?? []), [
            ScanningSettings::KEY => ['verify_serial_substitution' => $on],
        ]);
        $organization->save();
        $this->organization = $organization;
    }

    /**
     * @return array{0: Product, 1: list<ProductSerial>}
     */
    private function serialProduct(string $sku, int $count): array
    {
        $product = $this->product($sku, 'Serial '.$sku, $count, $this->binA);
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

    /**
     * @return list<int>
     */
    private function pinned(OrderItem $item): array
    {
        return ProductSerial::where('order_item_id', $item->id)->where('status', ProductSerial::STATUS_SOLD)
            ->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serialState(): array
    {
        return ProductSerial::orderBy('id')->get(['id', 'status', 'order_item_id'])->toArray();
    }
}
