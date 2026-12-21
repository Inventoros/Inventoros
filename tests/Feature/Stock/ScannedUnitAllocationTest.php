<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Platform\Models\ActivityLog;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Models\OrderItem;
use App\Domains\Sales\Models\OrderItemBatchAllocation;
use App\Domains\Sales\Models\ReturnOrder;
use App\Domains\Sales\Models\ReturnOrderItem;
use App\Domains\Sales\Services\OrderService;
use App\Domains\Sales\Services\ReturnOrderService;
use App\Domains\Stock\Models\ProductBatch;
use App\Domains\Stock\Models\ProductSerial;
use App\Domains\Stock\Services\StockReservationService;
use App\Domains\Stock\Services\TrackedStockAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The rules for a serial or batch scanned against an order line at pick:
 * confirm what core allocated, swap or move to the scanned unit, or assign it
 * fresh to a line that is short, and refuse anything that is not free.
 */
final class ScannedUnitAllocationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private int $sku = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();

        $this->org = Organization::create([
            'name' => 'Scan Org', 'email' => 'scan@org.test', 'currency' => 'USD', 'timezone' => 'UTC',
        ]);
        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@scan.test', 'password' => bcrypt('x'),
            'organization_id' => $this->org->id, 'role' => 'admin',
        ]);
        $this->actingAs($this->admin);
    }

    // Serials

    public function test_pinned_serial_is_confirmed(): void
    {
        [$product, $serials] = $this->serialProduct(4);
        $item = $this->line($product, 2);

        $this->assertSame('confirm', $this->service()->serialScanOutcome($item, $serials[0]->fresh(), []));
        $this->assertSame('confirm', $this->service()->applyScannedSerial($item, $serials[0]->fresh(), []));

        $this->assertSame([$serials[0]->id, $serials[1]->id], $this->pinned($item));
        $this->assertSame(0, ActivityLog::where('action', 'like', 'scanned_%')->count());
    }

    public function test_free_serial_swaps_out_unprotected_pinned_serial(): void
    {
        [$product, $serials] = $this->serialProduct(4);
        $item = $this->line($product, 2);

        $outcome = $this->service()->applyScannedSerial($item, $serials[2]->fresh(), [$serials[0]->id]);

        $this->assertSame('swap', $outcome);
        $old = $serials[1]->fresh();
        $this->assertSame(ProductSerial::STATUS_AVAILABLE, $old->status);
        $this->assertNull($old->order_item_id);
        $new = $serials[2]->fresh();
        $this->assertSame(ProductSerial::STATUS_SOLD, $new->status);
        $this->assertSame($item->id, (int) $new->order_item_id);
        $this->assertSame([$serials[0]->id, $serials[2]->id], $this->pinned($item));

        $log = ActivityLog::where('action', 'scanned_serial_swapped')->sole();
        $this->assertSame($item->id, (int) $log->subject_id);
        $this->assertSame('SN-2', $log->properties['removed']);
        $this->assertSame('SN-3', $log->properties['added']);
    }

    public function test_protected_serial_is_never_swapped_out(): void
    {
        [$product, $serials] = $this->serialProduct(4);
        $item = $this->line($product, 2);
        $protected = [$serials[0]->id, $serials[1]->id];

        $this->assertRefused('line_full', fn () => $this->service()->applyScannedSerial($item, $serials[2]->fresh(), $protected));

        $this->assertSame([$serials[0]->id, $serials[1]->id], $this->pinned($item));
        $this->assertSame(ProductSerial::STATUS_AVAILABLE, $serials[2]->fresh()->status);
    }

    public function test_free_serial_is_assigned_to_short_line(): void
    {
        // Stock 5 but a single serial on record: order creation's best-effort
        // allocation skips the line of 2, which holds no serial at all.
        [$product, $serials] = $this->serialProduct(1, stock: 5);
        $item = $this->line($product, 2);
        $this->assertSame([], $this->pinned($item));
        $serials[] = ProductSerial::create([
            'organization_id' => $this->org->id, 'product_id' => $product->id,
            'serial_number' => 'SN-2', 'status' => ProductSerial::STATUS_AVAILABLE,
        ]);

        $this->assertSame('assign', $this->service()->applyScannedSerial($item, $serials[0]->fresh(), []));
        // A short line is filled before anything is swapped out, even when
        // its pinned serial is not protected.
        $this->assertSame('assign', $this->service()->applyScannedSerial($item, $serials[1]->fresh(), []));

        $this->assertSame([$serials[0]->id, $serials[1]->id], $this->pinned($item));
        $this->assertSame(ProductSerial::STATUS_SOLD, $serials[1]->fresh()->status);
        $this->assertSame(2, ActivityLog::where('action', 'scanned_serial_assigned')->count());
    }

    public function test_reserved_serial_is_refused(): void
    {
        [$product, $serials] = $this->serialProduct(4);
        $item = $this->line($product, 2);
        // Held by a stock reservation, its status is still "available".
        app(StockReservationService::class)->reserve($product, null, 1, 'rental', 'B-1', serial: $serials[2]->fresh());
        $this->assertSame(ProductSerial::STATUS_AVAILABLE, $serials[2]->fresh()->status);

        $this->assertRefused('serial_reserved', fn () => $this->service()->serialScanOutcome($item, $serials[2]->fresh(), []));
        $this->assertRefused('serial_reserved', fn () => $this->service()->applyScannedSerial($item, $serials[2]->fresh(), []));

        $this->assertSame([$serials[0]->id, $serials[1]->id], $this->pinned($item));
        $this->assertNull($serials[2]->fresh()->order_item_id);
    }

    public function test_serial_with_reserved_status_is_refused(): void
    {
        [$product, $serials] = $this->serialProduct(3);
        $item = $this->line($product, 1);
        $serials[2]->update(['status' => ProductSerial::STATUS_RESERVED]);

        $this->assertRefused('serial_reserved', fn () => $this->service()->applyScannedSerial($item, $serials[2]->fresh(), []));
    }

    public function test_serial_sold_to_other_order_is_refused(): void
    {
        [$product, $serials] = $this->serialProduct(4);
        $item = $this->line($product, 2);
        $other = $this->line($product, 2);
        $this->assertSame([$serials[2]->id, $serials[3]->id], $this->pinned($other));

        $this->assertRefused('serial_sold', fn () => $this->service()->applyScannedSerial($item, $serials[2]->fresh(), []));

        $this->assertSame([$serials[0]->id, $serials[1]->id], $this->pinned($item));
        $this->assertSame([$serials[2]->id, $serials[3]->id], $this->pinned($other));
    }

    public function test_damaged_serial_is_refused(): void
    {
        [$product, $serials] = $this->serialProduct(4);
        $item = $this->line($product, 2);
        $serials[2]->update(['status' => ProductSerial::STATUS_DAMAGED]);

        $this->assertRefused('serial_damaged', fn () => $this->service()->applyScannedSerial($item, $serials[2]->fresh(), []));
        $this->assertSame(ProductSerial::STATUS_DAMAGED, $serials[2]->fresh()->status);
    }

    public function test_written_off_consumed_and_transferred_serials_are_refused(): void
    {
        [$product, $serials] = $this->serialProduct(5);
        $item = $this->line($product, 1);

        foreach ([
            'serial_written_off' => ProductSerial::STATUS_WRITTEN_OFF,
            'serial_consumed' => ProductSerial::STATUS_CONSUMED,
            'serial_transferred' => ProductSerial::STATUS_TRANSFERRED,
        ] as $code => $status) {
            $serial = $serials[4];
            $serial->status = $status;
            $serial->save();
            $this->assertRefused($code, fn () => $this->service()->serialScanOutcome($item, $serial->fresh(), []));
        }
    }

    public function test_wrong_product_serial_is_refused(): void
    {
        [$product] = $this->serialProduct(2);
        [, $others] = $this->serialProduct(2, 'OTH');
        $item = $this->line($product, 1);

        $this->assertRefused('serial_wrong_product', fn () => $this->service()->applyScannedSerial($item, $others[0]->fresh(), []));
        $this->assertSame(ProductSerial::STATUS_AVAILABLE, $others[0]->fresh()->status);
    }

    public function test_variant_line_takes_no_serials(): void
    {
        [$product, $serials] = $this->serialProduct(3);
        $item = $this->line($product, 1);
        $variant = ProductVariant::create([
            'product_id' => $product->id, 'organization_id' => $this->org->id, 'sku' => 'VAR-1',
            'option_values' => ['Size' => 'L'], 'stock' => 5, 'min_stock' => 0, 'is_active' => true, 'position' => 0,
        ]);
        $item->forceFill(['product_variant_id' => $variant->id])->save();

        $this->assertRefused('line_not_tracked', fn () => $this->service()->applyScannedSerial($item->fresh(), $serials[2]->fresh(), []));
    }

    public function test_outcome_methods_write_nothing(): void
    {
        [$product, $serials] = $this->serialProduct(4);
        $item = $this->line($product, 2);
        $short = $this->line($product, 1);
        $this->service()->releaseForOrderItem($short);

        $batched = $this->batchProduct();
        $early = $this->batch($batched, 'EARLY', 4, now()->addMonth());
        $late = $this->batch($batched, 'LATE', 4, now()->addMonths(6));
        $batchLine = $this->line($batched, 3);
        $unallocated = $this->line($batched, 1, allocate: false);

        $before = $this->snapshot();

        $this->assertSame('swap', $this->service()->serialScanOutcome($item, $serials[3]->fresh(), []));
        $this->assertSame('assign', $this->service()->serialScanOutcome($short, $serials[3]->fresh(), []));
        $this->assertSame('move', $this->service()->batchScanOutcome($batchLine, $late->fresh(), 2));
        $this->assertSame('assign', $this->service()->batchScanOutcome($unallocated, $early->fresh(), 1));

        $this->assertSame($before, $this->snapshot());
    }

    // Batches

    public function test_batch_already_allocated_is_confirmed(): void
    {
        $product = $this->batchProduct();
        $early = $this->batch($product, 'EARLY', 4, now()->addMonth());
        $this->batch($product, 'LATE', 4, now()->addMonths(6));
        $item = $this->line($product, 3);
        $before = $this->snapshot();

        $this->assertSame('confirm', $this->service()->batchScanOutcome($item, $early->fresh(), 3));
        $this->assertSame('confirm', $this->service()->applyScannedBatch($item, $early->fresh(), 2));

        $this->assertSame($before, $this->snapshot());
    }

    public function test_batch_move_takes_back_latest_expiry_first_and_keeps_totals(): void
    {
        $product = $this->batchProduct();
        $early = $this->batch($product, 'EARLY', 4, now()->addMonth());
        $mid = $this->batch($product, 'MID', 4, now()->addMonths(3));
        $item = $this->line($product, 6);
        $this->assertSame([$early->id => 4, $mid->id => 2], $this->allocations($item));
        $scanned = $this->batch($product, 'NEW', 5, now()->addYear());
        $batchTotal = (int) ProductBatch::where('product_id', $product->id)->sum('quantity');

        $this->assertSame('move', $this->service()->applyScannedBatch($item, $scanned->fresh(), 3));

        // MID expires later than EARLY, so its 2 go back first, then 1 of EARLY.
        $this->assertSame([$early->id => 3, $scanned->id => 3], $this->allocations($item));
        $this->assertSame(1, (int) $early->fresh()->quantity);
        $this->assertSame(4, (int) $mid->fresh()->quantity);
        $this->assertSame(2, (int) $scanned->fresh()->quantity);
        // The line still holds exactly its quantity, and no unit was created
        // or lost across the batches.
        $this->assertSame(6, array_sum($this->allocations($item)));
        $this->assertSame($batchTotal, (int) ProductBatch::where('product_id', $product->id)->sum('quantity'));

        $log = ActivityLog::where('action', 'scanned_batch_moved')->sole();
        $this->assertSame($item->id, (int) $log->subject_id);
        $this->assertEquals(['NEW' => 3], $log->properties['added']);
        $this->assertEquals(['MID' => 2, 'EARLY' => 1], $log->properties['removed']);
    }

    public function test_batch_move_tops_up_an_existing_allocation_of_the_scanned_batch(): void
    {
        $product = $this->batchProduct();
        $early = $this->batch($product, 'EARLY', 4, now()->addMonth());
        $mid = $this->batch($product, 'MID', 4, now()->addMonths(3));
        $item = $this->line($product, 6);

        // The line holds 4 of EARLY and 2 of MID; the picker took 3 of MID.
        $this->assertSame('move', $this->service()->applyScannedBatch($item, $mid->fresh(), 3));

        $this->assertSame([$early->id => 3, $mid->id => 3], $this->allocations($item));
        $this->assertSame(1, OrderItemBatchAllocation::where('order_item_id', $item->id)->where('product_batch_id', $mid->id)->count());
        $this->assertSame(1, (int) $early->fresh()->quantity);
        $this->assertSame(1, (int) $mid->fresh()->quantity);
    }

    public function test_batch_move_never_takes_back_a_protected_batch(): void
    {
        $product = $this->batchProduct();
        $early = $this->batch($product, 'EARLY', 4, now()->addMonth());
        $mid = $this->batch($product, 'MID', 4, now()->addMonths(3));
        $item = $this->line($product, 6);
        $scanned = $this->batch($product, 'NEW', 5, now()->addYear());

        // MID was confirmed by another scan, so only EARLY can give units back.
        $this->assertSame('move', $this->service()->applyScannedBatch($item, $scanned->fresh(), 3, [$mid->id]));
        $this->assertSame([$early->id => 1, $mid->id => 2, $scanned->id => 3], $this->allocations($item));

        $this->assertRefused('line_full', fn () => $this->service()->applyScannedBatch($item, $this->batch($product, 'MORE', 9, now()->addYear())->fresh(), 2, [$mid->id, $scanned->id]));
    }

    public function test_batch_move_never_takes_a_batch_below_its_floor(): void
    {
        $product = $this->batchProduct();
        $early = $this->batch($product, 'EARLY', 4, now()->addMonth());
        $mid = $this->batch($product, 'MID', 4, now()->addMonths(3));
        $item = $this->line($product, 6);
        $scanned = $this->batch($product, 'NEW', 5, now()->addYear());
        $this->assertSame([$early->id => 4, $mid->id => 2], $this->allocations($item));

        // Other scans confirmed MID 2 and EARLY 3: only one EARLY unit is spare.
        $floors = [$mid->id => 2, $early->id => 3];
        $this->assertRefused('line_full', fn () => $this->service()->batchScanOutcome($item, $scanned->fresh(), 2, [], $floors));
        $this->assertRefused('line_full', fn () => $this->service()->applyScannedBatch($item, $scanned->fresh(), 2, [], $floors));
        $this->assertSame([$early->id => 4, $mid->id => 2], $this->allocations($item));

        $this->assertSame('move', $this->service()->batchScanOutcome($item, $scanned->fresh(), 1, [], $floors));
        $this->assertSame('move', $this->service()->applyScannedBatch($item, $scanned->fresh(), 1, [], $floors));
        $this->assertSame([$early->id => 3, $mid->id => 2, $scanned->id => 1], $this->allocations($item));
    }

    public function test_batch_move_across_several_batches_is_one_call_and_one_log_entry(): void
    {
        $product = $this->batchProduct();
        $early = $this->batch($product, 'EARLY', 4, now()->addMonth());
        $mid = $this->batch($product, 'MID', 4, now()->addMonths(3));
        $item = $this->line($product, 6);
        $scanned = $this->batch($product, 'NEW', 5, now()->addYear());
        $total = (int) ProductBatch::sum('quantity') + (int) OrderItemBatchAllocation::sum('quantity');

        // MID gives back its one spare unit (latest expiry first), EARLY the rest.
        $this->assertSame('move', $this->service()->applyScannedBatch($item, $scanned->fresh(), 4, [], [$mid->id => 1]));

        $this->assertSame([$early->id => 1, $mid->id => 1, $scanned->id => 4], $this->allocations($item));
        $this->assertSame($total, (int) ProductBatch::sum('quantity') + (int) OrderItemBatchAllocation::sum('quantity'));
        $log = ActivityLog::where('action', 'scanned_batch_moved')->sole();
        $this->assertEquals(['MID' => 1, 'EARLY' => 3], $log->properties['removed']);
    }

    public function test_batch_assign_consumes_batch_quantity_for_unallocated_line(): void
    {
        $product = $this->batchProduct();
        $item = $this->line($product, 3, allocate: false);
        $this->assertSame([], $this->allocations($item));
        $scanned = $this->batch($product, 'NEW', 5, now()->addYear());

        $this->assertSame('assign', $this->service()->applyScannedBatch($item, $scanned->fresh(), 3));

        $this->assertSame([$scanned->id => 3], $this->allocations($item));
        $this->assertSame(2, (int) $scanned->fresh()->quantity);
        $this->assertSame(1, ActivityLog::where('action', 'scanned_batch_assigned')->count());

        // The line is now full: more of the batch would overfill it.
        $this->assertRefused('line_full', fn () => $this->service()->applyScannedBatch($item, $scanned->fresh(), 4));
        $this->assertSame([$scanned->id => 3], $this->allocations($item));
    }

    public function test_expired_batch_is_refused(): void
    {
        $product = $this->batchProduct();
        $early = $this->batch($product, 'EARLY', 4, now()->addMonth());
        $item = $this->line($product, 2);
        $expired = $this->batch($product, 'OLD', 5, now()->subDay());
        $before = $this->snapshot();

        $this->assertRefused('batch_expired', fn () => $this->service()->applyScannedBatch($item, $expired->fresh(), 2));

        $this->assertSame($before, $this->snapshot());
        $this->assertSame([$early->id => 2], $this->allocations($item));
    }

    public function test_batch_without_enough_quantity_is_refused(): void
    {
        $product = $this->batchProduct();
        $this->batch($product, 'EARLY', 4, now()->addMonth());
        $item = $this->line($product, 3);
        $small = $this->batch($product, 'SMALL', 1, now()->addYear());
        $before = $this->snapshot();

        $this->assertRefused('batch_insufficient', fn () => $this->service()->applyScannedBatch($item, $small->fresh(), 3));

        $this->assertSame($before, $this->snapshot());
    }

    public function test_reserved_batch_units_are_not_allocatable(): void
    {
        $product = $this->batchProduct();
        $this->batch($product, 'EARLY', 4, now()->addMonth());
        $item = $this->line($product, 2);
        $scanned = $this->batch($product, 'NEW', 3, now()->addYear());
        app(StockReservationService::class)->reserve($product, null, 2, 'rental', 'B-2', batch: $scanned->fresh());

        $this->assertRefused('batch_insufficient', fn () => $this->service()->applyScannedBatch($item, $scanned->fresh(), 2));
        $this->assertSame('move', $this->service()->applyScannedBatch($item, $scanned->fresh(), 1));
    }

    public function test_wrong_product_batch_is_refused(): void
    {
        $product = $this->batchProduct();
        $this->batch($product, 'EARLY', 4, now()->addMonth());
        $item = $this->line($product, 2);
        $other = $this->batch($this->batchProduct(), 'ELSE', 5, now()->addYear());

        $this->assertRefused('batch_wrong_product', fn () => $this->service()->applyScannedBatch($item, $other->fresh(), 1));
    }

    public function test_restocked_return_does_not_reopen_capacity(): void
    {
        // Serial line of 4, delivered; 1 unit comes back and is restocked,
        // which releases SN-1. The customer still holds 3, so the line has no
        // room: a free scanned serial swaps, or is refused, never assigned.
        [$product, $serials] = $this->serialProduct(6);
        $item = $this->line($product, 4, status: 'delivered');
        $this->receiveRestockedReturn($item, 1);
        $this->assertSame([$serials[1]->id, $serials[2]->id, $serials[3]->id], $this->pinned($item));

        $this->assertSame('swap', $this->service()->serialScanOutcome($item, $serials[4]->fresh(), [$serials[2]->id]));
        $this->assertSame('swap', $this->service()->applyScannedSerial($item, $serials[4]->fresh(), [$serials[2]->id]));
        $this->assertSame([$serials[2]->id, $serials[3]->id, $serials[4]->id], $this->pinned($item));
        $this->assertSame(ProductSerial::STATUS_AVAILABLE, $serials[1]->fresh()->status);

        $protected = [$serials[2]->id, $serials[3]->id, $serials[4]->id];
        $this->assertRefused('line_full', fn () => $this->service()->applyScannedSerial($item, $serials[5]->fresh(), $protected));
        $this->assertSame(3, count($this->pinned($item)));
        $this->assertSame(0, ActivityLog::where('action', 'scanned_serial_assigned')->count());

        // Batch line of 4 from EARLY, delivered; 1 unit is returned and
        // restocked, so the line holds 3 and may hold no more.
        $batched = $this->batchProduct();
        $early = $this->batch($batched, 'EARLY', 10, now()->addMonth());
        $batchLine = $this->line($batched, 4, status: 'delivered');
        $this->receiveRestockedReturn($batchLine, 1);
        $this->assertSame([$early->id => 3], $this->allocations($batchLine));
        $scanned = $this->batch($batched, 'NEW', 5, now()->addYear());

        $this->assertSame('move', $this->service()->applyScannedBatch($batchLine, $scanned->fresh(), 1));
        $this->assertSame([$early->id => 2, $scanned->id => 1], $this->allocations($batchLine));

        $this->assertRefused('line_full', fn () => $this->service()->applyScannedBatch($batchLine, $scanned->fresh(), 2, [$early->id]));
        $this->assertSame(3, array_sum($this->allocations($batchLine)));
        $this->assertSame(0, ActivityLog::where('action', 'scanned_batch_assigned')->count());
    }

    public function test_serial_or_batch_deleted_before_the_lock_is_refused(): void
    {
        [$product, $serials] = $this->serialProduct(3);
        $item = $this->line($product, 1);
        $serial = $serials[2]->fresh();
        ProductSerial::whereKey($serial->id)->delete();

        $this->assertRefused('serial_unavailable', fn () => $this->service()->applyScannedSerial($item, $serial, []));
        $this->assertSame([$serials[0]->id], $this->pinned($item));

        $batched = $this->batchProduct();
        $early = $this->batch($batched, 'EARLY', 4, now()->addMonth());
        $batchLine = $this->line($batched, 2);
        $gone = $this->batch($batched, 'GONE', 5, now()->addYear())->fresh();
        ProductBatch::whereKey($gone->id)->delete();

        $this->assertRefused('batch_insufficient', fn () => $this->service()->applyScannedBatch($batchLine, $gone, 1));
        $this->assertSame([$early->id => 2], $this->allocations($batchLine));
        $this->assertSame(0, OrderItemBatchAllocation::where('product_batch_id', $gone->id)->count());
    }

    // Helpers

    private function service(): TrackedStockAllocationService
    {
        return app(TrackedStockAllocationService::class);
    }

    /**
     * @return array{0: Product, 1: list<ProductSerial>}
     */
    private function serialProduct(int $serials, string $prefix = 'SN', ?int $stock = null): array
    {
        $product = $this->product('serial', $stock ?? $serials);
        $rows = [];
        for ($i = 1; $i <= $serials; $i++) {
            $rows[] = ProductSerial::create([
                'organization_id' => $this->org->id, 'product_id' => $product->id,
                'serial_number' => "{$prefix}-{$i}", 'status' => ProductSerial::STATUS_AVAILABLE,
            ]);
        }

        return [$product, $rows];
    }

    private function batchProduct(): Product
    {
        return $this->product('batch', 40);
    }

    private function product(string $tracking, int $stock): Product
    {
        $this->sku++;

        return Product::create([
            'organization_id' => $this->org->id, 'sku' => "TRK-{$this->sku}", 'name' => "Tracked {$this->sku}",
            'price' => 10, 'currency' => 'USD', 'stock' => $stock, 'min_stock' => 0,
            'tracking_type' => $tracking, 'is_active' => true,
        ]);
    }

    private function batch(Product $product, string $number, int $quantity, \DateTimeInterface $expiry): ProductBatch
    {
        return ProductBatch::create([
            'organization_id' => $this->org->id, 'product_id' => $product->id,
            'batch_number' => $number, 'quantity' => $quantity, 'expiry_date' => $expiry->format('Y-m-d'),
        ]);
    }

    /**
     * One order line for $product. With $allocate false the line is created
     * while the product has no tracked stock, so nothing is allocated to it.
     */
    private function line(Product $product, int $quantity, bool $allocate = true, string $status = 'pending'): OrderItem
    {
        $order = app(OrderService::class)->create([
            'customer_name' => 'Acme', 'status' => $status, 'order_date' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => $quantity, 'unit_price' => 10.00]],
        ], $this->admin);

        $item = $order->items()->sole();

        if (! $allocate) {
            $this->service()->releaseForOrderItem($item);
        }

        return $item->fresh();
    }

    /**
     * Receive a restocking return of $quantity units of the line, as the
     * returns screen does: stock comes back and the units are released.
     */
    private function receiveRestockedReturn(OrderItem $item, int $quantity): void
    {
        $return = ReturnOrder::create([
            'organization_id' => $this->org->id, 'order_id' => $item->order_id,
            'return_number' => ReturnOrder::generateReturnNumber($this->org->id),
            'type' => 'return', 'status' => 'approved', 'reason' => 'Changed mind', 'refund_amount' => 0,
        ]);
        ReturnOrderItem::create([
            'return_order_id' => $return->id, 'order_item_id' => $item->id, 'product_id' => $item->product_id,
            'quantity' => $quantity, 'condition' => 'new', 'restock' => true,
        ]);

        app(ReturnOrderService::class)->receive($return, $this->admin);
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
     * @return array<int, int> batch id => quantity
     */
    private function allocations(OrderItem $item): array
    {
        return OrderItemBatchAllocation::where('order_item_id', $item->id)->orderBy('product_batch_id')->get()
            ->mapWithKeys(fn ($a) => [(int) $a->product_batch_id => (int) $a->quantity])->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        return [
            'serials' => ProductSerial::orderBy('id')->get(['id', 'status', 'order_item_id'])->toArray(),
            'batches' => ProductBatch::orderBy('id')->get(['id', 'quantity'])->toArray(),
            'allocations' => OrderItemBatchAllocation::orderBy('id')->get(['id', 'order_item_id', 'product_batch_id', 'quantity'])->toArray(),
            'logs' => ActivityLog::where('action', 'like', 'scanned_%')->count(),
        ];
    }

    private function assertRefused(string $code, \Closure $call): void
    {
        try {
            $call();
            $this->fail("Expected the scan to be refused with {$code}.");
        } catch (InvalidStateException $e) {
            $this->assertSame($code, $e->errorCode, $e->getMessage());
            $this->assertNotSame('', $e->getMessage());
        }
    }
}
