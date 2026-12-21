<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Purchasing\Models\PurchaseOrder;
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
}
