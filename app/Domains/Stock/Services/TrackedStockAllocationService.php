<?php

declare(strict_types=1);

namespace App\Domains\Stock\Services;

use App\Domains\Catalog\Models\Product;
use App\Domains\Manufacturing\Models\WorkOrderAllocation;
use App\Domains\Manufacturing\Models\WorkOrderItem;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Platform\Models\ActivityLog;
use App\Domains\Sales\Models\OrderItem;
use App\Domains\Sales\Models\OrderItemBatchAllocation;
use App\Domains\Stock\Enums\TrackingType;
use App\Domains\Stock\Exceptions\InsufficientStockException;
use App\Domains\Stock\Models\ProductBatch;
use App\Domains\Stock\Models\ProductSerial;
use App\Domains\Stock\Models\StockReservation;
use App\Models\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Allocates and releases tracked units (serials) as orders are fulfilled and
 * unwound, so the tracking records move with the goods instead of drifting.
 *
 * This is the first step toward the tracking records being the source of
 * truth for stock. It is deliberately best-effort during the transition: a
 * tracked product is only allocated when it actually has enough serials /
 * batch quantity, so order creation keeps working exactly as before for
 * products whose tracking records have not been populated yet. The #178
 * reconciliation surfaces any remaining drift.
 */
final class TrackedStockAllocationService
{
    /**
     * Allocate tracked units to a fulfilled order line, dispatching on the
     * product's tracking type: serials are marked sold and pinned to the line;
     * batches are consumed FEFO and recorded per batch. Skips (returns 0) any
     * product that is not tracked, or does not have at least $quantity
     * available.
     *
     * Runs inside the order transaction, which already holds a row lock on the
     * product; the tracking records are additionally locked here.
     *
     * Serials and batch units held by an active stock reservation are never
     * allocated. $consumedHolds are the reservation holds the order is
     * consuming (see OrderService::create()): their serials and batch units
     * are allocated first, so the hold's consumer gets exactly what it held.
     *
     * @param  Collection<int, StockReservation>|null  $consumedHolds
     * @return int the number of units allocated (0 when skipped)
     *
     * @api
     */
    public function allocateForOrderItem(Product $product, int $quantity, OrderItem $orderItem, ?Collection $consumedHolds = null): int
    {
        if ($quantity <= 0) {
            return 0;
        }

        $mine = ($consumedHolds ?? new Collection)->where('product_id', $product->id);

        return match ($this->trackingType($product)) {
            TrackingType::SERIAL => $this->allocateSerials(
                $product, $quantity, $orderItem,
                $mine->pluck('product_serial_id')->filter()->map(fn ($id) => (int) $id)->values()->all(),
            ),
            TrackingType::BATCH => $this->allocateBatches(
                $product, $quantity, $orderItem,
                $mine->whereNotNull('product_batch_id')->groupBy('product_batch_id')
                    ->map(fn ($holds) => (int) $holds->sum('quantity'))->all(),
            ),
            default => 0,
        };
    }

    /**
     * Release whatever tracked units this order line consumed — serials back to
     * available, batch quantities back to their batches. No-op when nothing was
     * allocated (untracked products and best-effort skips).
     *
     * $limit caps how many units are released: null releases everything the
     * line still holds (order cancel/delete/edit), while a partial return
     * passes the returned quantity so only those units come back and the rest
     * stay allocated to the still-open order.
     *
     * @return int the number of units released
     *
     * @api
     */
    public function releaseForOrderItem(OrderItem $orderItem, ?int $limit = null): int
    {
        return $this->releaseSerials($orderItem, $limit) + $this->releaseBatches($orderItem, $limit);
    }

    /**
     * What scanning $serial against an order line at pick would do, without
     * changing anything:
     *
     * - confirm: the serial is already sold and pinned to the line;
     * - assign: the serial is free and the line holds fewer serials than it
     *   fulfilled (less units a received return restocked), so the serial
     *   would be pinned as order creation does;
     * - swap: the serial is free, the line is full, and one of its pinned
     *   serials is not in $protectedSerialIds (serials other scans confirmed),
     *   so that one would go back to available and the scanned one take its
     *   place.
     *
     * Free means available, not held by an active stock reservation, of the
     * line's product, on the product's own line (never a variant or kit line,
     * which order creation never allocates tracked units to).
     *
     * @param  array<int, int>  $protectedSerialIds
     * @return 'confirm'|'swap'|'assign'
     *
     * @throws InvalidStateException with one error code per reason the serial is refused
     *
     * @api
     */
    public function serialScanOutcome(OrderItem $item, ProductSerial $serial, array $protectedSerialIds): string
    {
        return $this->planSerialScan($item, $serial, $protectedSerialIds, false)['outcome'];
    }

