<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Stock\Models\StockTransfer;
use App\Domains\Stock\Services\StockTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

/**
 * Station moves held before the upgrade are booked on approval too; transfers
 * from the transfer screen, and held moves already decided, are left alone.
 */
final class HeldMoveBackfillTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    private const MIGRATION = 'migrations/2026_12_28_000002_book_held_station_moves_on_approval.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->approvals(['stock_transfers_enabled' => true]);
    }

    public function test_held_station_moves_are_marked_to_complete_on_approval(): void
    {
        $user = $this->workerFor('move');
        $session = $this->sessionId($user, 'move');
        foreach ([2, 3] as $quantity) {
            $this->scan($user, $session, [
                'product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'to_location_id' => $this->binB->id, 'quantity' => $quantity,
            ])->assertOk()->assertJsonPath('scan.outcome', 'held');
        }
        [$held, $rejected] = StockTransfer::orderBy('id')->get()->all();
        // As a move held before the upgrade, and one decided since.
        DB::table('stock_transfers')->update(['complete_on_approval' => false]);
        DB::table('stock_transfers')->where('id', $rejected->id)->update(['approval_status' => 'rejected', 'status' => 'cancelled']);

        $screen = app(StockTransferService::class)->create($this->organization->id, $this->admin, [
            'from_location_id' => $this->binA->id,
            'to_location_id' => $this->binB->id,
            'items' => [['product_id' => $this->bolt->id, 'quantity' => 1]],
        ]);
        $this->assertSame(StockTransfer::APPROVAL_PENDING, $screen->approval_status);

        (require database_path(self::MIGRATION))->up();

        $this->assertTrue($held->fresh()->complete_on_approval);
        $this->assertFalse($rejected->fresh()->complete_on_approval);
        $this->assertFalse($screen->fresh()->complete_on_approval);
    }
}
