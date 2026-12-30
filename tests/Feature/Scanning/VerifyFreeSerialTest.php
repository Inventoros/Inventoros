<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Catalog\Models\Product;
use App\Domains\Fulfillment\Services\ShipmentService;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Models\ActivityLog;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Models\OrderItem;
use App\Domains\Scanning\Models\ScanSession;
use App\Domains\Scanning\Support\ScanningSettings;
use App\Domains\Stock\Models\ProductLocationStock;
use App\Domains\Stock\Models\ProductSerial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

/**
 * A serial scanned at Verify that core did not assign to the order, but that
 * is free (available, of the line's product, not reserved and not held by a
 * pick), is shown as one that can be recorded. Verify changes nothing unless
 * the user finishes with "Record scanned serials": then each free serial is
 * swapped onto its order line in place of an assigned serial that was not
 * scanned, under the pick's lock order.
 */
final class VerifyFreeSerialTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    private const MIGRATION = 'migrations/2026_12_30_000001_add_verify_serial_substitution_setting.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_recording_a_free_serial_swaps_it_onto_the_line(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $line = $order->items[0];
        [$s1, $s2] = $serials;
        $this->assertSame([$s1->id], $this->pinned($line));

        $user = $this->workerFor('verify', ['edit_products']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $this->verifySerial($user, $session, $s2)->assertOk();

        $this->complete($user, $session, ['record_serials' => true])
            ->assertOk()
            ->assertJsonPath('session.status', 'completed')
            ->assertJsonPath('session.summary.result', 'match')
            ->assertJsonPath('session.summary.mismatched_units', [])
            ->assertJsonPath('session.summary.recorded_serials.0.serial', 'CAM-2')
            ->assertJsonPath('session.summary.recorded_serials.0.replaced', 'CAM-1');

        $s2->refresh();
        $this->assertSame((int) $line->id, (int) $s2->order_item_id);
        $this->assertSame(ProductSerial::STATUS_SOLD, $s2->status);
        $s1->refresh();
        $this->assertSame(ProductSerial::STATUS_AVAILABLE, $s1->status);
        $this->assertNull($s1->order_item_id);

        $entry = ActivityLog::where('action', 'scanned_serial_swapped')->sole();
        $this->assertSame(['added' => 'CAM-2', 'removed' => 'CAM-1'], array_intersect_key((array) $entry->properties, ['added' => 1, 'removed' => 1]));
    }

    public function test_plain_done_changes_nothing_and_names_the_serial_as_free(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $user = $this->workerFor('verify', ['edit_products']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $before = $this->serialState();

        $this->verifySerial($user, $session, $serials[1])
            ->assertOk()
            ->assertJsonPath('scan.message', 'Serial CAM-2 is not allocated to '.$order->order_number.'. It is free: record it on Done.')
            ->assertJsonPath('session.record_serials.free', 1)
            ->assertJsonPath('session.record_serials.allowed', true);

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'mismatch')
            ->assertJsonCount(1, 'session.summary.mismatched_units')
            ->assertJsonPath('session.summary.mismatched_units.0.code', 'CAM-2')
            ->assertJsonPath('session.summary.mismatched_units.0.kind', 'free');

        $this->assertSame($before, $this->serialState());
        $this->assertSame(0, ActivityLog::where('action', 'like', 'scanned_%')->count());
    }

    public function test_a_serial_scanned_in_the_session_is_never_swapped_out(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 3);
        $order = $this->order([[$product, 2]]);
        $line = $order->items[0];
        $this->assertSame([$serials[0]->id, $serials[1]->id], $this->pinned($line));

        // CAM-1 is in the box; CAM-3 was packed instead of CAM-2. CAM-3 is
        // scanned first, so the first assigned serial is the scanned CAM-1.
        $user = $this->workerFor('verify', ['edit_products']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $this->verifySerial($user, $session, $serials[2])->assertOk();
        $this->verifySerial($user, $session, $serials[0])->assertOk();

        $this->complete($user, $session, ['record_serials' => true])
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'match');

        $this->assertSame([$serials[0]->id, $serials[2]->id], $this->pinned($line));
        $this->assertSame(ProductSerial::STATUS_AVAILABLE, $serials[1]->fresh()->status);
    }

    public function test_one_serial_that_cannot_be_recorded_writes_none(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 3);
        $order = $this->order([[$product, 1]]);
        $user = $this->workerFor('verify', ['edit_products']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $before = $this->serialState();

        // Two free serials for a line of one: the second has nothing left to
        // replace, since the first takes the only assigned serial's place.
        $this->verifySerial($user, $session, $serials[1])->assertOk();
        $this->verifySerial($user, $session, $serials[2])->assertOk();

        $this->complete($user, $session, ['record_serials' => true])
            ->assertStatus(422)
            ->assertJsonPath('refused', true)
            ->assertJsonPath('rescan.0.code', 'CAM-3');

        $this->assertSame($before, $this->serialState());
        $this->assertSame(ScanSession::OPEN, ScanSession::findOrFail($session)->status);
        $this->assertSame(0, ActivityLog::where('action', 'like', 'scanned_%')->count());
    }

    public function test_recording_needs_permission_to_edit_products(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $before = $this->serialState();

        $this->verifySerial($user, $session, $serials[1])
            ->assertOk()
            ->assertJsonPath('session.record_serials.free', 1)
            ->assertJsonPath('session.record_serials.allowed', false);

        $this->complete($user, $session, ['record_serials' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Recording scanned serials needs permission to edit products.');

        $this->assertSame($before, $this->serialState());
        $this->assertSame(ScanSession::OPEN, ScanSession::findOrFail($session)->status);
    }

    public function test_recording_needs_access_to_every_warehouse_holding_the_product(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        ProductLocationStock::where('product_id', $product->id)->update(['quantity' => 1]);
        ProductLocationStock::create([
            'organization_id' => $this->organization->id,
            'product_id' => $product->id,
            'location_id' => $this->annexBin->id,
            'quantity' => 1,
        ]);
        $order = $this->order([[$product, 1]], ['warehouse_id' => $this->main->id]);
        $user = $this->restrictTo($this->workerFor('verify', ['edit_products']), $this->main);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $before = $this->serialState();

        // The button is not offered: the server would refuse.
        $this->verifySerial($user, $session, $serials[1])
            ->assertOk()
            ->assertJsonPath('session.record_serials.free', 1)
            ->assertJsonPath('session.record_serials.allowed', false);

        $this->complete($user, $session, ['record_serials' => true])
            ->assertStatus(422)
            ->assertJsonPath('rescan.0.code', 'CAM-2')
            ->assertJsonPath('rescan.0.reason', 'The stock of CAM is also in warehouses you cannot access, so its serials cannot be recorded here.');

        $this->assertSame($before, $this->serialState());
    }

    public function test_with_the_setting_off_verify_stays_as_before(): void
    {
        $this->setting(false);
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $user = $this->workerFor('verify', ['edit_products']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $before = $this->serialState();

        $this->verifySerial($user, $session, $serials[1])
            ->assertOk()
            ->assertJsonPath('scan.message', 'Serial CAM-2 is not allocated to '.$order->order_number.'.')
            ->assertJsonPath('session.record_serials.free', 0)
            ->assertJsonPath('session.record_serials.allowed', false);

        $this->complete($user, $session, ['record_serials' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Recording scanned serials at Verify is turned off for this organization.');

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.mismatched_units.0.kind', 'not_allocated');
        $this->assertSame($before, $this->serialState());
    }

    public function test_recording_is_refused_on_a_shipment_picked_at_the_station(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 3);
        $order = $this->order([[$product, 2]]);
        $picked = $this->pickedShipment($order, $serials[0]);
        $before = $this->serialState();

        $user = $this->workerFor('verify', ['view_shipments', 'edit_products']);
        $session = $this->sessionId($user, 'verify', 'shipment', $picked);

        // A free serial in a box the station picked is a packing mistake.
        $this->verifySerial($user, $session, $serials[2])
            ->assertOk()
            ->assertJsonPath('scan.message', 'Serial CAM-3 is not allocated to SHP:'.$picked.'.')
            ->assertJsonPath('session.record_serials.free', 0);

        $this->complete($user, $session, ['record_serials' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', 'SHP:'.$picked.' was picked at the scan station, so its serials cannot be changed at Verify. A serial that is not allocated to it was packed by mistake.');

        $this->assertSame($before, $this->serialState());
    }

    public function test_recording_is_refused_on_a_line_partly_shipped_outside_the_station(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 3);
        $order = $this->order([[$product, 2]]);
        $this->actingAs($this->admin);
        app(ShipmentService::class)->create($order, ['carrier' => 'manual', 'items' => [['order_item_id' => $order->items[0]->id, 'quantity' => 1]]], $this->admin);
        $this->app['auth']->forgetGuards();
        $before = $this->serialState();

        $user = $this->workerFor('verify', ['edit_products']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $this->verifySerial($user, $session, $serials[2])
            ->assertOk()
            ->assertJsonPath('scan.message', 'Serial CAM-3 is not allocated to '.$order->order_number.'. Part of CAM was shipped outside the scan station, so it cannot be recorded here.')
            ->assertJsonPath('session.record_serials.free', 0);

        $this->complete($user, $session, ['record_serials' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Part of CAM was shipped outside the scan station, so it cannot be recorded here.');

        $this->assertSame($before, $this->serialState());
    }

    public function test_a_shipment_made_outside_the_station_records_onto_its_own_line(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $this->actingAs($this->admin);
        $shipment = app(ShipmentService::class)->create($order, ['carrier' => 'manual', 'items' => [['order_item_id' => $order->items[0]->id, 'quantity' => 1]]], $this->admin);
        $this->app['auth']->forgetGuards();

        // The shipment being verified is not "elsewhere": its units are the
        // ones in front of the user.
        $user = $this->workerFor('verify', ['view_shipments', 'edit_products']);
        $session = $this->sessionId($user, 'verify', 'shipment', $shipment->id);
        $this->verifySerial($user, $session, $serials[1])->assertOk();

        $this->complete($user, $session, ['record_serials' => true])
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'match');
        $this->assertSame([$serials[1]->id], $this->pinned($order->items[0]));
    }

    public function test_recording_is_refused_on_a_line_still_short(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 3);
        $order = $this->order([[$product, 2]]);
        $this->assertSame([$serials[0]->id, $serials[1]->id], $this->pinned($order->items[0]));
        $before = $this->serialState();

        // Only CAM-3 was scanned: the box may still hold CAM-1 or CAM-2, so
        // neither may be released for it.
        $user = $this->workerFor('verify', ['edit_products']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $this->verifySerial($user, $session, $serials[2])
            ->assertOk()
            ->assertJsonPath('scan.message', 'Serial CAM-3 is not allocated to '.$order->order_number.'. Scan every unit of CAM before recording its serials.')
            ->assertJsonPath('session.record_serials.free', 0);

        $this->complete($user, $session, ['record_serials' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Scan every unit of CAM before recording its serials.');

        $this->assertSame($before, $this->serialState());
        $this->assertSame(ScanSession::OPEN, ScanSession::findOrFail($session)->status);
        $this->assertSame(0, ActivityLog::where('action', 'like', 'scanned_%')->count());
    }

    public function test_recording_is_refused_on_a_line_with_a_unit_verified_as_unreadable(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 3);
        $order = $this->order([[$product, 2]]);
        $before = $this->serialState();

        // The box holds CAM-3 and a unit whose label cannot be read: that one
        // may be CAM-1 or CAM-2, so neither may be released for CAM-3.
        $user = $this->workerFor('verify', ['edit_products', 'verify_without_serial']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $this->verifySerial($user, $session, $serials[2])->assertOk();
        $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 1, 'serial_unreadable' => true])
            ->assertOk()
            ->assertJsonPath('session.record_serials.free', 0);

        $this->complete($user, $session, ['record_serials' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', 'A unit of CAM was verified without its serial, so its serials cannot be recorded here.');

        $this->assertSame($before, $this->serialState());
        $this->assertSame(ScanSession::OPEN, ScanSession::findOrFail($session)->status);
    }

    public function test_recording_is_refused_on_a_line_with_a_unit_verified_by_its_barcode(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 3);
        $product->forceFill(['verify_serial_scan' => Product::VERIFY_SERIAL_OPTIONAL])->save();
        $order = $this->order([[$product, 2]]);
        $before = $this->serialState();

        $user = $this->workerFor('verify', ['edit_products']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 1])->assertOk();
        $this->verifySerial($user, $session, $serials[2])
            ->assertOk()
            ->assertJsonPath('scan.message', 'Serial CAM-3 is not allocated to '.$order->order_number.'. A unit of CAM was verified without its serial, so its serials cannot be recorded here.');

        $this->complete($user, $session, ['record_serials' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', 'A unit of CAM was verified without its serial, so its serials cannot be recorded here.');

        $this->assertSame($before, $this->serialState());
    }

    public function test_recording_still_records_complete_lines_beside_a_short_one(): void
    {
        [$camera, $cameras] = $this->serialProduct('CAM', 2);
        [$lens, $lenses] = $this->serialProduct('LENS', 3);
        $order = $this->order([[$camera, 1], [$lens, 2]]);
        [$cameraLine, $lensLine] = [$order->items[0], $order->items[1]];
        $lensesBefore = $this->pinned($lensLine);

        $user = $this->workerFor('verify', ['edit_products']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $this->verifySerial($user, $session, $cameras[1])->assertOk();
        $this->verifySerial($user, $session, $lenses[2])->assertOk();

        // The camera line is complete, so CAM-2 is recorded; the lens line is
        // short, so LENS-3 stays a mismatch with its reason.
        $this->complete($user, $session, ['record_serials' => true])
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'mismatch')
            ->assertJsonCount(1, 'session.summary.recorded_serials')
            ->assertJsonPath('session.summary.recorded_serials.0.serial', 'CAM-2')
            ->assertJsonPath('session.summary.mismatched_units.0.code', 'LENS-3')
            ->assertJsonPath('session.summary.mismatched_units.0.kind', 'not_allocated')
            ->assertJsonPath('session.summary.mismatched_units.0.reason', 'Scan every unit of LENS before recording its serials.');

        $this->assertSame([$cameras[1]->id], $this->pinned($cameraLine));
        $this->assertSame($lensesBefore, $this->pinned($lensLine));
    }

    public function test_a_serial_a_station_pick_took_from_the_line_is_never_swapped_out(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 2]]);
        $line = $order->items[0];
        // A station pick shipped CAM-2; the rest of the line is verified with
        // two free serials. CAM-3 takes CAM-1's place, and CAM-4 has nothing
        // left to replace: CAM-2 is held by the pick.
        $this->pickedShipment($order, $serials[1]);
        $before = $this->serialState();

        $user = $this->workerFor('verify', ['edit_products']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $this->verifySerial($user, $session, $serials[2])->assertOk();
        $this->verifySerial($user, $session, $serials[3])->assertOk();

        $this->complete($user, $session, ['record_serials' => true])
            ->assertStatus(422)
            ->assertJsonPath('rescan.0.code', 'CAM-4');

        $this->assertSame($before, $this->serialState());
        $this->assertSame([$serials[0]->id, $serials[1]->id], $this->pinned($line));
    }

    public function test_a_serial_held_by_an_open_pick_is_not_free(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 1]]);
        $other = $this->order([[$product, 1]]);

        // A pick of the other order took CAM-4 (free) in place of its CAM-2.
        $picker = $this->workerFor('pick', ['edit_products']);
        $pick = $this->sessionId($picker, 'pick', 'order', $other->id);
        $this->scan($picker, $pick, ['product_id' => $product->id, 'serial_id' => $serials[3]->id, 'location_id' => $this->binA->id, 'quantity' => 1])->assertOk();

        $user = $this->workerFor('verify', ['edit_products']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $this->verifySerial($user, $session, $serials[3])
            ->assertOk()
            ->assertJsonPath('scan.message', 'Serial CAM-4 is not allocated to '.$order->order_number.'.')
            ->assertJsonPath('session.record_serials.free', 0);

        $this->complete($user, $session, ['record_serials' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', 'No scanned serial can be recorded.');
    }

    public function test_recording_takes_the_order_lock_before_products_and_serials(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'pgsql'], true)) {
            $this->markTestSkipped('Row locks show in the SQL on MySQL and PostgreSQL only.');
        }

        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $user = $this->workerFor('verify', ['edit_products']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $this->verifySerial($user, $session, $serials[1])->assertOk();

        DB::enableQueryLog();
        $this->complete($user, $session, ['record_serials' => true])->assertOk();
        $locked = collect(DB::getQueryLog())
            ->pluck('query')
            ->filter(fn (string $sql) => str_contains(strtolower($sql), 'for update'))
            ->map(fn (string $sql) => preg_match('/from\s+["`]?(\w+)["`]?/i', $sql, $m) ? $m[1] : '?')
            ->values()
            ->all();
        DB::disableQueryLog();

        // Order, then the session, then products, then serials: a pick takes
        // them in the same order, so the two cannot deadlock.
        $first = fn (string $table) => array_search($table, $locked, true);
        $this->assertSame('orders', $locked[0]);
        $this->assertLessThan($first('products'), $first('scan_sessions'));
        $this->assertLessThan($first('product_serials'), $first('products'));
        $this->assertNotContains('orders', array_slice($locked, 1));
    }

    public function test_the_migration_turns_it_off_for_existing_organizations_only(): void
    {
        $this->approvals(['orders_enabled' => true]);
        $existing = $this->organization;
        $migration = require database_path(self::MIGRATION);
        $migration->up();
        $migration->up(); // idempotent

        $this->assertFalse(ScanningSettings::forOrganization($existing->fresh())->verifySerialSubstitution);
        // The organization's other settings are kept.
        $this->assertEqualsCanonicalizing(['orders_enabled' => true], (array) $existing->fresh()->settings['approvals']);

        $new = $this->makeOrganization('Newco');
        $this->assertTrue(ScanningSettings::forOrganization($new)->verifySerialSubstitution);

        $migration->down();
        $this->assertTrue(ScanningSettings::forOrganization($existing->fresh())->verifySerialSubstitution);
    }

    public function test_an_admin_turns_the_setting_on_and_off(): void
    {
        $this->actingAs($this->admin)
            ->patch('/settings/organization/scanning', ['verify_serial_substitution' => false])
            ->assertRedirect();
        $this->assertFalse(ScanningSettings::forOrganization($this->organization->fresh())->verifySerialSubstitution);

        $this->actingAs($this->admin)
            ->patch('/settings/organization/scanning', ['verify_serial_substitution' => true])
            ->assertRedirect();
        $this->assertTrue(ScanningSettings::forOrganization($this->organization->fresh())->verifySerialSubstitution);

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->workerFor('verify', ['edit_products']))
            ->patch('/settings/organization/scanning', ['verify_serial_substitution' => false])
            ->assertForbidden();
    }

    // ---------- helpers ----------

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
     * @param  array<string, mixed>  $payload
     */
    protected function complete(User $user, int $sessionId, array $payload = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->postJson("/scan/sessions/{$sessionId}/complete", $payload);
    }

    private function verifySerial(User $user, int $session, ProductSerial $serial): TestResponse
    {
        return $this->scan($user, $session, ['product_id' => $serial->product_id, 'serial_id' => $serial->id, 'quantity' => 1]);
    }

    private function pickedShipment(Order $order, ProductSerial $serial): int
    {
        $picker = $this->workerFor('pick');
        $pick = $this->sessionId($picker, 'pick', 'order', $order->id);
        $this->scan($picker, $pick, ['product_id' => $serial->product_id, 'serial_id' => $serial->id, 'location_id' => $this->binA->id, 'quantity' => 1])->assertOk();

        return (int) $this->complete($picker, $pick)->assertOk()->json('session.summary.shipment_id');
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
