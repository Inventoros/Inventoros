<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Notifications\Models\Notification;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Models\ActivityLog;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Models\StockAdjustmentRequest;
use App\Domains\Stock\Models\StockTransfer;
use App\Domains\Stock\Services\StockTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

/**
 * Review-after mode: a scan station move posts at once and is raised for
 * review, since the goods have already moved on the floor. Every other
 * change (adjustments, blind receipts, transfers made on the transfer
 * screen or through the API) keeps waiting for approval first.
 */
final class ReviewAfterMoveTest extends TestCase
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

    public function test_a_station_move_posts_at_once_and_is_raised_for_review(): void
    {
        [$user, $scanId] = $this->move(3);

        $this->assertSame(7, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(3, $this->binQuantity($this->bolt, $this->binB));
        $this->assertSame(10, (int) $this->bolt->fresh()->stock, 'a move does not change the total on hand');

        $transfer = StockTransfer::sole();
        $this->assertSame('completed', $transfer->status);
        $this->assertSame($user->id, $transfer->completed_by);
        $this->assertSame(StockTransfer::APPROVAL_PENDING, $transfer->approval_status);
        $this->assertSame(StockTransfer::KIND_REVIEW, $transfer->approval_kind);
        $this->assertSame($user->id, $transfer->approval_requested_by);
        $this->assertNotNull($transfer->approval_requested_at);
        $this->assertFalse($transfer->complete_on_approval, 'nothing is left to book');
        $this->assertNull($transfer->reversal_transfer_id);
        $this->assertSame($user->id, StockAdjustment::where('type', 'transfer')->sole()->user_id);

        $scan = Scan::findOrFail($scanId);
        $this->assertSame(Scan::APPLIED, $scan->outcome);
        $this->assertSame(['kind' => 'reverse_move'], $scan->undo_data);
        $this->assertSame("Moved 3 x BOLT-1 from A-01 to A-02 ({$transfer->transfer_number}). It is waiting for review.", $scan->message);

        $this->assertTrue(ActivityLog::where('subject_type', $transfer->getMorphClass())->where('subject_id', $transfer->id)
            ->where('action', 'approval_requested')->where('user_id', $user->id)
            ->where('description', "Transfer {$transfer->transfer_number} was booked at the scan station and is waiting for review")->exists());
        $this->assertTrue(Notification::where('user_id', $this->approver->id)->where('type', 'approval_requested')->exists());
        $this->assertFalse(Notification::where('user_id', $user->id)->where('type', 'approval_requested')->exists(), 'the mover is not asked to review their own move');

        $pending = app(ApprovalService::class)->pendingFor($this->approver);
        $this->assertCount(1, $pending);
        $this->assertSame($transfer->id, $pending->first()['id']);
    }

    public function test_the_review_is_raised_in_the_same_transaction_as_the_move(): void
    {
        // Notifications and hooks wait for the commit; the scan answer
        // already sees the review.
        $user = $this->workerFor('move');
        $session = $this->sessionId($user, 'move');
        $fired = [];
        add_action('approval_requested', function (array $item) use (&$fired) {
            $fired[] = [$item['type'], $item['id'], StockTransfer::findOrFail($item['id'])->status];
        });

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'to_location_id' => $this->binB->id, 'quantity' => 2])
            ->assertOk()->assertJsonPath('scan.outcome', 'applied');

        $transfer = StockTransfer::sole();
        $this->assertSame([['stock_transfer', $transfer->id, 'completed']], $fired);
    }

    public function test_undo_moves_it_back_and_the_undo_is_reviewed_too(): void
    {
        [$user, $scanId] = $this->move(3);
        $original = StockTransfer::sole();

        $this->undo($user, $scanId)->assertOk()->assertJsonPath('scan.outcome', 'applied');

        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(0, $this->binQuantity($this->bolt, $this->binB));
        $this->assertNotNull(Scan::findOrFail($scanId)->undone_at);

        $back = StockTransfer::whereKeyNot($original->id)->sole();
        $this->assertSame($this->binB->id, $back->from_location_id);
        $this->assertSame($this->binA->id, $back->to_location_id);
        $this->assertSame('completed', $back->status);
        $this->assertSame(StockTransfer::KIND_REVIEW, $back->approval_kind);
        $this->assertSame(StockTransfer::APPROVAL_PENDING, $back->approval_status);

        // The original stays under review as it was.
        $this->assertSame(StockTransfer::APPROVAL_PENDING, $original->fresh()->approval_status);
        $this->assertCount(2, app(ApprovalService::class)->pendingFor($this->approver));
    }

    public function test_a_move_is_not_reviewed_when_transfers_need_no_approval(): void
    {
        $this->approvals(['stock_transfers_enabled' => false, 'stock_transfers_mode' => 'review_after']);
        $this->move(3);

        $transfer = StockTransfer::sole();
        $this->assertSame('completed', $transfer->status);
        $this->assertNull($transfer->approval_status);
        $this->assertNull($transfer->approval_kind);
        $this->assertSame(3, $this->binQuantity($this->bolt, $this->binB));
    }

    public function test_approve_before_mode_still_holds_station_moves(): void
    {
        $this->approvals(['stock_transfers_enabled' => true, 'stock_transfers_mode' => 'before']);
        $user = $this->workerFor('move');
        $session = $this->sessionId($user, 'move');

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'to_location_id' => $this->binB->id, 'quantity' => 3])
            ->assertOk()->assertJsonPath('scan.outcome', 'held');

        $transfer = StockTransfer::sole();
        $this->assertSame('pending', $transfer->status);
        $this->assertNull($transfer->approval_kind);
        $this->assertTrue($transfer->complete_on_approval);
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
    }

    public function test_a_station_adjustment_is_still_held(): void
    {
        $this->approvals(['stock_transfers_enabled' => true, 'stock_transfers_mode' => 'review_after', 'stock_adjustments_enabled' => true]);
        $user = $this->workerFor('adjust');
        $session = $this->sessionId($user, 'adjust');

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => -3, 'type' => 'damage'])
            ->assertOk()->assertJsonPath('scan.outcome', 'held');

        $this->assertSame(10, (int) $this->bolt->fresh()->stock);
        $this->assertSame(0, StockAdjustment::count());
        $this->assertSame(StockAdjustmentRequest::STATUS_PENDING, StockAdjustmentRequest::sole()->status);
    }

    public function test_a_blind_receipt_is_still_held(): void
    {
        $this->approvals(['stock_transfers_enabled' => true, 'stock_transfers_mode' => 'review_after', 'stock_adjustments_enabled' => true]);
        $user = $this->worker(['view_products', 'manage_stock']);
        $session = $this->sessionId($user, 'receive');

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 5])
            ->assertOk()->assertJsonPath('scan.outcome', 'held');

        $this->assertSame(10, (int) $this->bolt->fresh()->stock);
        $this->assertSame(0, StockAdjustment::count());
        $this->assertSame(5, (int) StockAdjustmentRequest::sole()->quantity);
    }

    public function test_a_transfer_made_on_the_transfer_screen_is_still_held(): void
    {
        $user = $this->worker(['view_products', 'transfer_stock']);

        $this->actingAs($user)->post(route('stock-transfers.store'), [
            'from_location_id' => $this->binA->id,
            'to_location_id' => $this->binB->id,
            // Request data never chooses the origin.
            'origin' => 'station',
            'items' => [['product_id' => $this->bolt->id, 'quantity' => 4]],
        ])->assertSessionHasNoErrors();

        $this->assertHeldTransfer();
    }

    public function test_a_transfer_made_through_the_api_is_still_held(): void
    {
        $user = $this->worker(['view_products', 'transfer_stock']);
        $token = $user->createToken('transfers', ['*'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->postJson('/api/v1/stock-transfers', [
            'from_location_id' => $this->binA->id,
            'to_location_id' => $this->binB->id,
            'origin' => 'station',
            'items' => [['product_id' => $this->bolt->id, 'quantity' => 4]],
        ])->assertCreated();

        $this->assertHeldTransfer();
        $this->withToken($token)->postJson('/api/v1/stock-transfers/'.StockTransfer::sole()->id.'/complete')->assertStatus(422);
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
    }

    public function test_the_transfer_service_refuses_an_unknown_origin(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        app(StockTransferService::class)->create($this->organization->id, $this->admin, [
            'from_location_id' => $this->binA->id,
            'to_location_id' => $this->binB->id,
            'items' => [['product_id' => $this->bolt->id, 'quantity' => 1]],
        ], 'anywhere');
    }

    // ---------- helpers ----------

    /**
     * @return array{0: User, 1: int}
     */
    private function move(int $quantity): array
    {
        $user = $this->workerFor('move');
        $session = $this->sessionId($user, 'move');
        $scanId = (int) $this->scan($user, $session, [
            'product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'to_location_id' => $this->binB->id, 'quantity' => $quantity,
        ])->assertOk()->assertJsonPath('scan.outcome', 'applied')->json('scan.id');

        return [$user, $scanId];
    }

    private function assertHeldTransfer(): void
    {
        $transfer = StockTransfer::sole();
        $this->assertSame('pending', $transfer->status);
        $this->assertSame(StockTransfer::APPROVAL_PENDING, $transfer->approval_status);
        $this->assertNull($transfer->approval_kind);
        $this->assertFalse($transfer->complete_on_approval);
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(0, $this->binQuantity($this->bolt, $this->binB));
    }
}
