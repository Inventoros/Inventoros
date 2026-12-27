<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Organizations\Models\User;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Models\StockAdjustmentRequest;
use App\Domains\Stock\Models\StockTransfer;
use App\Domains\Stock\Services\StockTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

/**
 * An undo whose reversal is held for approval leaves the original scan
 * "undo pending" until the reversal is decided: undone once it is booked,
 * undoable again once it is rejected.
 */
final class HeldUndoTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    // ---------- adjustments ----------

    public function test_a_held_adjustment_reversal_leaves_the_scan_undo_pending_and_a_second_undo_waits(): void
    {
        [$user, $session, $scanId] = $this->appliedAdjustment();

        $this->undo($user, $scanId)->assertOk()
            ->assertJsonPath('scan.outcome', 'held')
            ->assertJsonPath('scan.message', "Undo of scan #{$scanId} sent for approval.");

        $original = Scan::findOrFail($scanId);
        $this->assertNull($original->undone_at, 'a held reversal has not undone anything yet');
        $request = StockAdjustmentRequest::sole();
        // JSON columns do not keep key order on every database (MySQL sorts them).
        $this->assertEqualsCanonicalizing(['scan_id' => Scan::where('undo_of_id', $scanId)->sole()->id, 'type' => 'stock_adjustment_request', 'id' => $request->id], $original->undo_data['pending']);

        $entry = $this->historyEntry($user, $session, $scanId);
        $this->assertFalse($entry['undone']);
        $this->assertFalse($entry['undoable']);
        $this->assertTrue($entry['undo_pending']);

        $this->undo($user, $scanId)->assertStatus(422)
            ->assertJsonPath('scan.message', "The undo of scan #{$scanId} is waiting for approval.");

        $this->assertSame(1, StockAdjustmentRequest::count(), 'the waiting undo asks for nothing more');
        $this->assertSame(1, StockAdjustment::count());
        $this->assertSame(6, (int) $this->bolt->fresh()->stock);
    }

    public function test_an_approved_adjustment_reversal_marks_the_scan_undone(): void
    {
        [$user, $session, $scanId] = $this->appliedAdjustment();
        $this->undo($user, $scanId)->assertOk()->assertJsonPath('scan.outcome', 'held');

        $this->approve(ApprovalService::STOCK_ADJUSTMENT, StockAdjustmentRequest::sole()->id);
        $this->assertSame(10, (int) $this->bolt->fresh()->stock);

        $entry = $this->historyEntry($user, $session, $scanId);
        $this->assertTrue($entry['undone']);
        $this->assertFalse($entry['undoable']);
        $this->assertFalse($entry['undo_pending']);
        $this->assertNull(Scan::findOrFail($scanId)->undone_at, 'building the history writes nothing');

        $this->undo($this->admin, $scanId)->assertStatus(422)
            ->assertJsonPath('scan.message', 'This scan was already undone.');

        $original = Scan::findOrFail($scanId);
        $this->assertNotNull($original->undone_at);
        $this->assertSame($user->id, $original->undone_by, 'undone by whoever sent the undo');
        $this->assertArrayNotHasKey('pending', $original->undo_data);
        $this->assertSame(2, StockAdjustment::count(), 'nothing booked twice');
        $this->assertSame(10, (int) $this->bolt->fresh()->stock);
    }

    public function test_a_rejected_adjustment_reversal_makes_the_scan_undoable_again(): void
    {
        [$user, $session, $scanId] = $this->appliedAdjustment();
        $this->undo($user, $scanId)->assertOk()->assertJsonPath('scan.outcome', 'held');
        $first = StockAdjustmentRequest::sole();

        $this->reject(ApprovalService::STOCK_ADJUSTMENT, $first->id);

        $entry = $this->historyEntry($user, $session, $scanId);
        $this->assertFalse($entry['undone']);
        $this->assertTrue($entry['undoable']);
        $this->assertFalse($entry['undo_pending']);

        $this->undo($user, $scanId)->assertOk()->assertJsonPath('scan.outcome', 'held');

        $second = StockAdjustmentRequest::where('status', 'pending')->sole();
        $this->assertNotSame($first->id, $second->id);
        $original = Scan::findOrFail($scanId);
        $this->assertNull($original->undone_at);
        $this->assertSame('stock_adjustment_request', $original->undo_data['pending']['type']);
        $this->assertSame($second->id, $original->undo_data['pending']['id']);
        $this->assertTrue($this->historyEntry($user, $session, $scanId)['undo_pending']);
    }

    // ---------- moves ----------

    public function test_a_held_move_reversal_stays_pending_until_the_transfer_is_completed(): void
    {
        [$user, $session, $scanId] = $this->appliedMove();

        $this->undo($user, $scanId)->assertOk()->assertJsonPath('scan.outcome', 'held');
        $reverse = StockTransfer::where('approval_status', StockTransfer::APPROVAL_PENDING)->sole();

        $original = Scan::findOrFail($scanId);
        $this->assertNull($original->undone_at);
        $this->assertEqualsCanonicalizing(['type' => 'stock_transfer', 'id' => $reverse->id], array_intersect_key($original->undo_data['pending'], ['type' => 1, 'id' => 1]));
        $this->assertTrue($this->historyEntry($user, $session, $scanId)['undo_pending']);

        // Approval alone does not move the goods back.
        $this->approve(ApprovalService::STOCK_TRANSFER, $reverse->id);
        $entry = $this->historyEntry($user, $session, $scanId);
        $this->assertTrue($entry['undo_pending']);
        $this->assertFalse($entry['undone']);
        $this->assertFalse($entry['undoable']);
        $this->undo($user, $scanId)->assertStatus(422)
            ->assertJsonPath('scan.message', "The undo of scan #{$scanId} is waiting for approval.");

        app(StockTransferService::class)->complete($reverse->fresh(), $this->admin);
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));

        $entry = $this->historyEntry($user, $session, $scanId);
        $this->assertTrue($entry['undone']);
        $this->assertFalse($entry['undo_pending']);
        $this->assertFalse($entry['undoable']);

        $this->undo($user, $scanId)->assertStatus(422)
            ->assertJsonPath('scan.message', 'This scan was already undone.');
        $this->assertNotNull(Scan::findOrFail($scanId)->undone_at);
        $this->assertSame(2, StockTransfer::count(), 'no third transfer');
        $this->assertSame(10, $this->binQuantity($this->bolt, $this->binA));
    }

    public function test_a_rejected_move_reversal_makes_the_scan_undoable_again(): void
    {
        [$user, $session, $scanId] = $this->appliedMove();
        $this->undo($user, $scanId)->assertOk()->assertJsonPath('scan.outcome', 'held');
        $first = StockTransfer::where('approval_status', StockTransfer::APPROVAL_PENDING)->sole();

        $this->reject(ApprovalService::STOCK_TRANSFER, $first->id);
        $this->assertSame('cancelled', $first->fresh()->status);

        $entry = $this->historyEntry($user, $session, $scanId);
        $this->assertFalse($entry['undone']);
        $this->assertTrue($entry['undoable']);
        $this->assertFalse($entry['undo_pending']);

        $this->undo($user, $scanId)->assertOk()->assertJsonPath('scan.outcome', 'held');
        $second = StockTransfer::where('approval_status', StockTransfer::APPROVAL_PENDING)->sole();
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame($second->id, Scan::findOrFail($scanId)->undo_data['pending']['id']);
        $this->assertSame(7, $this->binQuantity($this->bolt, $this->binA), 'nothing moved back yet');
    }

    public function test_a_held_move_completed_since_whose_reversal_is_held_is_undo_pending(): void
    {
        $this->approvals(['stock_transfers_enabled' => true]);
        $user = $this->workerFor('move');
        $session = $this->sessionId($user, 'move');
        $scanId = (int) $this->scan($user, $session, [
            'product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'to_location_id' => $this->binB->id, 'quantity' => 2,
        ])->assertOk()->assertJsonPath('scan.outcome', 'held')->json('scan.id');

        $transfer = StockTransfer::sole();
        $this->approve(ApprovalService::STOCK_TRANSFER, $transfer->id);
        app(StockTransferService::class)->complete($transfer->fresh(), $this->admin);

        $this->undo($user, $scanId)->assertOk()->assertJsonPath('scan.outcome', 'held');

        $original = Scan::findOrFail($scanId);
        $this->assertNull($original->undone_at);
        $this->assertSame('stock_transfer', $original->undo_data['pending']['type']);
        $this->assertTrue($this->historyEntry($user, $session, $scanId)['undo_pending']);
    }

    // ---------- applied undo and history ----------

    public function test_an_applied_undo_still_marks_the_scan_undone_at_once(): void
    {
        $user = $this->workerFor('adjust');
        $session = $this->sessionId($user, 'adjust');
        $scanId = (int) $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => -4, 'type' => 'damage'])
            ->json('scan.id');

        $this->undo($user, $scanId)->assertOk()->assertJsonPath('scan.outcome', 'applied');

        $original = Scan::findOrFail($scanId);
        $this->assertNotNull($original->undone_at);
        $this->assertSame($user->id, $original->undone_by);
        $this->assertArrayNotHasKey('pending', $original->undo_data);

        $entry = $this->historyEntry($user, $session, $scanId);
        $this->assertTrue($entry['undone']);
        $this->assertFalse($entry['undo_pending']);
    }

    public function test_every_scan_in_the_history_says_whether_its_undo_is_pending(): void
    {
        [$user, $session, $scanId] = $this->appliedAdjustment();
        $this->undo($user, $scanId)->assertOk();

        $history = $this->state($user, $session)['history'];
        $this->assertCount(2, $history);
        foreach ($history as $entry) {
            $this->assertArrayHasKey('undo_pending', $entry);
            $this->assertIsBool($entry['undo_pending']);
        }

        $this->actingAs($user)
            ->get(route('scan.history'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Scanning/History')
                ->where('scans.1.id', $scanId)
                ->where('scans.1.undo_pending', true)
                ->where('scans.1.undone', false)
                ->where('scans.1.undoable', false)
                ->where('scans.0.undo_pending', false));

        $this->reject(ApprovalService::STOCK_ADJUSTMENT, StockAdjustmentRequest::sole()->id);

        $this->actingAs($user)
            ->get(route('scan.history'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('scans.1.undo_pending', false)
                ->where('scans.1.undoable', true));
    }

    // ---------- retries ----------

    public function test_a_retry_after_the_session_closes_gets_the_original_result(): void
    {
        $order = $this->order([[$this->bolt, 3]]);
        $user = $this->workerFor('pick');
        $session = $this->sessionId($user, 'pick', 'order', $order->id);

        $first = $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 3], 'pick-x')
            ->assertOk()->assertJsonPath('scan.outcome', 'recorded');
        $this->complete($user, $session)->assertOk()->assertJsonPath('session.status', 'completed');
        $units = (int) $this->state($user, $session)['session']['summary']['units'];

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 3], 'pick-x')
            ->assertOk()
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('scan.id', $first->json('scan.id'))
            ->assertJsonPath('scan.outcome', 'recorded');

        $this->assertSame(1, Scan::where('client_id', 'pick-x')->count());
        $this->assertSame($units, (int) $this->state($user, $session)['session']['summary']['units']);

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 1], 'pick-y')
            ->assertStatus(422)
            ->assertJsonPath('message', 'This session is closed. Start a new one.');
    }

    // ---------- helpers ----------

    /**
     * An adjustment booked at once, then an approval threshold that holds
     * its reversal.
     *
     * @return array{0: User, 1: int, 2: int}
     */
    private function appliedAdjustment(): array
    {
        $user = $this->workerFor('adjust');
        $session = $this->sessionId($user, 'adjust');
        $scanId = (int) $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => -4, 'type' => 'damage'])
            ->assertOk()->assertJsonPath('scan.outcome', 'applied')->json('scan.id');

        $this->approvals(['stock_adjustments_enabled' => true, 'stock_adjustments_quantity_threshold' => 3]);

        return [$user, $session, $scanId];
    }

    /**
     * A move completed at once, then transfer approval that holds its
     * reversal.
     *
     * @return array{0: User, 1: int, 2: int}
     */
    private function appliedMove(): array
    {
        $user = $this->workerFor('move');
        $session = $this->sessionId($user, 'move');
        $scanId = (int) $this->scan($user, $session, [
            'product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'to_location_id' => $this->binB->id, 'quantity' => 3,
        ])->assertOk()->assertJsonPath('scan.outcome', 'applied')->json('scan.id');

        $this->approvals(['stock_transfers_enabled' => true]);

        return [$user, $session, $scanId];
    }

    private function approve(string $type, int $id): void
    {
        $this->actingAs($this->admin);
        app(ApprovalService::class)->approve($this->admin, $type, $id);
        $this->app['auth']->forgetGuards();
    }

    private function reject(string $type, int $id): void
    {
        $this->actingAs($this->admin);
        app(ApprovalService::class)->reject($this->admin, $type, $id, 'Not now');
        $this->app['auth']->forgetGuards();
    }

    /**
     * @return array<string, mixed>
     */
    private function state(User $user, int $session): array
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->getJson("/scan/sessions/{$session}")->assertOk()->json();
    }

    /**
     * @return array<string, mixed>
     */
    private function historyEntry(User $user, int $session, int $scanId): array
    {
        $entry = collect($this->state($user, $session)['history'])->firstWhere('id', $scanId);
        $this->assertNotNull($entry, "scan #{$scanId} is in the session history");

        return $entry;
    }
}
