<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Approvals\Exceptions\ApprovalException;
use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Notifications\Models\Notification;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Models\ActivityLog;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Models\StockTransfer;
use App\Domains\Stock\Services\ProductLocationStockService;
use App\Domains\Stock\Services\StockTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

/**
 * Deciding a reviewed station move. The move is already booked, so
 * approving its review only acknowledges it, and rejecting it moves the
 * goods back with a second transfer, booked as the approver. When the goods
 * cannot be moved back, the rejection is refused and the review stays open:
 * a move is never left rejected but still standing.
 */
final class ReviewedMoveDecisionTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->approvals(['stock_transfers_enabled' => true, 'stock_transfers_mode' => 'review_after']);
        $this->approver = $this->worker(['view_products', 'transfer_stock', 'approve_stock_transfers']);
    }

    public function test_approving_a_review_acknowledges_it(): void
    {
        [$user] = $this->reviewedMove(3);
        $transfer = StockTransfer::sole();

        $decided = $this->decide($transfer->id, true, 'Fine');

        $this->assertFalse(ApprovalService::bookedOnApproval($decided), 'approving a review books nothing');
        $transfer->refresh();
        $this->assertSame(StockTransfer::APPROVAL_APPROVED, $transfer->approval_status);
        $this->assertSame($this->approver->id, $transfer->approved_by);
        $this->assertSame('Fine', $transfer->approval_notes);
        $this->assertSame('completed', $transfer->status);
        $this->assertSame($user->id, $transfer->completed_by, 'still booked as the mover');
        $this->assertNull($transfer->reversal_transfer_id);
        $this->assertSame(1, StockTransfer::count());
        $this->assertSame(1, StockAdjustment::count());
        $this->assertSame(7, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(3, $this->binQuantity($this->bolt, $this->binB));
        $this->assertTrue(ActivityLog::where('subject_type', $transfer->getMorphClass())->where('subject_id', $transfer->id)
            ->where('action', 'approved')->where('description', "Acknowledged transfer {$transfer->transfer_number}: Fine")->exists());
        $this->assertCount(0, app(ApprovalService::class)->pendingFor($this->approver));
    }

    public function test_rejecting_a_review_reverses_the_move_with_a_second_transfer(): void
    {
        [$user, $scanId] = $this->reviewedMove(3);
        $original = StockTransfer::sole();
        $this->assertSame(7, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(3, $this->binQuantity($this->bolt, $this->binB));

        $decided = $this->decide($original->id, false, 'Wrong bin');

        $this->assertFalse(ApprovalService::bookedOnApproval($decided));
        $reversal = StockTransfer::whereKeyNot($original->id)->sole();
        $this->assertSame($this->binB->id, $reversal->from_location_id);
        $this->assertSame($this->binA->id, $reversal->to_location_id);
        $this->assertSame('completed', $reversal->status);
        $this->assertSame($this->approver->id, $reversal->transferred_by);
        $this->assertSame($this->approver->id, $reversal->completed_by);
        $this->assertNull($reversal->approval_status, 'a reversal is never held');
        $this->assertNull($reversal->approval_kind);
        $this->assertSame("Reverses transfer {$original->transfer_number}, whose review was rejected.", $reversal->notes);
        $this->assertSame([[$this->bolt->id, null, 3]], $reversal->items->map(fn ($i) => [$i->product_id, $i->product_variant_id, $i->quantity])->all());

        $original->refresh();
        $this->assertSame('completed', $original->status, 'nothing is cancelled');
        $this->assertSame(StockTransfer::APPROVAL_REJECTED, $original->approval_status);
        $this->assertSame($reversal->id, $original->reversal_transfer_id);
        $this->assertSame($this->approver->id, $original->approved_by);
        $this->assertSame('Wrong bin', $original->approval_notes);
        $this->assertSame($reversal->id, $decided->reversal_transfer_id);

        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(0, $this->binQuantity($this->bolt, $this->binB));
        $this->assertSame(10, (int) $this->bolt->fresh()->stock);
        $this->assertSame(2, StockAdjustment::where('type', 'transfer')->count(), 'both moves stay in the ledger');

        $this->assertTrue(ActivityLog::where('subject_type', $original->getMorphClass())->where('subject_id', $original->id)->where('action', 'rejected')
            ->where('description', "Rejected transfer {$original->transfer_number} and reversed it by transfer {$reversal->transfer_number}: Wrong bin")->exists());
        $this->assertCount(0, app(ApprovalService::class)->pendingFor($this->approver));

        // The scan cannot be undone again: its move was reversed already.
        $this->undo($user, $scanId)->assertStatus(422)
            ->assertJsonPath('scan.message', "This move was reversed when its review was rejected ({$reversal->transfer_number}).");
        $this->assertSame(2, StockTransfer::count());
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
    }

    public function test_the_reversal_is_not_held_after_the_mode_is_switched_back(): void
    {
        $this->reviewedMove(3);
        $original = StockTransfer::sole();
        // Approve-before is the mode now; the review raised earlier is still
        // a review, and its reversal is still never held.
        $this->approvals(['stock_transfers_enabled' => true, 'stock_transfers_mode' => 'before']);

        $this->decide($original->id, false, 'Not allowed');

        $reversal = StockTransfer::whereKeyNot($original->id)->sole();
        $this->assertSame('completed', $reversal->status);
        $this->assertNull($reversal->approval_status);
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
    }

    public function test_a_reversal_created_through_the_service_is_never_held(): void
    {
        $this->approvals(['stock_transfers_enabled' => true]);

        $transfer = app(StockTransferService::class)->create($this->organization->id, $this->admin, [
            'from_location_id' => $this->binA->id,
            'to_location_id' => $this->binB->id,
            'items' => [['product_id' => $this->bolt->id, 'quantity' => 1]],
        ], StockTransfer::ORIGIN_REVERSAL);

        $this->assertNull($transfer->fresh()->approval_status);
        $this->assertNull($transfer->fresh()->approval_kind);
    }

    public function test_rejecting_is_refused_when_the_stock_has_moved_on(): void
    {
        $this->reviewedMove(3);
        $original = StockTransfer::sole();

        // Two of the three units left the destination bin since.
        $binC = $this->location('A-03', $this->main);
        app(ProductLocationStockService::class)->move($this->bolt->fresh(), $this->binB->id, $binC->id, 2);

        $this->assertRefused($original, $this->approver, "Transfer {$original->transfer_number} could not be reversed: Insufficient stock at the source location for item {$this->bolt->id}: have 1, transfer requires 3.");
        $this->assertSame(7, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(1, $this->binQuantity($this->bolt, $this->binB));
        $this->assertSame(2, $this->binQuantity($this->bolt, $binC));

        // It can still be acknowledged.
        $this->decide($original->id, true);
        $this->assertSame(StockTransfer::APPROVAL_APPROVED, $original->fresh()->approval_status);
    }

    public function test_rejecting_is_refused_when_the_approver_cannot_reach_the_destination(): void
    {
        // Moved into the annex; the approver works in the main warehouse
        // only, so may decide (the source is theirs) but cannot take the
        // goods back out of the annex.
        $this->reviewedMove(4, $this->annexBin);
        $original = StockTransfer::sole();
        $approver = $this->restrictTo($this->approver, $this->main);

        $this->assertRefused($original, $approver, "Transfer {$original->transfer_number} could not be reversed: You do not have access to this location's warehouse.");
        $this->assertSame(6, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(4, $this->binQuantity($this->bolt, $this->annexBin));
    }

    public function test_rejecting_is_refused_when_the_move_was_already_undone_at_the_station(): void
    {
        // The destination already held the product, so it could cover a
        // second move back: the books must still match the shelves.
        StockAdjustment::adjust($this->bolt->fresh(), 5, 'manual', 'Stocked', allowNegative: false, actor: $this->admin, locationId: $this->binB->id);
        $this->assertSame(5, $this->binQuantity($this->bolt, $this->binB));

        [$user, $scanId] = $this->reviewedMove(3);
        $original = StockTransfer::where('approval_kind', StockTransfer::KIND_REVIEW)->sole();
        $this->assertSame(7, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(8, $this->binQuantity($this->bolt, $this->binB));

        $this->undo($user, $scanId)->assertOk()->assertJsonPath('scan.outcome', 'applied');
        $undo = StockTransfer::whereKeyNot($original->id)->sole();
        $this->assertSame($undo->id, $original->fresh()->undo_transfer_id);
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(5, $this->binQuantity($this->bolt, $this->binB));

        $this->assertRefused($original, $this->approver, "Transfer {$original->transfer_number} was already undone at the scan station ({$undo->transfer_number}). Acknowledge it instead.");
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(5, $this->binQuantity($this->bolt, $this->binB));
        $this->assertSame(15, (int) $this->bolt->fresh()->stock);

        // Acknowledging it still works, and moves nothing.
        $this->decide($original->id, true);
        $this->assertSame(StockTransfer::APPROVAL_APPROVED, $original->fresh()->approval_status);
        $this->assertSame(2, StockTransfer::count());
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(5, $this->binQuantity($this->bolt, $this->binB));
    }

    public function test_a_rejection_is_allowed_again_once_a_held_undo_is_cancelled(): void
    {
        [$user, $scanId] = $this->reviewedMove(3);
        $original = StockTransfer::sole();
        // Approve-before is the mode now, so the undo is held, not booked.
        $this->approvals(['stock_transfers_enabled' => true, 'stock_transfers_mode' => 'before']);
        $this->undo($user, $scanId)->assertOk()->assertJsonPath('scan.outcome', 'held');
        $undo = StockTransfer::whereKeyNot($original->id)->sole();
        $this->assertSame($undo->id, $original->fresh()->undo_transfer_id);

        // While the undo waits, a rejection would move the goods back twice.
        $this->assertRefused($original, $this->approver, "Transfer {$original->transfer_number} was already undone at the scan station ({$undo->transfer_number}). Acknowledge it instead.");

        // The held undo is rejected: nothing moved back, so the review can be rejected.
        $this->decide($undo->id, false, 'No');
        $this->decide($original->id, false, 'Wrong bin');
        $this->assertSame(StockTransfer::APPROVAL_REJECTED, $original->fresh()->approval_status);
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(0, $this->binQuantity($this->bolt, $this->binB));
    }

    public function test_a_rejected_review_is_rejected_once(): void
    {
        $this->reviewedMove(3);
        $original = StockTransfer::sole();
        $this->decide($original->id, false, 'Wrong bin');

        try {
            $this->decide($original->id, false, 'Again');
            $this->fail('A second decision should have been refused.');
        } catch (ApprovalException $e) {
            $this->assertSame(ApprovalException::INVALID_STATE, $e->reason);
        }

        $this->assertSame(2, StockTransfer::count());
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
    }

    // ---------- helpers ----------

    /**
     * @return array{0: User, 1: int}
     */
    private function reviewedMove(int $quantity, $to = null): array
    {
        $user = $this->workerFor('move');
        $session = $this->sessionId($user, 'move');
        $scanId = (int) $this->scan($user, $session, [
            'product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'to_location_id' => ($to ?? $this->binB)->id, 'quantity' => $quantity,
        ])->assertOk()->assertJsonPath('scan.outcome', 'applied')->json('scan.id');

        $this->assertSame(StockTransfer::KIND_REVIEW, StockTransfer::findOrFail(Scan::findOrFail($scanId)->effect_id)->approval_kind);

        return [$user, $scanId];
    }

    private function decide(int $transferId, bool $approve, ?string $notes = null, ?User $approver = null): StockTransfer
    {
        $approver ??= $this->approver;
        $this->actingAs($approver);
        try {
            $service = app(ApprovalService::class);

            return $approve
                ? $service->approve($approver, ApprovalService::STOCK_TRANSFER, $transferId, $notes)
                : $service->reject($approver, ApprovalService::STOCK_TRANSFER, $transferId, (string) $notes);
        } finally {
            $this->app['auth']->forgetGuards();
        }
    }

    private function assertRefused(StockTransfer $transfer, User $approver, string $message): void
    {
        $transfers = StockTransfer::count();
        $ledger = StockAdjustment::count();

        try {
            $this->decide($transfer->id, false, 'Wrong bin', $approver);
            $this->fail('The rejection should have been refused.');
        } catch (ApprovalException $e) {
            $this->assertSame(ApprovalException::INVALID_STATE, $e->reason);
            $this->assertSame($message, $e->getMessage());
        }

        $transfer->refresh();
        $this->assertSame('completed', $transfer->status);
        $this->assertSame(StockTransfer::APPROVAL_PENDING, $transfer->approval_status, 'never rejected but standing');
        $this->assertNull($transfer->approved_by);
        $this->assertNull($transfer->reversal_transfer_id);
        $this->assertSame($transfers, StockTransfer::count(), 'no reversal is left behind');
        $this->assertSame($ledger, StockAdjustment::count());
        $this->assertFalse(ActivityLog::where('subject_type', $transfer->getMorphClass())->where('subject_id', $transfer->id)->where('action', 'rejected')->exists());
        $this->assertFalse(Notification::where('type', 'approval_rejected')->exists());
    }
}
