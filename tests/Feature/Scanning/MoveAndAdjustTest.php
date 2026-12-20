<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Scanning\Models\Scan;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Models\StockAdjustmentRequest;
use App\Domains\Stock\Models\StockTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

final class MoveAndAdjustTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    // ---------- move ----------

    public function test_a_move_completes_a_core_transfer_between_bins(): void
    {
        $user = $this->workerFor('move');
        $session = $this->sessionId($user, 'move');

        $this->scan($user, $session, [
            'product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'to_location_id' => $this->binB->id, 'quantity' => 4,
        ])->assertOk()->assertJsonPath('scan.outcome', 'applied');

        $this->assertSame(10, (int) $this->bolt->fresh()->stock, 'a move never changes the total');
        $this->assertSame(6, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(4, $this->binQuantity($this->bolt, $this->binB));

        $transfer = StockTransfer::sole();
        $this->assertSame('completed', $transfer->status);
        $this->assertSame($user->id, (int) $transfer->completed_by);

        $ledger = StockAdjustment::sole();
        $this->assertSame('transfer', $ledger->type);
        $this->assertSame(0, $ledger->adjustment_quantity);
        $this->assertSame((new StockTransfer)->getMorphClass(), $ledger->reference_type);
    }

    public function test_a_move_larger_than_the_source_bin_is_refused_and_leaves_nothing_behind(): void
    {
        $user = $this->workerFor('move');
        $session = $this->sessionId($user, 'move');

        $this->scan($user, $session, [
            'product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'to_location_id' => $this->binB->id, 'quantity' => 11,
        ])->assertStatus(422)->assertJsonPath('scan.outcome', 'refused');

        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(0, StockTransfer::count(), 'the pending transfer is rolled back with the failed completion');
        $this->assertSame(0, StockAdjustment::count());
    }

    public function test_a_move_waits_for_approval_when_transfers_need_it_and_undo_cancels_it(): void
    {
        $this->approvals(['stock_transfers_enabled' => true]);
        $user = $this->workerFor('move');
        $session = $this->sessionId($user, 'move');

        $scanId = $this->scan($user, $session, [
            'product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'to_location_id' => $this->binB->id, 'quantity' => 2,
        ])->assertOk()->assertJsonPath('scan.outcome', 'held')->json('scan.id');

        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
        $transfer = StockTransfer::sole();
        $this->assertSame('pending', $transfer->status);
        $this->assertSame(StockTransfer::APPROVAL_PENDING, $transfer->approval_status);

        $this->undo($user, $scanId)->assertOk();
        $this->assertSame('cancelled', $transfer->fresh()->status);
    }

    public function test_undoing_a_move_moves_the_stock_back(): void
    {
        $user = $this->workerFor('move');
        $session = $this->sessionId($user, 'move');
        $scanId = $this->scan($user, $session, [
            'product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'to_location_id' => $this->binB->id, 'quantity' => 3,
        ])->json('scan.id');

        $this->undo($user, $scanId)->assertOk()->assertJsonPath('scan.outcome', 'applied');

        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(0, $this->binQuantity($this->bolt, $this->binB));
        $this->assertSame(2, StockTransfer::where('status', 'completed')->count());
    }

    public function test_a_restricted_user_cannot_move_stock_out_of_another_warehouse(): void
    {
        $nut = $this->product('NUT-1', 'Nut', 5, $this->annexBin);
        $user = $this->restrictTo($this->workerFor('move'), $this->main);
        $session = $this->sessionId($user, 'move');

        $this->scan($user, $session, [
            'product_id' => $nut->id, 'location_id' => $this->annexBin->id, 'to_location_id' => $this->binA->id, 'quantity' => 1,
        ])->assertForbidden();

        $this->assertSame(5, $this->binQuantity($nut, $this->annexBin));
        $this->assertSame(0, StockTransfer::count());
    }

    public function test_moving_needs_the_core_transfer_permission_too(): void
    {
        $user = $this->worker(['view_products']);

        $this->openSession($user, 'move')->assertForbidden();
    }

    // ---------- adjust ----------

    public function test_an_adjustment_goes_through_the_core_ledger_with_its_reason(): void
    {
        $user = $this->workerFor('adjust');
        $session = $this->sessionId($user, 'adjust');

        $this->scan($user, $session, [
            'product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => -3, 'type' => 'damage',
        ])->assertOk()->assertJsonPath('scan.outcome', 'applied');

        $this->assertSame(7, (int) $this->bolt->fresh()->stock);
        $this->assertSame(7, $this->binQuantity($this->bolt, $this->binA));

        $ledger = StockAdjustment::sole();
        $this->assertSame('damage', $ledger->type);
        $this->assertSame(-3, $ledger->adjustment_quantity);
        $this->assertSame(10, $ledger->quantity_before);
        $this->assertSame(7, $ledger->quantity_after);
        $this->assertSame($user->id, $ledger->user_id);
    }

    public function test_an_adjustment_below_zero_is_refused(): void
    {
        $user = $this->workerFor('adjust');
        $session = $this->sessionId($user, 'adjust');

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => -11, 'type' => 'loss'])
            ->assertStatus(422)->assertJsonPath('scan.outcome', 'refused');

        $this->assertSame(10, (int) $this->bolt->fresh()->stock);
        $this->assertSame(0, StockAdjustment::count());
    }

    public function test_adjustments_over_the_approval_threshold_are_held_and_cannot_be_undone_here(): void
    {
        $this->approvals(['stock_adjustments_enabled' => true, 'stock_adjustments_quantity_threshold' => 5]);
        $user = $this->workerFor('adjust');
        $session = $this->sessionId($user, 'adjust');

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => -2, 'type' => 'damage'])
            ->assertOk()->assertJsonPath('scan.outcome', 'applied');
        $held = $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => -6, 'type' => 'loss'])
            ->assertOk()->assertJsonPath('scan.outcome', 'held');

        $this->assertSame(8, (int) $this->bolt->fresh()->stock);
        $this->assertSame(-6, (int) StockAdjustmentRequest::sole()->quantity);

        $this->undo($user, $held->json('scan.id'))->assertStatus(422);
        $this->assertSame('pending', StockAdjustmentRequest::sole()->status);
    }

    public function test_undoing_an_adjustment_books_a_correction_and_twice_is_refused(): void
    {
        $user = $this->workerFor('adjust');
        $session = $this->sessionId($user, 'adjust');
        $scanId = $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => -4, 'type' => 'damage'])
            ->json('scan.id');

        $this->undo($user, $scanId, 'undo-1')->assertOk();
        $this->undo($user, $scanId, 'undo-1')->assertOk()->assertJsonPath('duplicate', true);
        $this->undo($user, $scanId, 'undo-2')->assertStatus(422);

        $this->assertSame(10, (int) $this->bolt->fresh()->stock);
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(2, StockAdjustment::count());
    }

    public function test_only_the_scanner_or_an_admin_can_undo(): void
    {
        $user = $this->workerFor('adjust');
        $other = $this->workerFor('adjust');
        $session = $this->sessionId($user, 'adjust');
        $scanId = $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 1, 'type' => 'manual'])->json('scan.id');

        $this->undo($other, $scanId)->assertForbidden();
        $this->assertSame(11, (int) $this->bolt->fresh()->stock);

        $this->undo($this->admin, $scanId)->assertOk();
        $this->assertSame(10, (int) $this->bolt->fresh()->stock);
    }

    public function test_a_restricted_user_cannot_adjust_without_a_bin_or_in_another_warehouse(): void
    {
        $user = $this->restrictTo($this->workerFor('adjust'), $this->main);
        $session = $this->sessionId($user, 'adjust');

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->annexBin->id, 'quantity' => 1, 'type' => 'manual'])
            ->assertForbidden();
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 1, 'type' => 'manual'])
            ->assertForbidden();

        $this->assertSame(10, (int) $this->bolt->fresh()->stock);
        $this->assertSame(0, StockAdjustment::count());
    }

    public function test_duplicate_client_id_is_applied_once(): void
    {
        $user = $this->workerFor('adjust');
        $session = $this->sessionId($user, 'adjust');
        $payload = ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => -2, 'type' => 'damage'];

        $first = $this->scan($user, $session, $payload, 'retry-1')->assertOk()->assertJsonPath('duplicate', false);
        $second = $this->scan($user, $session, $payload, 'retry-1')->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame($first->json('scan.id'), $second->json('scan.id'));
        $this->assertSame($first->json('scan.message'), $second->json('scan.message'));
        $this->assertSame(8, (int) $this->bolt->fresh()->stock, 'applied once');
        $this->assertSame(8, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(1, StockAdjustment::count());
        $this->assertSame(1, Scan::where('client_id', 'retry-1')->count());

        // A refused scan is remembered too: the retry gets the same refusal
        // and still changes nothing.
        $refused = ['product_id' => $this->bolt->id, 'quantity' => -50, 'type' => 'loss'];
        $no = $this->scan($user, $session, $refused, 'retry-2')->assertStatus(422)->assertJsonPath('scan.outcome', 'refused');
        $this->scan($user, $session, $refused, 'retry-2')
            ->assertStatus(422)
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('scan.id', $no->json('scan.id'));

        $this->assertSame(8, (int) $this->bolt->fresh()->stock);
        $this->assertSame(1, StockAdjustment::count());
        $this->assertSame(1, Scan::where('client_id', 'retry-2')->count());
    }
}