    /**
     * Apply serialScanOutcome(): pin the scanned serial to the line, swapping
     * out an unprotected one when the line is full, and record the change in
     * the activity log. A confirm changes nothing.
     *
     * The caller holds the transaction and the locks, in the order every
     * stock path takes them (order, product, then serials). The serial and
     * the line's pinned serials are re-read under lock here, so a change
     * since the caller loaded them is seen.
     *
     * $context adds properties to the activity entry, such as the scan
     * session that recorded the serial (scan_session_id, which the entry's
     * description then names too).
     *
     * @param  array<int, int>  $protectedSerialIds
     * @param  array<string, scalar|null>  $context
     * @return 'confirm'|'swap'|'assign'
     *
     * @throws InvalidStateException with one error code per reason the serial is refused
     *
     * @api
     */
    public function applyScannedSerial(OrderItem $item, ProductSerial $serial, array $protectedSerialIds, array $context = []): string
    {
        $locked = ProductSerial::withoutGlobalScopes()->whereKey($serial->getKey())->lockForUpdate()->first();
        if ($locked === null) {
            throw new InvalidStateException(__('Serial :serial is not available.', ['serial' => $serial->serial_number]), 'serial_unavailable');
        }
        $serial->setRawAttributes($locked->getAttributes(), true);

        ['outcome' => $outcome, 'product' => $product, 'out' => $out] = $this->planSerialScan($item, $serial, $protectedSerialIds, true);

        if ($outcome === 'confirm') {
            return $outcome;
        }

        if ($out !== null) {
            $out->status = ProductSerial::STATUS_AVAILABLE;
            $out->order_item_id = null;
            $out->save();
        }

        // order_item_id is not mass-assignable; set it directly.
        $serial->status = ProductSerial::STATUS_SOLD;
        $serial->order_item_id = $item->id;
        $serial->save();

        $order = $this->orderNumber($item);
        $where = isset($context['scan_session_id']) ? " in scan session #{$context['scan_session_id']}" : '';
        $this->logScan($item, $product, $outcome === 'swap' ? 'scanned_serial_swapped' : 'scanned_serial_assigned',
            $outcome === 'swap'
                ? "Order {$order}: scanned serial {$serial->serial_number} replaced {$out?->serial_number} of {$product->name}{$where}"
                : "Order {$order}: scanned serial {$serial->serial_number} of {$product->name} assigned{$where}",
            ['added' => $serial->serial_number, 'removed' => $out?->serial_number] + $context,
        );

        return $outcome;
    }

    /**
     * What scanning $quantity units of $batch against an order line at pick
     * would do, without changing anything:
     *
     * - confirm: the line already holds at least $quantity from the batch;
     * - assign: the missing units come from the batch's allocatable quantity
     *   and fill a line that holds fewer units than it fulfilled (less units
     *   a received return restocked);
     * - move: the line is full, so the same number of units goes back from
     *   its other batch allocations (latest expiry first, undated first, and
     *   never from a batch in $protectedBatchIds) to their batches.
     *
     * A line that is short by less than the missing units is filled first and
     * the rest moved ("move"). The line never holds more than it fulfilled,
     * less what received returns restocked.
     *
     * @param  array<int, int>  $protectedBatchIds  batches other scans confirmed on the line
     * @param  array<int, int>  $floors  batch id => units of it the line must keep (other scans confirmed them); a move takes back only what the line holds above the floor
     * @return 'confirm'|'move'|'assign'
     *
     * @throws InvalidStateException when the batch is expired, of another product, short, or the line has no room
     *
     * @api
     */
    public function batchScanOutcome(OrderItem $item, ProductBatch $batch, int $quantity, array $protectedBatchIds = [], array $floors = []): string
    {
        return $this->planBatchScan($item, $batch, $quantity, $protectedBatchIds, false, $floors)['outcome'];
    }

