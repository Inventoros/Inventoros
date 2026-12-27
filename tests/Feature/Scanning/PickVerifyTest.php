<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Fulfillment\Enums\ShipmentStatus;
use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Fulfillment\Models\ShipmentItem;
use App\Domains\Fulfillment\Services\ShipmentService;
use App\Domains\Sales\Enums\OrderStatus;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Scanning\Models\ScanSession;
use App\Domains\Scanning\Models\ScanSessionLine;
use App\Domains\Scanning\Services\StationService;
use App\Domains\Stock\Models\StockAdjustment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

final class PickVerifyTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_picking_records_units_and_done_hands_them_to_a_pending_core_shipment(): void
    {
        $nut = $this->product('NUT-1', 'Nut', 8, $this->binB);
        $order = $this->order([[$this->bolt, 3], [$nut, 2]]);
        $stockAfterOrder = [(int) $this->bolt->fresh()->stock, (int) $nut->fresh()->stock];
        $ledgerRows = StockAdjustment::count();

        $user = $this->workerFor('pick');
        $session = $this->sessionId($user, 'pick', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 3])
            ->assertOk()->assertJsonPath('scan.outcome', 'recorded');
        $this->scan($user, $session, ['product_id' => $nut->id, 'location_id' => $this->binB->id, 'quantity' => 1])
            ->assertOk()
            ->assertJsonPath('session.lines.1.quantity', 1);

        // Picking moves no stock: core took it out when the order was created.
        $this->assertSame($stockAfterOrder, [(int) $this->bolt->fresh()->stock, (int) $nut->fresh()->stock]);
        $this->assertSame($ledgerRows, StockAdjustment::count());

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.status', 'completed')
            ->assertJsonPath('session.summary.units', 4);

        $shipment = Shipment::sole();
        $this->assertSame(ShipmentStatus::PENDING, $shipment->status);
        $this->assertSame('manual', $shipment->carrier);
        $this->assertSame($order->id, $shipment->order_id);
        $this->assertEqualsCanonicalizing(
            [[$order->items[0]->id, 3], [$order->items[1]->id, 1]],
            ShipmentItem::all()->map(fn ($i) => [$i->order_item_id, $i->quantity])->all(),
        );
        $this->assertSame($shipment->id, ScanSession::find($session)->shipment_id);
        $this->assertSame([$order->items[0]->id => 0, $order->items[1]->id => 1], app(ShipmentService::class)->remainingQuantities($order));

        // Finishing twice creates nothing more.
        $this->complete($user, $session)->assertOk();
        $this->assertSame(1, Shipment::count());
    }

    public function test_over_picking_is_refused_also_across_two_open_sessions(): void
    {
        $order = $this->order([[$this->bolt, 3]]);
        $first = $this->workerFor('pick');
        $second = $this->workerFor('pick');
        $a = $this->sessionId($first, 'pick', 'order', $order->id);
        $b = $this->sessionId($second, 'pick', 'order', $order->id);

        $this->scan($first, $a, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 2])->assertOk();
        $this->scan($second, $b, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 2])
            ->assertStatus(422)->assertJsonPath('scan.outcome', 'refused');
        $this->scan($second, $b, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 1])->assertOk();
        $this->scan($first, $a, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 1])
            ->assertStatus(422);

        $this->complete($first, $a)->assertOk();
        $this->complete($second, $b)->assertOk();
        $this->assertSame(3, (int) ShipmentItem::sum('quantity'), 'never more than the order line');
    }

    public function test_items_not_on_the_order_and_picks_without_a_bin_are_refused(): void
    {
        $order = $this->order([[$this->bolt, 1]]);
        $nut = $this->product('NUT-1', 'Nut', 8, $this->binB);
        $user = $this->workerFor('pick');
        $session = $this->sessionId($user, 'pick', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $nut->id, 'location_id' => $this->binB->id, 'quantity' => 1])->assertStatus(422);
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 1])->assertStatus(422);
        $this->complete($user, $session)->assertStatus(422);
        $this->assertSame(0, Shipment::count());
    }

    public function test_cancelled_orders_and_orders_waiting_for_approval_cannot_be_picked(): void
    {
        $user = $this->workerFor('pick');

        $cancelled = $this->order([[$this->bolt, 1]]);
        $cancelled->forceFill(['status' => OrderStatus::CANCELLED])->save();
        $this->openSession($user, 'pick', 'order', $cancelled->id)->assertStatus(422);

        $this->approvals(['orders_enabled' => true]);
        $waiting = $this->order([[$this->bolt, 1]]);
        $this->assertTrue($waiting->fresh()->isPendingApproval());
        $this->openSession($user, 'pick', 'order', $waiting->id)->assertStatus(422);
    }

    public function test_a_backordered_order_cannot_be_picked(): void
    {
        $order = $this->order([[$this->bolt, 1]]);
        $order->forceFill(['backordered_at' => now()])->save();

        $this->openSession($this->workerFor('pick'), 'pick', 'order', $order->id)
            ->assertStatus(422)
            ->assertJsonFragment(['message' => $order->order_number.' has items on backorder and cannot ship until all stock arrives.']);
        $this->assertSame(0, ScanSession::count());
    }

    public function test_an_order_with_a_preorder_line_cannot_be_picked_before_its_street_date(): void
    {
        $order = $this->order([[$this->bolt, 1]]);
        $release = now()->addDays(5)->toDateString();
        $this->bolt->forceFill(['release_date' => $release])->save();

        $this->openSession($this->workerFor('pick'), 'pick', 'order', $order->id)
            ->assertStatus(422)
            ->assertJsonFragment(['message' => $order->order_number.' has preorder items and cannot ship before '.$release.'.']);
        $this->assertSame(0, ScanSession::count());
    }

    public function test_an_order_whose_street_date_has_passed_opens_normally(): void
    {
        $order = $this->order([[$this->bolt, 1]]);
        $this->bolt->forceFill(['release_date' => now()->subDay()->toDateString()])->save();

        $this->openSession($this->workerFor('pick'), 'pick', 'order', $order->id)->assertOk();
    }

    public function test_a_pick_scan_is_refused_once_the_order_goes_on_backorder(): void
    {
        $order = $this->order([[$this->bolt, 2]]);
        $user = $this->workerFor('pick');
        $session = $this->sessionId($user, 'pick', 'order', $order->id);

        $order->forceFill(['backordered_at' => now()])->save();

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('scan.outcome', 'refused')
            ->assertJsonPath('scan.message', $order->order_number.' has items on backorder and cannot ship until all stock arrives.');
        $this->assertSame(0, (int) ScanSessionLine::where('scan_session_id', $session)->sum('quantity'));
    }

    public function test_a_pick_scan_is_refused_once_the_order_gets_a_future_street_date(): void
    {
        $order = $this->order([[$this->bolt, 2]]);
        $user = $this->workerFor('pick');
        $session = $this->sessionId($user, 'pick', 'order', $order->id);
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 1])->assertOk();

        $release = now()->addDays(3)->toDateString();
        $this->bolt->forceFill(['release_date' => $release])->save();

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('scan.outcome', 'refused')
            ->assertJsonPath('scan.message', $order->order_number.' has preorder items and cannot ship before '.$release.'.');
        $this->assertSame(1, (int) ScanSessionLine::where('scan_session_id', $session)->sum('quantity'));
    }

    public function test_done_is_refused_when_the_order_gets_a_future_street_date_after_picking(): void
    {
        $order = $this->order([[$this->bolt, 2]]);
        $user = $this->workerFor('pick');
        $session = $this->sessionId($user, 'pick', 'order', $order->id);
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 2])->assertOk();

        $release = now()->addDays(3)->toDateString();
        $this->bolt->forceFill(['release_date' => $release])->save();

        $this->complete($user, $session)
            ->assertStatus(422)
            ->assertJsonPath('message', $order->order_number.' has preorder items and cannot ship before '.$release.'.');
        $this->assertSame(0, Shipment::count());
        $this->assertSame(ScanSession::OPEN, ScanSession::find($session)->status);
        $this->assertSame(2, (int) ScanSessionLine::where('scan_session_id', $session)->sum('quantity'));
    }

    public function test_reopening_a_held_order_returns_the_pickers_open_session_so_it_can_be_abandoned(): void
    {
        $order = $this->order([[$this->bolt, 3]]);
        $user = $this->workerFor('pick');
        $this->openSession($user, 'pick', 'order', $order->id)->assertOk()->assertJsonPath('hold', null);
        $session = $this->sessionId($user, 'pick', 'order', $order->id);
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 1])->assertOk();

        $order->forceFill(['backordered_at' => now()])->save();
        $held = $order->order_number.' has items on backorder and cannot ship until all stock arrives.';

        // A reload gets the session back, with what was picked on it, and
        // says why it cannot be picked now.
        $this->openSession($user, 'pick', 'order', $order->id)
            ->assertOk()
            ->assertJsonPath('session.id', $session)
            ->assertJsonPath('session.lines.0.quantity', 1)
            ->assertJsonPath('hold', $held);

        // Picking and Done stay refused while the hold lasts.
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 1])
            ->assertStatus(422)->assertJsonPath('scan.message', $held);
        $this->complete($user, $session)->assertStatus(422)->assertJsonPath('message', $held);
        $this->assertSame(0, Shipment::count());

        // Someone without an open session on it still cannot start one.
        $this->openSession($this->workerFor('pick'), 'pick', 'order', $order->id)->assertStatus(422)->assertJsonPath('message', $held);
        $this->assertSame(1, ScanSession::count());

        $this->cancel($user, $session)->assertOk()->assertJsonPath('session.status', 'cancelled');
        $this->openSession($user, 'pick', 'order', $order->id)->assertStatus(422)->assertJsonPath('message', $held);
    }

    public function test_reopening_a_held_order_checks_the_warehouse_first(): void
    {
        $order = $this->order([[$this->bolt, 3]], ['warehouse_id' => $this->main->id]);
        $user = $this->restrictTo($this->workerFor('pick'), $this->main);
        $session = $this->sessionId($user, 'pick', 'order', $order->id);

        $order->forceFill(['warehouse_id' => $this->annex->id, 'backordered_at' => now()])->save();

        $this->openSession($user, 'pick', 'order', $order->id)->assertForbidden();
        $this->assertSame(ScanSession::OPEN, ScanSession::find($session)->status);
    }

    public function test_undo_takes_a_pick_back_out_of_the_session(): void
    {
        $order = $this->order([[$this->bolt, 3]]);
        $user = $this->workerFor('pick');
        $session = $this->sessionId($user, 'pick', 'order', $order->id);
        $scanId = $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 2])->json('scan.id');

        $this->undo($user, $scanId)->assertOk()->assertJsonPath('session.lines.0.quantity', 0);
        $this->complete($user, $session)->assertStatus(422);
    }

    public function test_cancelling_a_pick_session_hands_nothing_off(): void
    {
        $order = $this->order([[$this->bolt, 3]]);
        $user = $this->workerFor('pick');
        $session = $this->sessionId($user, 'pick', 'order', $order->id);
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 2]);

        $this->actingAs($user)->postJson("/scan/sessions/{$session}/cancel")->assertOk()->assertJsonPath('session.status', 'cancelled');
        $this->assertSame(0, Shipment::count());

        // A cancelled session's picks no longer hold units back from others.
        $other = $this->workerFor('pick');
        $next = $this->sessionId($other, 'pick', 'order', $order->id);
        $this->scan($other, $next, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 3])->assertOk();
    }

    public function test_an_admin_can_cancel_another_users_open_pick_session(): void
    {
        $order = $this->order([[$this->bolt, 3]]);
        $picker = $this->workerFor('pick');
        $session = $this->sessionId($picker, 'pick', 'order', $order->id);
        $this->scan($picker, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 3])->assertOk();

        // The abandoned session holds every unit: nobody else can pick.
        $other = $this->workerFor('pick');
        $next = $this->sessionId($other, 'pick', 'order', $order->id);
        $this->scan($other, $next, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 1])->assertStatus(422);

        $this->cancel($this->admin, $session)->assertOk()->assertJsonPath('session.status', 'cancelled');
        $this->assertSame(ScanSession::CANCELLED, ScanSession::find($session)->status);
        $this->assertSame(0, Shipment::count());

        $this->scan($other, $next, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 3])->assertOk();
        $this->complete($other, $next)->assertOk();
        $this->assertSame(3, (int) ShipmentItem::sum('quantity'));
    }

    public function test_a_non_admin_cannot_cancel_another_users_open_pick_session(): void
    {
        $order = $this->order([[$this->bolt, 3]]);
        $picker = $this->workerFor('pick');
        $session = $this->sessionId($picker, 'pick', 'order', $order->id);
        $this->scan($picker, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 3])->assertOk();

        $this->cancel($this->workerFor('pick'), $session)->assertForbidden();
        $this->cancel($this->member, $session)->assertForbidden();

        $this->assertSame(ScanSession::OPEN, ScanSession::find($session)->status);
    }

    public function test_picking_needs_shipment_rights_and_the_orders_warehouse(): void
    {
        $order = $this->order([[$this->bolt, 1]], ['warehouse_id' => $this->annex->id]);

        $this->openSession($this->worker(['view_orders']), 'pick', 'order', $order->id)->assertForbidden();

        $restricted = $this->restrictTo($this->workerFor('pick'), $this->main);
        $this->openSession($restricted, 'pick', 'order', $order->id)->assertForbidden();
    }

    public function test_a_restricted_user_cannot_pick_or_verify_an_order_with_no_warehouse(): void
    {
        $order = $this->order([[$this->bolt, 1]]);
        $order->forceFill(['warehouse_id' => null])->save();

        // Users with no warehouse restriction open it.
        $this->openSession($this->workerFor('pick'), 'pick', 'order', $order->id)->assertOk();
        $this->openSession($this->workerFor('verify'), 'verify', 'order', $order->id)->assertOk();

        $this->openSession($this->restrictTo($this->workerFor('pick'), $this->main), 'pick', 'order', $order->id)->assertForbidden();
        $this->openSession($this->restrictTo($this->workerFor('verify'), $this->main), 'verify', 'order', $order->id)->assertForbidden();
        $this->assertSame(2, ScanSession::count());

        // So do users who may access every warehouse, once the organization restricts.
        $this->openSession($this->workerFor('pick', ['access_all_warehouses']), 'pick', 'order', $order->id)->assertOk();
    }

    public function test_a_restricted_user_cannot_verify_a_shipment_with_no_warehouse(): void
    {
        $order = $this->order([[$this->bolt, 1]]);
        $shipment = Shipment::create([
            'organization_id' => $this->organization->id, 'order_id' => $order->id, 'carrier' => 'manual', 'status' => 'pending',
        ]);
        $this->assertNull($shipment->fresh()->warehouse_id);

        $this->openSession($this->workerFor('verify', ['view_shipments']), 'verify', 'shipment', $shipment->id)->assertOk();

        $this->openSession($this->restrictTo($this->workerFor('verify', ['view_shipments']), $this->main), 'verify', 'shipment', $shipment->id)
            ->assertForbidden();
        $this->assertSame(1, ScanSession::count());

        $this->openSession($this->workerFor('verify', ['view_shipments', 'access_all_warehouses']), 'verify', 'shipment', $shipment->id)->assertOk();
    }

    public function test_an_open_pick_session_stops_serving_a_user_who_lost_access_to_the_order(): void
    {
        $order = $this->order([[$this->bolt, 3]]);
        $order->forceFill(['warehouse_id' => null])->save();

        $user = $this->workerFor('pick');
        $session = $this->sessionId($user, 'pick', 'order', $order->id);
        $scanId = (int) $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 1], 'before-restriction')
            ->assertOk()->json('scan.id');

        // Someone who may access every warehouse keeps working alongside.
        $other = $this->workerFor('pick', ['access_all_warehouses']);
        $otherSession = $this->sessionId($other, 'pick', 'order', $order->id);

        $user = $this->restrictTo($user, $this->main);

        // Resending a scan applied before gets no answer (or session state) either.
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 1], 'before-restriction')
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingAs($user)->getJson("/scan/sessions/{$session}")->assertForbidden();
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 1])->assertForbidden();
        $this->resolveCode($user, 'BOLT-1', ['session_id' => $session])->assertForbidden();
        $this->undo($user, $scanId)->assertForbidden();
        $this->complete($user, $session)->assertForbidden();
        $this->assertSame(1, (int) ScanSessionLine::where('scan_session_id', $session)->sum('quantity'));
        $this->assertSame(0, Shipment::count());

        // Getting rid of the session stays allowed.
        $this->cancel($user, $session)->assertOk()->assertJsonPath('session.status', 'cancelled');

        $this->app['auth']->forgetGuards();
        $this->actingAs($other)->getJson("/scan/sessions/{$otherSession}")->assertOk();
        $this->scan($other, $otherSession, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 2])->assertOk();
        $this->complete($other, $otherSession)->assertOk()->assertJsonPath('session.status', 'completed');
        $this->assertSame(1, Shipment::count());
    }

    public function test_an_open_pick_session_stops_serving_a_user_who_lost_the_workflow_permission(): void
    {
        $order = $this->order([[$this->bolt, 3]]);
        $user = $this->workerFor('pick');
        $session = $this->sessionId($user, 'pick', 'order', $order->id);
        $scanId = (int) $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 1])
            ->assertOk()->json('scan.id');

        $this->app['auth']->forgetGuards();
        $this->actingAs($user)->getJson("/scan/sessions/{$session}")->assertOk();
        $this->resolveCode($user, 'BOLT-1', ['session_id' => $session])->assertOk();
        $lines = fn () => ScanSessionLine::where('scan_session_id', $session)->orderBy('id')->pluck('quantity', 'id')->all();
        $before = $lines();

        // The role no longer allows picking (view_products stays, so lookups are allowed).
        $user->roles()->sole()->update(['permissions' => ['view_products', 'view_orders']]);
        $user = $user->fresh();

        $this->app['auth']->forgetGuards();
        $this->actingAs($user)->getJson("/scan/sessions/{$session}")->assertForbidden();
        $this->resolveCode($user, 'BOLT-1', ['session_id' => $session])->assertForbidden();
        $this->resolveCode($user, 'BOLT-1')->assertOk();

        // Nor can they pick, take a pick back or finish.
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 1])->assertForbidden();
        $this->undo($user, $scanId)->assertForbidden();
        $this->complete($user, $session)->assertForbidden();
        $this->assertSame($before, $lines());
        $this->assertSame(ScanSession::OPEN, ScanSession::find($session)->status);
        $this->assertNull(Scan::find($scanId)->undone_at);
        $this->assertSame(0, Shipment::count());

        $this->cancel($user, $session)->assertOk()->assertJsonPath('session.status', 'cancelled');
    }

    public function test_an_open_verify_session_stops_serving_a_user_who_lost_access_to_the_shipment(): void
    {
        $order = $this->order([[$this->bolt, 2]]);
        $shipment = Shipment::create([
            'organization_id' => $this->organization->id, 'order_id' => $order->id, 'carrier' => 'manual', 'status' => 'pending',
        ]);
        ShipmentItem::create(['shipment_id' => $shipment->id, 'order_item_id' => $order->items[0]->id, 'quantity' => 2]);

        $user = $this->workerFor('verify', ['view_shipments']);
        $session = $this->sessionId($user, 'verify', 'shipment', $shipment->id);

        $user = $this->restrictTo($user, $this->main);

        $this->app['auth']->forgetGuards();
        $this->actingAs($user)->getJson("/scan/sessions/{$session}")->assertForbidden();
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 1])->assertForbidden();
        $this->complete($user, $session)->assertForbidden();
        $this->assertSame(0, (int) ScanSessionLine::where('scan_session_id', $session)->sum('quantity'));
        $this->assertSame(ScanSession::OPEN, ScanSession::find($session)->status);
    }

    // ---------- verify ----------

    public function test_verifying_an_order_compares_scans_with_the_lines_and_changes_nothing(): void
    {
        $nut = $this->product('NUT-1', 'Nut', 8, $this->binB);
        $washer = $this->product('WSH-1', 'Washer', 8, $this->binB);
        $order = $this->order([[$this->bolt, 2], [$nut, 1]]);
        $ledgerRows = StockAdjustment::count();
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 1])->assertOk()->assertJsonPath('session.lines.0.expected', 2);
        $this->scan($user, $session, ['product_id' => $nut->id, 'quantity' => 2])->assertOk();
        $this->scan($user, $session, ['product_id' => $washer->id, 'quantity' => 1])->assertOk();

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'mismatch')
            ->assertJsonPath('session.summary.short.0.scanned', 1)
            ->assertJsonPath('session.summary.over.0.scanned', 2)
            ->assertJsonPath('session.summary.extra.0.scanned', 1);

        $this->assertSame($ledgerRows, StockAdjustment::count());
        $this->assertSame(0, Shipment::count());
    }

    public function test_verifying_a_shipment_that_matches(): void
    {
        $order = $this->order([[$this->bolt, 3]]);
        $this->actingAs($this->admin);
        $shipment = app(ShipmentService::class)->create($order, ['carrier' => 'manual', 'items' => [['order_item_id' => $order->items[0]->id, 'quantity' => 2]]], $this->admin);
        $this->app['auth']->forgetGuards();

        $user = $this->workerFor('verify', ['view_shipments']);
        $session = $this->sessionId($user, 'verify', 'shipment', $shipment->id);

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 2])->assertOk();
        $this->complete($user, $session)->assertOk()->assertJsonPath('session.summary.result', 'match');

        $this->openSession($this->workerFor('verify'), 'verify', 'shipment', $shipment->id)->assertForbidden();
    }

    public function test_verify_refuses_cancelled_or_delivered_orders_and_shipments(): void
    {
        $user = $this->workerFor('verify', ['view_shipments']);

        $cancelled = $this->order([[$this->bolt, 1]]);
        $cancelled->forceFill(['status' => OrderStatus::CANCELLED])->save();
        $this->openSession($user, 'verify', 'order', $cancelled->id)
            ->assertStatus(422)
            ->assertJsonFragment(['message' => $cancelled->order_number.' is cancelled and cannot be verified.']);

        $delivered = $this->order([[$this->bolt, 1]]);
        $delivered->forceFill(['status' => OrderStatus::DELIVERED])->save();
        $this->openSession($user, 'verify', 'order', $delivered->id)->assertStatus(422);

        $order = $this->order([[$this->bolt, 3]]);
        $this->actingAs($this->admin);
        $make = fn () => app(ShipmentService::class)->create($order, ['carrier' => 'manual', 'items' => [['order_item_id' => $order->items[0]->id, 'quantity' => 1]]], $this->admin);
        $shipments = [$make(), $make(), $make()];
        $this->app['auth']->forgetGuards();

        $shipments[0]->forceFill(['status' => ShipmentStatus::CANCELLED])->save();
        $this->openSession($user, 'verify', 'shipment', $shipments[0]->id)->assertStatus(422);

        $shipments[1]->forceFill(['status' => ShipmentStatus::DELIVERED])->save();
        $this->openSession($user, 'verify', 'shipment', $shipments[1]->id)->assertStatus(422);

        // A live shipment of a cancelled order is refused too.
        $order->forceFill(['status' => OrderStatus::CANCELLED])->save();
        $this->openSession($user, 'verify', 'shipment', $shipments[2]->id)->assertStatus(422);
    }

    public function test_a_verify_whose_order_is_cancelled_meanwhile_completes_as_a_mismatch_with_the_reason(): void
    {
        $order = $this->order([[$this->bolt, 2]]);
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 2])->assertOk();

        $order->forceFill(['status' => OrderStatus::CANCELLED])->save();

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.status', 'completed')
            ->assertJsonPath('session.summary.result', 'mismatch')
            ->assertJsonPath('session.summary.reason', $order->order_number.' was cancelled while it was being verified.');
    }

    public function test_a_verify_scan_on_a_session_completed_meanwhile_is_refused_and_changes_nothing(): void
    {
        $order = $this->order([[$this->bolt, 2]]);
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $stale = ScanSession::findOrFail($session);

        $this->complete($user, $session)->assertOk();

        $result = app(StationService::class)->commit($user, $stale, ['client_id' => 'late-scan', 'product_id' => $this->bolt->id, 'quantity' => 1]);

        $this->assertSame('refused', $result['scan']->outcome);
        $this->assertSame(0, (int) ScanSessionLine::where('scan_session_id', $session)->sum('quantity'));
    }
}
