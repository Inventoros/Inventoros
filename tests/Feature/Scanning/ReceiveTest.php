<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Purchasing\Models\PurchaseOrderItem;
use App\Domains\Purchasing\Services\PurchaseOrderService;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Models\StockAdjustmentRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

final class ReceiveTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    /** @var list<array{id: int, quantity: int}> ledger rows created during a simulated race */
    private array $booked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_receiving_against_a_purchase_order_books_stock_through_the_core_receive_path(): void
    {
        $po = $this->sentPurchaseOrder([[$this->bolt, 5]]);
        $user = $this->workerFor('receive');
        $session = $this->sessionId($user, 'receive', 'purchase_order', $po->id);

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 3])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'applied')
            ->assertJsonPath('purchase_order_lines.0.received', 3)
            ->assertJsonPath('purchase_order_lines.0.remaining', 2);

        $this->assertSame(13, (int) $this->bolt->fresh()->stock);
        $this->assertSame(13, $this->binQuantity($this->bolt, $this->binA), 'received into the product location');
        $this->assertSame(PurchaseOrder::STATUS_PARTIAL, $po->fresh()->status);

        $ledger = StockAdjustment::where('product_id', $this->bolt->id)->where('type', 'purchase')->sole();
        $this->assertSame(3, $ledger->adjustment_quantity);
        $this->assertSame((new PurchaseOrder)->getMorphClass(), $ledger->reference_type);
        $this->assertSame($ledger->id, Scan::where('action', 'receive_po')->sole()->effect_id, 'the scan names the ledger row it created');
        $this->assertSame($po->id, $ledger->reference_id);
        $this->assertSame($user->id, $ledger->user_id);

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 2])->assertOk();
        $this->assertSame(PurchaseOrder::STATUS_RECEIVED, $po->fresh()->status);
    }

    public function test_over_receiving_and_items_not_on_the_order_are_refused_without_touching_stock(): void
    {
        $po = $this->sentPurchaseOrder([[$this->bolt, 2]]);
        $nut = $this->product('NUT-1', 'Nut', 0, $this->binB);
        $user = $this->workerFor('receive');
        $session = $this->sessionId($user, 'receive', 'purchase_order', $po->id);

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 3])
            ->assertStatus(422)
            ->assertJsonPath('scan.outcome', 'refused');

        $this->scan($user, $session, ['product_id' => $nut->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('scan.outcome', 'refused');

        $this->assertSame(10, (int) $this->bolt->fresh()->stock);
        $this->assertSame(0, (int) $nut->fresh()->stock);
        $this->assertSame(0, StockAdjustment::count());
        $this->assertSame(0, (int) $po->fresh()->items->first()->quantity_received);
    }

    public function test_a_line_with_its_own_receiving_location_names_the_bin_the_stock_went_into(): void
    {
        $po = $this->sentPurchaseOrder([[$this->bolt, 5]]);
        $po->items->first()->forceFill(['receiving_location_id' => $this->binB->id])->save();
        $user = $this->workerFor('receive');
        $session = $this->sessionId($user, 'receive', 'purchase_order', $po->id);

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 3])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'applied')
            ->assertJsonPath('scan.message', 'Received 3 x BOLT-1 on '.$po->po_number.' into '.$this->binB->code.'.');

        $this->assertSame(3, $this->binQuantity($this->bolt, $this->binB), 'core booked into the line\'s receiving bin');
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame($this->binB->id, Scan::where('action', 'receive_po')->sole()->location_id);
    }

    public function test_a_receipt_that_loses_part_of_the_line_to_another_receipt_records_only_what_was_booked(): void
    {
        $po = $this->sentPurchaseOrder([[$this->bolt, 10]]);
        $user = $this->workerFor('receive');
        $session = $this->sessionId($user, 'receive', 'purchase_order', $po->id);
        $this->receiveElsewhereAfterTheStationReadsTheLine($po, 6);

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 10])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'applied')
            ->assertJsonPath('scan.quantity', 4)
            ->assertJsonPath('scan.message', 'Received 4 of 10 x BOLT-1 on '.$po->po_number.' into '.$this->binA->code.'. The rest was already received.');

        $this->assertSame([6, 4], array_column($this->booked, 'quantity'), 'the other receipt booked 6, this one the 4 left');
        $this->assertSame(20, (int) $this->bolt->fresh()->stock);
        $this->assertSame(10, (int) $po->fresh()->items->first()->quantity_received);
        $this->assertSame(PurchaseOrder::STATUS_RECEIVED, $po->fresh()->status);

        $scan = Scan::where('action', 'receive_po')->sole();
        $this->assertSame(4, $scan->quantity);
        $this->assertSame('stock_adjustment', $scan->effect_type);
        $this->assertSame($this->booked[1]['id'], $scan->effect_id, 'the scan names its own ledger row, not the other receipt\'s');
        $this->assertSame(4, StockAdjustment::find($scan->effect_id)->adjustment_quantity);
    }

    public function test_a_receipt_that_loses_the_whole_line_to_another_receipt_is_refused(): void
    {
        $nut = $this->product('NUT-1', 'Nut', 0, $this->binB);
        $po = $this->sentPurchaseOrder([[$this->bolt, 10], [$nut, 5]]);
        $user = $this->workerFor('receive');
        $session = $this->sessionId($user, 'receive', 'purchase_order', $po->id);
        $this->receiveElsewhereAfterTheStationReadsTheLine($po, 10);

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 4])
            ->assertStatus(422)
            ->assertJsonPath('scan.outcome', 'refused')
            ->assertJsonPath('scan.message', 'BOLT-1 on '.$po->po_number.' is already fully received.');

        $this->assertSame([10], array_column($this->booked, 'quantity'), 'only the other receipt booked stock');
        $this->assertSame(0, Scan::where('outcome', '!=', 'refused')->count(), 'nothing recorded as received');
        $this->assertSame(0, (int) Scan::where('outcome', 'refused')->sole()->effect_id);
    }

    public function test_a_receipt_that_loses_the_last_line_of_the_order_is_refused_as_fully_received(): void
    {
        $po = $this->sentPurchaseOrder([[$this->bolt, 10]]);
        $user = $this->workerFor('receive');
        $session = $this->sessionId($user, 'receive', 'purchase_order', $po->id);
        $this->receiveElsewhereAfterTheStationReadsTheLine($po, 10);

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 4])
            ->assertStatus(422)
            ->assertJsonPath('scan.outcome', 'refused')
            ->assertJsonPath('scan.message', 'BOLT-1 on '.$po->po_number.' is already fully received.');

        $this->assertSame([10], array_column($this->booked, 'quantity'), 'only the other receipt booked stock');
        $this->assertSame(0, Scan::where('outcome', '!=', 'refused')->count(), 'nothing recorded as received');
    }

    public function test_a_draft_purchase_order_cannot_be_received(): void
    {
        $po = $this->sentPurchaseOrder([[$this->bolt, 2]]);
        $po->forceFill(['status' => PurchaseOrder::STATUS_DRAFT])->save();

        $this->openSession($this->workerFor('receive'), 'receive', 'purchase_order', $po->id)
            ->assertStatus(422)
            ->assertJsonPath('refused', true);
    }

    public function test_a_double_submitted_scan_receives_once(): void
    {
        $po = $this->sentPurchaseOrder([[$this->bolt, 5]]);
        $user = $this->workerFor('receive');
        $session = $this->sessionId($user, 'receive', 'purchase_order', $po->id);

        $first = $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 2], 'same-scan-1')->assertOk();
        $second = $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 2], 'same-scan-1')->assertOk();

        $second->assertJsonPath('duplicate', true)->assertJsonPath('scan.id', $first->json('scan.id'));
        $this->assertSame(12, (int) $this->bolt->fresh()->stock);
        $this->assertSame(1, StockAdjustment::where('type', 'purchase')->count());
        $this->assertSame(1, Scan::where('client_id', 'same-scan-1')->count());
    }

    public function test_blind_receiving_adds_stock_into_the_scanned_location(): void
    {
        $user = $this->worker(['view_products', 'manage_stock']);
        $session = $this->sessionId($user, 'receive');

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binB->id, 'quantity' => 4])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'applied');

        $this->assertSame(14, (int) $this->bolt->fresh()->stock);
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(4, $this->binQuantity($this->bolt, $this->binB));

        $ledger = StockAdjustment::sole();
        $this->assertSame('manual', $ledger->type);
        $this->assertSame(4, $ledger->adjustment_quantity);
        $this->assertSame($this->binB->id, (int) $ledger->location_id);
    }

    public function test_blind_receiving_needs_a_location_and_manage_stock(): void
    {
        $poOnly = $this->workerFor('receive');
        $this->openSession($poOnly, 'receive')->assertForbidden();

        $user = $this->worker(['view_products', 'manage_stock']);
        $session = $this->sessionId($user, 'receive');
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 4])->assertStatus(422);

        $this->assertSame(10, (int) $this->bolt->fresh()->stock);
    }

    public function test_blind_receiving_is_held_when_adjustments_need_approval(): void
    {
        $this->approvals(['stock_adjustments_enabled' => true, 'stock_adjustments_quantity_threshold' => 2]);
        $user = $this->worker(['view_products', 'manage_stock']);
        $session = $this->sessionId($user, 'receive');

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 5])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'held')
            ->assertJsonPath('scan.undoable', false);

        $this->assertSame(10, (int) $this->bolt->fresh()->stock, 'held adjustments do not move stock');
        $this->assertSame(0, StockAdjustment::count());
        $request = StockAdjustmentRequest::sole();
        $this->assertSame(5, (int) $request->quantity);
        $this->assertSame('pending', $request->status);
    }

    public function test_a_purchase_order_session_checks_each_receipt_bin_after_access_is_narrowed(): void
    {
        // A purchase order has no warehouse of its own: core shows it to
        // anyone who may see purchase orders and checks the bin of each
        // receipt. The station applies the same rule to an open session.
        $po = $this->sentPurchaseOrder([[$this->bolt, 5]]);
        $user = $this->workerFor('receive');
        $session = $this->sessionId($user, 'receive', 'purchase_order', $po->id);
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 1])->assertOk();

        $user = $this->restrictTo($user, $this->annex);

        // The line's bin (A-01) is in a warehouse the user can no longer access.
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 1])->assertForbidden();
        $this->assertSame(11, (int) $this->bolt->fresh()->stock);

        $this->app['auth']->forgetGuards();
        $this->actingAs($user)->getJson("/scan/sessions/{$session}")->assertOk()->assertJsonPath('purchase_order_lines.0.received', 1);
        $this->complete($user, $session)->assertOk()->assertJsonPath('session.status', 'completed');
    }

    public function test_a_restricted_user_cannot_receive_into_another_warehouse(): void
    {
        $user = $this->restrictTo($this->worker(['view_products', 'manage_stock']), $this->main);
        $session = $this->sessionId($user, 'receive');

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->annexBin->id, 'quantity' => 1])
            ->assertForbidden();

        $this->assertSame(10, (int) $this->bolt->fresh()->stock);
        $this->assertSame(0, Scan::where('outcome', '!=', 'refused')->count());

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binB->id, 'quantity' => 1])
            ->assertOk();
        $this->assertSame(11, (int) $this->bolt->fresh()->stock);
    }

    public function test_receipts_against_a_purchase_order_cannot_be_undone_here(): void
    {
        $po = $this->sentPurchaseOrder([[$this->bolt, 5]]);
        $user = $this->workerFor('receive');
        $session = $this->sessionId($user, 'receive', 'purchase_order', $po->id);
        $scanId = $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 1])->json('scan.id');

        $this->undo($user, $scanId)->assertStatus(422);
        $this->assertSame(11, (int) $this->bolt->fresh()->stock);
    }

    public function test_undoing_a_blind_receipt_reverses_it_through_a_correction(): void
    {
        $user = $this->worker(['view_products', 'manage_stock']);
        $session = $this->sessionId($user, 'receive');
        $scanId = $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binB->id, 'quantity' => 3])->json('scan.id');

        $this->undo($user, $scanId)->assertOk()->assertJsonPath('scan.outcome', 'applied');
        $this->undo($user, $scanId)->assertStatus(422);

        $this->assertSame(10, (int) $this->bolt->fresh()->stock);
        $this->assertSame(0, $this->binQuantity($this->bolt, $this->binB));
        $this->assertSame(['manual', 'correction'], StockAdjustment::orderBy('id')->pluck('type')->all());
        $this->assertNotNull(Scan::find($scanId)->undone_at);
    }

    /**
     * Another receipt of the PO's first line (core PO screen, a second
     * station) lands right after the station has read the line and before
     * the station's own receipt takes the locks.
     *
     * It runs inside the scan's transaction, so a refused scan rolls it back
     * too; every ledger row created is kept in $booked to assert on anyway.
     */
    private function receiveElsewhereAfterTheStationReadsTheLine(PurchaseOrder $po, int $quantity): void
    {
        $lineId = $po->items->first()->id;
        $done = false;

        StockAdjustment::created(function (StockAdjustment $adjustment) {
            $this->booked[] = ['id' => $adjustment->id, 'quantity' => (int) $adjustment->adjustment_quantity];
        });

        PurchaseOrderItem::retrieved(function (PurchaseOrderItem $item) use ($po, $lineId, $quantity, &$done) {
            if ($done || $item->id !== $lineId) {
                return;
            }
            $done = true;

            app(PurchaseOrderService::class)->receive($po->fresh(), $this->admin, [
                ['id' => $lineId, 'quantity_to_receive' => $quantity],
            ]);
        });
    }
}