    /**
     * Apply batchScanOutcome(): take the missing units from the scanned batch,
     * give back what moves from the line's other batches, keep one allocation
     * row per batch, and record the change in the activity log. A confirm
     * changes nothing.
     *
     * The caller holds the transaction and the locks (order, product, then
     * batches); the batch and the line's allocations are re-read under lock.
     *
     * @param  array<int, int>  $protectedBatchIds  batches other scans confirmed on the line
     * @param  array<int, int>  $floors  batch id => units of it the line must keep (see batchScanOutcome)
     * @return 'confirm'|'move'|'assign'
     *
     * @throws InvalidStateException when the batch is expired, of another product, short, or the line has no room
     *
     * @api
     */
    public function applyScannedBatch(OrderItem $item, ProductBatch $batch, int $quantity, array $protectedBatchIds = [], array $floors = []): string
    {
        $locked = ProductBatch::withoutGlobalScopes()->whereKey($batch->getKey())->lockForUpdate()->first();
        if ($locked === null) {
            throw new InvalidStateException(
                __('Only :available units of batch :batch are available.', ['batch' => $batch->batch_number, 'available' => 0]),
                'batch_insufficient',
            );
        }
        $batch->setRawAttributes($locked->getAttributes(), true);

        $plan = $this->planBatchScan($item, $batch, $quantity, $protectedBatchIds, true, $floors);

        if ($plan['outcome'] === 'confirm') {
            return 'confirm';
        }

        $removed = [];
        foreach ($plan['takeBack'] as [$allocation, $other, $take]) {
            $other->increment('quantity', $take);

            if ($take >= (int) $allocation->quantity) {
                $allocation->delete();
            } else {
                $allocation->decrement('quantity', $take);
            }

            $removed[$other->batch_number] = $take;
        }

        $batch->decrement('quantity', $plan['missing']);

        if ($plan['existing'] !== null) {
            $plan['existing']->increment('quantity', $plan['missing']);
        } else {
            OrderItemBatchAllocation::create([
                'organization_id' => $plan['product']->organization_id,
                'order_item_id' => $item->id,
                'product_batch_id' => $batch->id,
                'quantity' => $plan['missing'],
            ]);
        }

        $product = $plan['product'];
        $order = $this->orderNumber($item);
        $this->logScan($item, $product, $plan['outcome'] === 'move' ? 'scanned_batch_moved' : 'scanned_batch_assigned',
            $plan['outcome'] === 'move'
                ? "Order {$order}: {$plan['missing']} of {$product->name} moved to scanned batch {$batch->batch_number}"
                : "Order {$order}: {$plan['missing']} of {$product->name} assigned from scanned batch {$batch->batch_number}",
            ['added' => [$batch->batch_number => $plan['missing']], 'removed' => $removed],
        );

        return $plan['outcome'];
    }

    /**
     * Mark the oldest available serials sold and pin them to the order line,
     * the $preferred ones (a consumed reservation's) first. Serials held by
     * an active reservation are skipped. Skips unless at least $quantity
     * serials are available.
     *
     * @param  array<int, int>  $preferred
     */
    private function allocateSerials(Product $product, int $quantity, OrderItem $orderItem, array $preferred = []): int
    {
        $held = app(StockReservationService::class)->heldSerialIds((int) $product->id);

        $query = ProductSerial::query()
            ->where('product_id', $product->id)
            ->where('status', ProductSerial::STATUS_AVAILABLE)
            ->when($held !== [], fn ($q) => $q->whereNotIn('id', $held));

        if ($preferred !== []) {
            $query->orderByRaw('case when id in ('.implode(',', array_fill(0, count($preferred), '?')).') then 0 else 1 end', $preferred);
        }

        $available = $query
            ->orderBy('id')
            ->lockForUpdate()
            ->limit($quantity)
            ->get();

        if ($available->count() < $quantity) {
            if ($this->strictMode()) {
                throw new InsufficientStockException(
                    "Not enough tracked serials for {$product->name}: {$available->count()} available, {$quantity} required."
                );
            }

            // Not fully tracked — leave the serials alone rather than
            // partially allocating or failing the order.
            return 0;
        }

        foreach ($available as $serial) {
            // order_item_id is not mass-assignable; set it directly.
            $serial->status = ProductSerial::STATUS_SOLD;
            $serial->order_item_id = $orderItem->id;
            $serial->save();
        }

        return $available->count();
    }

    private function releaseSerials(OrderItem $orderItem, ?int $limit = null): int
    {
        if ($limit !== null && $limit <= 0) {
            return 0;
        }

        $query = ProductSerial::query()
            ->where('order_item_id', $orderItem->id)
            ->where('status', ProductSerial::STATUS_SOLD)
            ->orderBy('id')
            ->lockForUpdate();

        if ($limit !== null) {
            $query->limit($limit);
        }

        $serials = $query->get();

        foreach ($serials as $serial) {
            $serial->status = ProductSerial::STATUS_AVAILABLE;
            $serial->order_item_id = null;
            $serial->save();
        }

        return $serials->count();
    }

