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
use App\Mail\ApprovalEmail;
use App\Mcp\Servers\InventorosServer;
use App\Mcp\Tools\DecideApprovalTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

/**
 * A move held for approval at the scan station has already happened on the
 * floor, so approving it books it: the transfer is completed as the
 * approver. When it cannot be completed the approval is refused and the
 * transfer keeps waiting, so the approver can reject it instead.
 */
final class HeldMoveApprovalTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->approvals(['stock_transfers_enabled' => true]);
        $this->approver = $this->worker(['view_products', 'transfer_stock', 'approve_stock_transfers']);
    }

    public function test_approving_a_station_held_move_completes_it(): void
    {
        [$user, $scanId] = $this->heldMove(3);
        $transfer = StockTransfer::sole();
        $this->assertTrue($transfer->complete_on_approval);
        $this->assertSame(
            "Move of 3 x BOLT-1 from A-01 to A-02 is waiting for approval ({$transfer->transfer_number}). It is booked when approved.",
            Scan::findOrFail($scanId)->message,
        );

        $this->approve($transfer->id);

        $transfer->refresh();
        $this->assertSame('completed', $transfer->status);
        $this->assertSame(StockTransfer::APPROVAL_APPROVED, $transfer->approval_status);
        $this->assertSame($this->approver->id, $transfer->approved_by);
        $this->assertSame($this->approver->id, $transfer->completed_by);
        $this->assertNotNull($transfer->completed_at);
        $this->assertSame(7, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(3, $this->binQuantity($this->bolt, $this->binB));
        $this->assertSame(10, (int) $this->bolt->fresh()->stock, 'a move does not change the total on hand');
        $this->assertSame($this->approver->id, StockAdjustment::where('type', 'transfer')->sole()->user_id);

        // The scan keeps its outcome; it already said the move was held.
        $this->assertSame(Scan::HELD, Scan::findOrFail($scanId)->outcome);

        $this->assertTrue(ActivityLog::where('subject_type', $transfer->getMorphClass())->where('subject_id', $transfer->id)->where('action', 'approved')
            ->where('description', "Approved and completed transfer {$transfer->transfer_number}")->exists());
        $notice = Notification::where('user_id', $user->id)->where('type', 'approval_approved')->sole();
        $this->assertStringContainsString('was approved and completed by', $notice->message);
        Mail::assertQueued(ApprovalEmail::class, function (ApprovalEmail $mail) use ($user, $transfer): bool {
            if (! $mail->hasTo($user->email)) {
                return false;
            }
            $sentence = "{$this->approver->name} approved and completed your transfer {$transfer->transfer_number}.";
            $this->assertStringContainsString($sentence, $mail->render());
            $this->assertStringContainsString($sentence, view('emails.text.approval', $mail->data + ['brandName' => 'Inventoros'])->render());

            return true;
        });
    }

    public function test_the_queue_says_approving_books_the_move_and_the_flash_says_it_was_completed(): void
    {
        $this->heldMove(3);
        $transfer = StockTransfer::sole();

        $this->actingAs($this->approver)->get(route('approvals.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('pending.0.type', 'stock_transfer')
                ->where('pending.0.id', $transfer->id)
                ->where('pending.0.complete_on_approval', true));

        // The same flag on the API and GraphQL queues.
        $token = $this->approver->createToken('queue', ['*'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/approvals')->assertOk()->assertJsonPath('data.0.complete_on_approval', true);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/graphql', ['query' => '{ pendingApprovals { id complete_on_approval } }'])
            ->assertOk()
            ->assertJsonPath('data.pendingApprovals.0.complete_on_approval', true);
        $this->app['auth']->forgetGuards();

        $this->actingAs($this->approver)
            ->post(route('approvals.approve', ['type' => 'stock_transfer', 'id' => $transfer->id]))
            ->assertSessionHas('success', 'Request approved and completed.');
        $this->assertSame('completed', $transfer->fresh()->status);
    }

    public function test_the_api_says_the_move_was_approved_and_completed(): void
    {
        $this->heldMove(3);
        $transfer = StockTransfer::sole();
        $token = $this->approver->createToken('approve', ['*'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->postJson("/api/v1/approvals/stock_transfer/{$transfer->id}/approve")
            ->assertOk()
            ->assertJsonPath('message', 'Request approved and completed')
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.complete_on_approval', true)
            ->assertJsonPath('data.transfer_status', 'completed');
    }

    public function test_the_mcp_tool_says_the_move_was_booked(): void
    {
        $this->heldMove(3);
        $transfer = StockTransfer::sole();
        $this->app['auth']->forgetGuards();

        InventorosServer::actingAs($this->approver)
            ->tool(DecideApprovalTool::class, ['type' => 'stock_transfer', 'id' => $transfer->id, 'decision' => 'approve'])
            ->assertOk()
            ->assertSee("Request approved and completed: transfer {$transfer->transfer_number} is booked and its stock has moved.")
            ->assertSee('"transfer_status":"completed"');
        $this->assertSame('completed', $transfer->fresh()->status);
    }

    public function test_the_answer_comes_from_the_approval_not_from_the_transfer_state(): void
    {
        $this->heldMove(3);
        $transfer = StockTransfer::sole();
        // Completed some other way while its approval still waits: approving
        // it books nothing, so the answer must not say it was completed.
        $transfer->forceFill(['status' => 'completed'])->save();
        $token = $this->approver->createToken('approve', ['*'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->postJson("/api/v1/approvals/stock_transfer/{$transfer->id}/approve")
            ->assertOk()
            ->assertJsonPath('message', 'Request approved');
    }

    public function test_the_booked_mark_stays_on_the_decided_model_and_is_never_stored(): void
    {
        $this->heldMove(3);
        $transfer = StockTransfer::sole();

        $this->actingAs($this->approver);
        $decided = app(ApprovalService::class)->approve($this->approver, ApprovalService::STOCK_TRANSFER, $transfer->id);
        $this->app['auth']->forgetGuards();

        $this->assertTrue(ApprovalService::bookedOnApproval($decided));
        $this->assertSame('completed', $decided->status);
        // Not an attribute: it never reaches the row, the request summary
        // or anything serialized from the model.
        $this->assertArrayNotHasKey('booked_by_approval', $decided->getAttributes());
        $this->assertArrayNotHasKey('bookedByApproval', $decided->getAttributes());
        $this->assertStringNotContainsStringIgnoringCase('booked', json_encode($decided->toArray()));
        $this->assertStringNotContainsStringIgnoringCase('booked', json_encode(app(ApprovalService::class)->describe(ApprovalService::STOCK_TRANSFER, $decided)));
        // The transfer read back later was not decided by this call.
        $this->assertFalse(ApprovalService::bookedOnApproval($transfer->fresh()));
    }

    public function test_graphql_returns_the_transfer_status_after_approval(): void
    {
        $this->heldMove(3);
        $transfer = StockTransfer::sole();
        $token = $this->approver->createToken('approve', ['*'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->postJson('/graphql', [
            'query' => "mutation { decideApproval(type: \"stock_transfer\", id: {$transfer->id}, decision: \"approve\") { status complete_on_approval transfer_status } }",
        ])
            ->assertOk()
            ->assertJsonPath('data.decideApproval.status', 'approved')
            ->assertJsonPath('data.decideApproval.transfer_status', 'completed');
    }

    public function test_an_ordinary_transfer_is_approved_without_being_completed(): void
    {
        $transfer = StockTransfer::create([
            'organization_id' => $this->organization->id,
            'transfer_number' => 'TR-PLAIN',
            'from_location_id' => $this->binA->id,
            'to_location_id' => $this->binB->id,
            'status' => 'pending',
            'approval_status' => StockTransfer::APPROVAL_PENDING,
            'transferred_by' => $this->worker(['view_products', 'transfer_stock'])->id,
        ]);
        $token = $this->approver->createToken('approve', ['*'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->postJson("/api/v1/approvals/stock_transfer/{$transfer->id}/approve")
            ->assertOk()
            ->assertJsonPath('message', 'Request approved')
            ->assertJsonPath('data.complete_on_approval', false)
            ->assertJsonPath('data.transfer_status', 'pending');

        $this->assertSame('pending', $transfer->fresh()->status);
    }

    public function test_approval_is_refused_when_the_approver_cannot_complete_the_move(): void
    {
        $user = $this->restrictTo($this->workerFor('move'), $this->main);
        // Approvers see a transfer from either end; completing it takes stock
        // out of the source, which this approver has no access to.
        $approver = $this->restrictTo($this->approver, $this->annex);
        $this->heldMove(4, $user, $this->annexBin->id);
        $transfer = StockTransfer::sole();

        $this->assertRefused($transfer, $approver, "Transfer {$transfer->transfer_number} could not be completed: You do not have access to this location's warehouse.");
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(0, $this->binQuantity($this->bolt, $this->annexBin));
    }

    public function test_approval_is_refused_when_the_source_no_longer_holds_the_stock(): void
    {
        $this->heldMove(8);
        $transfer = StockTransfer::sole();

        // Stock left the bin some other way while the move waited.
        StockAdjustment::adjust($this->bolt->fresh(), -5, 'damage', 'Crushed', allowNegative: false, actor: $this->admin, locationId: $this->binA->id);
        $this->assertSame(5, $this->binQuantity($this->bolt, $this->binA));

        $this->assertRefused($transfer, $this->approver, "Transfer {$transfer->transfer_number} could not be completed: Insufficient stock for Hex bolt: have 5, transfer requires 8.");
        $this->assertSame(5, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(0, $this->binQuantity($this->bolt, $this->binB));
        $this->assertSame(1, StockAdjustment::count(), 'only the damage adjustment');
    }

    public function test_approval_is_refused_when_the_stock_moved_to_another_bin(): void
    {
        $this->heldMove(8);
        $transfer = StockTransfer::sole();

        // The product total is unchanged, but the units are no longer in
        // the source bin.
        $binC = $this->location('A-03', $this->main);
        app(ProductLocationStockService::class)->move($this->bolt->fresh(), $this->binA->id, $binC->id, 6);
        $this->assertSame(4, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(10, (int) $this->bolt->fresh()->stock);

        $this->assertRefused($transfer, $this->approver, "Transfer {$transfer->transfer_number} could not be completed: Insufficient stock at the source location for item {$this->bolt->id}: have 4, transfer requires 8.");
        $this->assertSame(4, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(0, $this->binQuantity($this->bolt, $this->binB));
        $this->assertSame(6, $this->binQuantity($this->bolt, $binC));
        $this->assertSame(10, (int) $this->bolt->fresh()->stock);
        $this->assertSame(0, StockAdjustment::count());
    }

    public function test_undo_of_a_station_move_after_approval_moves_it_back(): void
    {
        [$user, $scanId] = $this->heldMove(3);
        $this->approve(StockTransfer::sole()->id);
        $this->assertSame(3, $this->binQuantity($this->bolt, $this->binB));

        // The move is booked, so undo moves it back, held like any move.
        $this->undo($user, $scanId)->assertOk()->assertJsonPath('scan.outcome', 'held');
        $reverse = StockTransfer::where('status', 'pending')->sole();
        $this->assertSame($this->binB->id, $reverse->from_location_id);
        $this->assertTrue($reverse->complete_on_approval);
        $this->assertNull(Scan::findOrFail($scanId)->undone_at);

        $this->approve($reverse->id);

        $this->assertSame('completed', $reverse->fresh()->status);
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(0, $this->binQuantity($this->bolt, $this->binB));

        $this->undo($user, $scanId)->assertStatus(422)->assertJsonPath('scan.message', 'This scan was already undone.');
        $this->assertNotNull(Scan::findOrFail($scanId)->undone_at);
        $this->assertSame(2, StockTransfer::count());
    }

    public function test_rejecting_a_station_held_move_cancels_it(): void
    {
        [$user, $scanId] = $this->heldMove(3);
        $transfer = StockTransfer::sole();

        $this->actingAs($this->approver);
        app(ApprovalService::class)->reject($this->approver, ApprovalService::STOCK_TRANSFER, $transfer->id, 'Wrong bin');
        $this->app['auth']->forgetGuards();

        $transfer->refresh();
        $this->assertSame('cancelled', $transfer->status);
        $this->assertSame(StockTransfer::APPROVAL_REJECTED, $transfer->approval_status);
        $this->assertNull($transfer->completed_at);
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(0, $this->binQuantity($this->bolt, $this->binB));
        $this->assertSame(0, StockAdjustment::count());
        $this->assertSame(Scan::HELD, Scan::findOrFail($scanId)->outcome);
    }

    // ---------- helpers ----------

    /**
     * @return array{0: User, 1: int}
     */
    private function heldMove(int $quantity, ?User $user = null, ?int $to = null): array
    {
        $user ??= $this->workerFor('move');
        $session = $this->sessionId($user, 'move');
        $scanId = (int) $this->scan($user, $session, [
            'product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'to_location_id' => $to ?? $this->binB->id, 'quantity' => $quantity,
        ])->assertOk()->assertJsonPath('scan.outcome', 'held')->json('scan.id');

        return [$user, $scanId];
    }

    private function approve(int $transferId, ?User $approver = null): void
    {
        $approver ??= $this->approver;
        $this->actingAs($approver);
        try {
            app(ApprovalService::class)->approve($approver, ApprovalService::STOCK_TRANSFER, $transferId);
        } finally {
            $this->app['auth']->forgetGuards();
        }
    }

    private function assertRefused(StockTransfer $transfer, User $approver, string $message): void
    {
        try {
            $this->approve($transfer->id, $approver);
            $this->fail('The approval should have been refused.');
        } catch (ApprovalException $e) {
            $this->assertSame(ApprovalException::INVALID_STATE, $e->reason);
            $this->assertSame($message, $e->getMessage());
        }

        $transfer->refresh();
        $this->assertSame('pending', $transfer->status);
        $this->assertSame(StockTransfer::APPROVAL_PENDING, $transfer->approval_status);
        $this->assertNull($transfer->approved_by);
        $this->assertNull($transfer->approved_at);
        $this->assertNull($transfer->completed_at);
        $this->assertFalse(ActivityLog::where('subject_type', $transfer->getMorphClass())->where('subject_id', $transfer->id)->where('action', 'approved')->exists());
        $this->assertFalse(Notification::where('type', 'approval_approved')->exists());
    }
}