    /**
     * Consume $quantity from the product's batches, first-expiry-first-out
     * (earliest expiry first, undated batches last), recording how much came
     * from each batch. Skips unless the batches together hold at least
     * $quantity, so an under-tracked product is left untouched.
     *
     * Units held by an active reservation are not allocatable. $preferred
     * (batch id => units of a consumed reservation) are drawn first.
     *
     * @param  array<int, int>  $preferred
     */
    private function allocateBatches(Product $product, int $quantity, OrderItem $orderItem, array $preferred = []): int
    {
        $batches = ProductBatch::query()
            ->where('product_id', $product->id)
            ->where('quantity', '>', 0)
            // expiry_date IS NULL sorts undated batches last; then soonest
            // expiry first, then oldest row.
            ->orderByRaw('expiry_date is null')
            ->orderBy('expiry_date')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $reserved = app(StockReservationService::class)->reservedByBatch((int) $product->id);

        // A plugin may hold units of a batch back from allocation (a
        // quarantined or recalled lot) through batch_allocatable_quantity;
        // held units neither count toward coverage nor get consumed. Units
        // reserved for someone else are held back the same way.
        $allocatable = [];
        foreach ($batches as $batch) {
            $allocatable[$batch->id] = max(0, $this->allocatableQuantity($batch, $product, $orderItem) - ($reserved[$batch->id] ?? 0));
        }

        // A consumed reservation's batches go first, then FEFO as usual.
        if ($preferred !== []) {
            $batches = $batches->sortBy(fn (ProductBatch $batch) => isset($preferred[$batch->id]) ? 0 : 1)->values();
        }

        $totalAvailable = array_sum($allocatable);

        if ($totalAvailable < $quantity) {
            if ($this->strictMode()) {
                throw new InsufficientStockException(
                    "Not enough tracked batch quantity for {$product->name}: {$totalAvailable} available, {$quantity} required."
                );
            }

            return 0;
        }

        $remaining = $quantity;

        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }

            $take = min($remaining, $allocatable[$batch->id]);

            if ($take <= 0) {
                continue;
            }

            $batch->decrement('quantity', $take);

            OrderItemBatchAllocation::create([
                'organization_id' => $product->organization_id,
                'order_item_id' => $orderItem->id,
                'product_batch_id' => $batch->id,
                'quantity' => $take,
            ]);

            $remaining -= $take;
        }

        return $quantity;
    }

    /**
     * How many of a batch's units FEFO may draw on: the batch quantity unless
     * a batch_allocatable_quantity filter holds some back. The answer is
     * clamped to 0..quantity; anything that is not a number is ignored.
     */
    private function allocatableQuantity(ProductBatch $batch, Product $product, OrderItem|WorkOrderItem $line): int
    {
        $quantity = (int) $batch->quantity;
        $answer = apply_filters('batch_allocatable_quantity', $quantity, $batch, $product, $line);

        if (! is_int($answer) && ! (is_string($answer) && is_numeric($answer)) && ! is_float($answer)) {
            return $quantity;
        }

        return max(0, min($quantity, (int) $answer));
    }

    /**
     * How many of a batch's units a work order line may draw on: what FEFO
     * allows, less the units active reservations hold.
     *
     * @return \Closure(ProductBatch): int
     */
    private function productionQuantity(Product $product, WorkOrderItem $line): \Closure
    {
        $reserved = app(StockReservationService::class)->reservedByBatch((int) $product->id);

        return fn (ProductBatch $batch): int => max(0, $this->allocatableQuantity($batch, $product, $line) - ($reserved[$batch->id] ?? 0));
    }

    private function releaseBatches(OrderItem $orderItem, ?int $limit = null): int
    {
        if ($limit !== null && $limit <= 0) {
            return 0;
        }

        $allocations = OrderItemBatchAllocation::query()
            ->where('order_item_id', $orderItem->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $released = 0;
        $remaining = $limit; // null = unlimited

        foreach ($allocations as $allocation) {
            if ($remaining !== null && $remaining <= 0) {
                break;
            }

            $restore = $remaining === null
                ? (int) $allocation->quantity
                : min($remaining, (int) $allocation->quantity);

            ProductBatch::query()
                ->whereKey($allocation->product_batch_id)
                ->increment('quantity', $restore);

            $released += $restore;

            if ($restore >= (int) $allocation->quantity) {
                $allocation->delete();
            } else {
                // Partial restore: the allocation keeps the still-consumed
                // remainder so a later cancel returns exactly the rest.
                $allocation->decrement('quantity', $restore);
            }

            if ($remaining !== null) {
                $remaining -= $restore;
            }
        }

        return $released;
    }

    /**
     * How many tracked units a work order may draw on: available serials for
     * a serial-tracked product, allocatable batch quantity for a batch-tracked
     * one, both less what active reservations hold. Null for a product that
     * is not tracked.
     */
    public function availableForProduction(Product $product, WorkOrderItem $line): ?int
    {
        return match ($this->trackingType($product)) {
            TrackingType::SERIAL => ProductSerial::withoutGlobalScopes()
                ->where('organization_id', $product->organization_id)
                ->where('product_id', $product->id)
                ->where('status', ProductSerial::STATUS_AVAILABLE)
                ->whereNotIn('id', app(StockReservationService::class)->heldSerialIds((int) $product->id))
                ->count(),
            TrackingType::BATCH => (int) ProductBatch::withoutGlobalScopes()
                ->where('organization_id', $product->organization_id)
                ->where('product_id', $product->id)
                ->where('quantity', '>', 0)
                ->get()
                ->sum($this->productionQuantity($product, $line)),
            default => null,
        };
    }

    /**
     * Consume tracked units for a work order component line and record each
     * serial / batch quantity against the line. Unlike order allocation this
     * is always strict: production must say which units it used, so a
     * tracked component that cannot be fully covered refuses the completion.
     *
     * $serialIds / $batches name the units the user chose; null picks them
     * the same way orders do (oldest serial first; batches first-expiry-first
     * with undated batches last). Serials and batch units held by an active
     * reservation are neither picked nor may be chosen.
     *
     * Runs inside the work order transaction, which already holds the product
     * row lock; the tracking rows are locked here in ascending id order.
     *
     * @param  list<int>|null  $serialIds
     * @param  list<array{product_batch_id:int, quantity:int}>|null  $batches
     *
     * @throws InsufficientStockException when the tracked units cannot cover $quantity
     * @throws InvalidStateException when a chosen serial or batch is not usable
     */
    public function consumeForProduction(Product $product, int $quantity, WorkOrderItem $line, ?array $serialIds = null, ?array $batches = null): void
    {
        if ($quantity <= 0) {
            return;
        }

        match ($this->trackingType($product)) {
            TrackingType::SERIAL => $this->consumeSerialsForProduction($product, $quantity, $line, $serialIds),
            TrackingType::BATCH => $this->consumeBatchesForProduction($product, $quantity, $line, $batches),
            default => null,
        };
    }

    /**
     * Return whatever a work order line consumed: serials back to available,
     * batch quantities back to their batches. The allocation rows are removed.
     *
     * @return int the number of units released
     */
    public function releaseForProduction(WorkOrderItem $line): int
    {
        $allocations = WorkOrderAllocation::withoutGlobalScopes()
            ->where('work_order_item_id', $line->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $released = 0;

        foreach ($allocations as $allocation) {
            if ($allocation->product_serial_id !== null) {
                ProductSerial::withoutGlobalScopes()
                    ->whereKey($allocation->product_serial_id)
                    ->where('status', ProductSerial::STATUS_CONSUMED)
                    ->update(['status' => ProductSerial::STATUS_AVAILABLE]);
            } elseif ($allocation->product_batch_id !== null) {
                ProductBatch::withoutGlobalScopes()
                    ->whereKey($allocation->product_batch_id)
                    ->increment('quantity', $allocation->quantity);
            }

            $released += $allocation->quantity;
            $allocation->delete();
        }

        return $released;
    }

    /**
     * @param  list<int>|null  $serialIds
     */
    private function consumeSerialsForProduction(Product $product, int $quantity, WorkOrderItem $line, ?array $serialIds): void
    {
        $held = app(StockReservationService::class)->heldSerialIds((int) $product->id);

        $query = ProductSerial::withoutGlobalScopes()
            ->where('organization_id', $product->organization_id)
            ->where('product_id', $product->id)
            ->orderBy('id')
            ->lockForUpdate();

        if ($serialIds === null) {
            $serials = $query->where('status', ProductSerial::STATUS_AVAILABLE)
                ->when($held !== [], fn ($q) => $q->whereNotIn('id', $held))
                ->limit($quantity)->get();

            if ($serials->count() < $quantity) {
                throw new InsufficientStockException(
                    "Not enough serials for {$product->name}: {$serials->count()} available, {$quantity} required."
                );
            }
        } else {
            $ids = array_map('intval', $serialIds);

            if (count($ids) !== count(array_unique($ids))) {
                throw new InvalidStateException("The same serial was chosen twice for {$product->name}.", 'invalid_serial');
            }

            if (count($ids) !== $quantity) {
                throw new InvalidStateException(
                    "{$product->name} needs exactly {$quantity} serials; ".count($ids).' were chosen.',
                    'serial_count_mismatch',
                );
            }

            $serials = $query->whereIn('id', $ids)->get();

            // A serial of another product or organization is reported exactly
            // like one that does not exist.
            if ($serials->count() !== count($ids)) {
                throw new InvalidStateException("A chosen serial was not found for {$product->name}.", 'invalid_serial');
            }

            $unavailable = $serials->first(fn (ProductSerial $serial) => $serial->status !== ProductSerial::STATUS_AVAILABLE
                || in_array((int) $serial->id, $held, true));
            if ($unavailable !== null) {
                throw new InvalidStateException("Serial {$unavailable->serial_number} is not available.", 'serial_unavailable');
            }
        }

        foreach ($serials as $serial) {
            $serial->status = ProductSerial::STATUS_CONSUMED;
            $serial->save();

            WorkOrderAllocation::create([
                'organization_id' => $product->organization_id,
                'work_order_id' => $line->work_order_id,
                'work_order_item_id' => $line->id,
                'product_id' => $product->id,
                'product_serial_id' => $serial->id,
                'quantity' => 1,
            ]);
        }
    }

    /**
     * @param  list<array{product_batch_id:int, quantity:int}>|null  $chosen
     */
    private function consumeBatchesForProduction(Product $product, int $quantity, WorkOrderItem $line, ?array $chosen): void
    {
        $query = ProductBatch::withoutGlobalScopes()
            ->where('organization_id', $product->organization_id)
            ->where('product_id', $product->id)
            ->lockForUpdate();

        $allocatable = $this->productionQuantity($product, $line);
        $plan = [];

        if ($chosen === null) {
            $batches = $query->where('quantity', '>', 0)
                // Undated batches last; then soonest expiry, then oldest row.
                ->orderByRaw('expiry_date is null')
                ->orderBy('expiry_date')
                ->orderBy('id')
                ->get();

            $remaining = $quantity;
            foreach ($batches as $batch) {
                if ($remaining <= 0) {
                    break;
                }
                $take = min($remaining, $allocatable($batch));
                if ($take > 0) {
                    $plan[] = [$batch, $take];
                    $remaining -= $take;
                }
            }

            if ($remaining > 0) {
                $available = $quantity - $remaining;
                throw new InsufficientStockException(
                    "Not enough batch quantity for {$product->name}: {$available} available, {$quantity} required."
                );
            }
        } else {
            $wanted = [];
            foreach ($chosen as $row) {
                $id = (int) $row['product_batch_id'];
                $wanted[$id] = ($wanted[$id] ?? 0) + (int) $row['quantity'];
            }

            if (array_sum($wanted) !== $quantity) {
                throw new InvalidStateException(
                    "{$product->name} needs exactly {$quantity} units from its batches; ".array_sum($wanted).' were chosen.',
                    'batch_quantity_mismatch',
                );
            }

            $batches = $query->whereIn('id', array_keys($wanted))->orderBy('id')->get();

            if ($batches->count() !== count($wanted)) {
                throw new InvalidStateException("A chosen batch was not found for {$product->name}.", 'invalid_batch');
            }

            foreach ($batches as $batch) {
                $take = $wanted[$batch->id];
                $available = $allocatable($batch);
                if ($take > $available) {
                    throw new InsufficientStockException(
                        "Batch {$batch->batch_number} has {$available} units available; {$take} were chosen."
                    );
                }
                $plan[] = [$batch, $take];
            }
        }

        foreach ($plan as [$batch, $take]) {
            $batch->decrement('quantity', $take);

            WorkOrderAllocation::create([
                'organization_id' => $product->organization_id,
                'work_order_id' => $line->work_order_id,
                'work_order_item_id' => $line->id,
                'product_id' => $product->id,
                'product_batch_id' => $batch->id,
                'quantity' => $take,
            ]);
        }
    }

    /**
     * The rules behind serialScanOutcome(). With $lock the line's pinned
     * serials are read under lock, for the caller that writes.
     *
     * @param  array<int, int>  $protectedSerialIds
     * @return array{outcome: 'confirm'|'swap'|'assign', product: Product|null, out: ProductSerial|null}
     */
    private function planSerialScan(OrderItem $item, ProductSerial $serial, array $protectedSerialIds, bool $lock): array
    {
        if ((int) $serial->order_item_id === (int) $item->id && $serial->status === ProductSerial::STATUS_SOLD) {
            return ['outcome' => 'confirm', 'product' => null, 'out' => null];
        }

        $label = ['serial' => $serial->serial_number];

        if ($item->product_id === null || (int) $serial->product_id !== (int) $item->product_id) {
            throw new InvalidStateException(__('Serial :serial belongs to another product.', $label), 'serial_wrong_product');
        }

        $product = $this->scanLineProduct($item, TrackingType::SERIAL, 'This order line does not record serials.');

        // Products are per organization, so the same product id already rules
        // out a serial of another organization; this keeps it explicit.
        if ((int) $serial->organization_id !== (int) $product->organization_id) {
            throw new InvalidStateException(__('Serial :serial belongs to another product.', $label), 'serial_wrong_product');
        }

        [$message, $code] = match ($serial->status) {
            // Held by a reservation, a serial keeps its available status; it
            // is excluded exactly as allocateSerials() excludes it.
            ProductSerial::STATUS_AVAILABLE => in_array((int) $serial->id, app(StockReservationService::class)->heldSerialIds((int) $product->id), true)
                ? ['Serial :serial is reserved.', 'serial_reserved']
                : [null, null],
            ProductSerial::STATUS_SOLD => ['Serial :serial has already been sold.', 'serial_sold'],
            ProductSerial::STATUS_RESERVED => ['Serial :serial is reserved.', 'serial_reserved'],
            ProductSerial::STATUS_DAMAGED => ['Serial :serial is damaged.', 'serial_damaged'],
            ProductSerial::STATUS_WRITTEN_OFF => ['Serial :serial was written off.', 'serial_written_off'],
            ProductSerial::STATUS_CONSUMED => ['Serial :serial was used up by a work order.', 'serial_consumed'],
            ProductSerial::STATUS_TRANSFERRED => ['Serial :serial was transferred to another organization.', 'serial_transferred'],
            default => ['Serial :serial is not available.', 'serial_unavailable'],
        };

        if ($message !== null) {
            throw new InvalidStateException(__($message, $label), $code);
        }

        $pinned = ProductSerial::withoutGlobalScopes()
            ->where('organization_id', $product->organization_id)
            ->where('order_item_id', $item->id)
            ->where('status', ProductSerial::STATUS_SOLD)
            ->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->get();

        // A short line (best-effort skip, backorder filled later) is filled
        // first, as order creation would have filled it.
        if ($pinned->count() < $this->scanCapacity($item, $product)) {
            return ['outcome' => 'assign', 'product' => $product, 'out' => null];
        }

        $protected = array_map('intval', $protectedSerialIds);
        $out = $pinned->first(fn (ProductSerial $pin) => ! in_array((int) $pin->id, $protected, true));

        if ($out === null) {
            throw new InvalidStateException(__('Every serial on this line has already been scanned.'), 'line_full');
        }

        return ['outcome' => 'swap', 'product' => $product, 'out' => $out];
    }

    /**
     * The rules behind batchScanOutcome(). With $lock the line's allocations
     * and the batches they draw on are read under lock.
     *
     * @param  array<int, int>  $protectedBatchIds
     * @param  array<int, int>  $floors  batch id => units the line must keep of it
     * @return array{outcome: 'confirm'|'move'|'assign', product: Product|null, missing: int, existing: OrderItemBatchAllocation|null, takeBack: list<array{0: OrderItemBatchAllocation, 1: ProductBatch, 2: int}>}
     */
    private function planBatchScan(OrderItem $item, ProductBatch $batch, int $quantity, array $protectedBatchIds, bool $lock, array $floors = []): array
    {
        if ($quantity < 1) {
            throw new InvalidStateException(__('The quantity must be at least 1.'), 'invalid_quantity');
        }

        $label = ['batch' => $batch->batch_number];

        if ($item->product_id === null || (int) $batch->product_id !== (int) $item->product_id) {
            throw new InvalidStateException(__('Batch :batch belongs to another product.', $label), 'batch_wrong_product');
        }

        $product = $this->scanLineProduct($item, TrackingType::BATCH, 'This order line does not record batches.');

        if ((int) $batch->organization_id !== (int) $product->organization_id) {
            throw new InvalidStateException(__('Batch :batch belongs to another product.', $label), 'batch_wrong_product');
        }

        $allocations = OrderItemBatchAllocation::withoutGlobalScopes()
            ->where('organization_id', $product->organization_id)
            ->where('order_item_id', $item->id)
            ->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->get();

        $existing = $allocations->first(fn (OrderItemBatchAllocation $row) => (int) $row->product_batch_id === (int) $batch->id);
        $onLine = (int) $allocations->where('product_batch_id', $batch->id)->sum('quantity');

        if ($onLine >= $quantity) {
            return ['outcome' => 'confirm', 'product' => $product, 'missing' => 0, 'existing' => $existing, 'takeBack' => []];
        }

        if ($batch->isExpired()) {
            throw new InvalidStateException(__('Batch :batch has expired.', $label), 'batch_expired');
        }

        $missing = $quantity - $onLine;
        // What FEFO could draw on (batch_allocatable_quantity), less the units
        // active reservations hold: the same rule as allocateBatches().
        $reserved = app(StockReservationService::class)->reservedByBatch((int) $product->id);
        $allocatable = max(0, $this->allocatableQuantity($batch, $product, $item) - ($reserved[$batch->id] ?? 0));

        if ($missing > $allocatable) {
            throw new InvalidStateException(
                __('Only :available units of batch :batch are available.', $label + ['available' => $allocatable]),
                'batch_insufficient',
            );
        }

        // Fill a short line first; only the rest moves from other batches.
        $room = max(0, $this->scanCapacity($item, $product) - (int) $allocations->sum('quantity'));
        $remaining = $missing - min($missing, $room);

        $protected = array_map('intval', $protectedBatchIds);
        $others = $allocations->filter(fn (OrderItemBatchAllocation $row) => (int) $row->product_batch_id !== (int) $batch->id
            && ! in_array((int) $row->product_batch_id, $protected, true));

        $batches = $others->isEmpty() ? new Collection : ProductBatch::withoutGlobalScopes()
            ->where('organization_id', $product->organization_id)
            ->whereIn('id', $others->pluck('product_batch_id')->all())
            ->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->get()
            ->keyBy('id');

        // Latest expiry gives back first: the reverse of FEFO, so undated
        // batches (drawn last) come first, then the latest date, newest row.
        $others = $others
            ->filter(fn (OrderItemBatchAllocation $row) => $batches->has($row->product_batch_id))
            ->sort(function (OrderItemBatchAllocation $a, OrderItemBatchAllocation $b) use ($batches): int {
                $x = $batches[$a->product_batch_id]->expiry_date?->toDateString();
                $y = $batches[$b->product_batch_id]->expiry_date?->toDateString();

                return [$x === null ? 0 : 1, $y ?? '', (int) $b->product_batch_id, (int) $b->id]
                    <=> [$y === null ? 0 : 1, $x ?? '', (int) $a->product_batch_id, (int) $a->id];
            });

        // What each batch may give up: everything it holds on the line, less
        // its floor (units other scans confirmed). No floors: all of it.
        $spare = [];
        foreach ($others as $row) {
            $id = (int) $row->product_batch_id;
            $spare[$id] = ($spare[$id] ?? 0) + (int) $row->quantity;
        }
        foreach ($spare as $id => $held) {
            $spare[$id] = max(0, $held - (int) ($floors[$id] ?? 0));
        }

        $takeBack = [];
        foreach ($others as $row) {
            if ($remaining <= 0) {
                break;
            }
            $id = (int) $row->product_batch_id;
            $take = min($remaining, (int) $row->quantity, $spare[$id]);
            if ($take > 0) {
                $takeBack[] = [$row, $batches[$row->product_batch_id], $take];
                $remaining -= $take;
                $spare[$id] -= $take;
            }
        }

        if ($remaining > 0) {
            throw new InvalidStateException(__('This order line has no room for :qty more units.', ['qty' => $missing]), 'line_full');
        }

        return [
            'outcome' => $takeBack === [] ? 'assign' : 'move',
            'product' => $product,
            'missing' => $missing,
            'existing' => $existing,
            'takeBack' => $takeBack,
        ];
    }

    /**
     * The product of a line that tracked units may be scanned onto: the
     * product's own line, tracked as $type. Variant and kit lines never hold
     * tracked allocations (order creation skips them), so they are refused.
     */
    private function scanLineProduct(OrderItem $item, TrackingType $type, string $message): Product
    {
        $product = $item->product_variant_id === null && $item->product_id !== null
            ? Product::withoutGlobalScope(OrganizationScope::class)->find($item->product_id)
            : null;

        if ($product === null || $product->isKit() || $this->trackingType($product) !== $type
            || $item->kitComponents()->withoutGlobalScopes()->exists()) {
            throw new InvalidStateException(__($message), 'line_not_tracked');
        }

        return $product;
    }

    /**
     * How many tracked units a line may hold when a scan assigns one: the
     * units it fulfilled, less those a received return restocked. Receiving
     * such a return released that many serials or batch units from the line
     * (ReturnOrderService::receive), and the customer no longer holds them,
     * so they never reopen room on the line. A return that was not restocked
     * left its units with the customer (or written off) and counts nothing.
     *
     * Read through the query builder, as the return tables belong to Sales.
     */
    private function scanCapacity(OrderItem $item, Product $product): int
    {
        $restocked = (int) DB::table('return_order_items')
            ->join('return_orders', 'return_orders.id', '=', 'return_order_items.return_order_id')
            ->where('return_orders.organization_id', $product->organization_id)
            ->where('return_orders.order_id', $item->order_id)
            ->whereIn('return_orders.status', ['received', 'completed'])
            ->where('return_order_items.order_item_id', $item->id)
            ->where('return_order_items.restock', true)
            ->sum('return_order_items.quantity');

        return max(0, (int) $item->quantity_fulfilled - $restocked);
    }

    private function orderNumber(OrderItem $item): string
    {
        return (string) ($item->order()->withoutGlobalScopes()->value('order_number') ?? "#{$item->order_id}");
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function logScan(OrderItem $item, Product $product, string $action, string $description, array $changes): void
    {
        ActivityLog::create([
            'organization_id' => $product->organization_id,
            'user_id' => auth()->id(),
            'subject_type' => $item->getMorphClass(),
            'subject_id' => $item->getKey(),
            'action' => $action,
            'description' => $description,
            'properties' => ['order_id' => $item->order_id, 'product_id' => $product->id] + $changes,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);
    }

    /**
     * When strict mode is on, tracked records are authoritative: an order for
     * a tracked product must be fully covered by serials/batches or it is
     * rejected. Off (default) is best-effort — under-populated products are
     * left untouched.
     */
    private function strictMode(): bool
    {
        return (bool) config('inventory.strict_tracked_stock', false);
    }

    private function trackingType(Product $product): ?TrackingType
    {
        $type = $product->tracking_type;

        if ($type instanceof TrackingType) {
            return $type;
        }

        return $type === null ? null : TrackingType::tryFrom((string) $type);
    }
}
