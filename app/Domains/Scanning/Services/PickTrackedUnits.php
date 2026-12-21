<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Services;

use App\Domains\Catalog\Models\Product;
use App\Domains\Fulfillment\Enums\ShipmentStatus;
use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Models\OrderItem;
use App\Domains\Sales\Models\OrderItemBatchAllocation;
use App\Domains\Scanning\Exceptions\StationRefusal;
use App\Domains\Scanning\Models\ScanSession;
use App\Domains\Scanning\Models\ScanSessionLine;
use App\Domains\Scanning\Models\ScanSessionUnit;
use App\Domains\Stock\Enums\TrackingType;
use App\Domains\Stock\Models\ProductBatch;
use App\Domains\Stock\Models\ProductSerial;
use App\Domains\Stock\Services\ProductLocationStockService;
use App\Domains\Stock\Services\TrackedStockAllocationService;
use App\Domains\Stock\Services\WarehouseAccessService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Serials and batches scanned at the station's pick and verify.
 *
 * At pick, a scanned unit is checked and recorded on the session only (a
 * scan_session_units row); core changes nothing. When the pick is handed
 * off, every unit is checked again under locks and written to the order
 * line through TrackedStockAllocationService: confirmed when core already
 * assigned it, otherwise swapped, moved or freshly assigned.
 *
 * - A serial-tracked line needs a serial scan; a batch-tracked line a batch
 *   scan. Variant and kit lines never hold tracked units in core, so pick
 *   records nothing for them, as before.
 * - Units of open pick sessions, and of completed ones whose shipment is not
 *   cancelled, are "claimed" for the order: a claimed serial cannot be
 *   picked again, and claimed units are never swapped or moved out.
 * - Picking a unit other than the assigned one (swap, move, assign) needs
 *   edit_products and the warehouse rule OrderService applies to tracked
 *   stock. Swaps and moves are refused on a line part of which was shipped
 *   by a shipment the station did not create: core cannot tell which units
 *   left in it.
 *
 * Lock order (as OrderService): the order row, then products, then serials
 * and batches. The caller holds the order lock.
 */
final class PickTrackedUnits
{
    /** @var array<int, string|null> */
    private array $tracking = [];

    public function __construct(
        private readonly TrackedStockAllocationService $allocation,
        private readonly WarehouseAccessService $warehouseAccess,
        private readonly ProductLocationStockService $locationStock,
    ) {}

    // ==================== SCAN TIME ====================

    /**
     * What pick records for an order line: 'serial', 'batch', or null for an
     * untracked line (including variant and kit lines).
     */
    public function tracking(OrderItem $item): ?string
    {
        if (array_key_exists($item->id, $this->tracking)) {
            return $this->tracking[$item->id];
        }

        $product = $item->product_variant_id === null && $item->product_id !== null
            ? Product::withoutGlobalScopes()->whereNull('deleted_at')->find($item->product_id)
            : null;

        $type = $product?->tracking_type;
        $type = $type instanceof TrackingType ? $type : ($type === null ? null : TrackingType::tryFrom((string) $type));

        $tracking = null;
        if ($product !== null && in_array($type, [TrackingType::SERIAL, TrackingType::BATCH], true)
            && ! $product->isKit() && ! $item->kitComponents()->withoutGlobalScopes()->exists()) {
            $tracking = $type->value;
        }

        return $this->tracking[$item->id] = $tracking;
    }

    /**
     * The serial or batch a scan names, of the scanned product.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: ProductSerial|null, 1: ProductBatch|null}
     */
    public function scannedUnit(User $user, Product $product, array $input): array
    {
        $serial = null;
        $batch = null;

        if (! empty($input['serial_id'])) {
            $serial = ProductSerial::withoutGlobalScopes()
                ->where('organization_id', $user->organization_id)
                ->where('product_id', $product->id)
                ->find((int) $input['serial_id'])
                ?? throw StationRefusal::because('That serial or batch was not found.');
        }

        if (! empty($input['batch_id'])) {
            $batch = ProductBatch::withoutGlobalScopes()
                ->where('organization_id', $user->organization_id)
                ->where('product_id', $product->id)
                ->find((int) $input['batch_id'])
                ?? throw StationRefusal::because('That serial or batch was not found.');
        }

        return [$serial, $batch];
    }

    /**
     * Check a serial scanned at pick and choose the order line it goes on:
     * the line core pinned it to if that one has room, else the first line
     * with room. Changes nothing.
     *
     * @param  Collection<int, OrderItem>  $items  lines of the product with room left
     *
     * @throws StationRefusal|InvalidStateException
     */
    public function checkSerial(User $user, ScanSession $session, Order $order, Collection $items, ProductSerial $serial): OrderItem
    {
        $claims = $this->claims($order);
        $this->assertSerialUnclaimed($claims, $session, $order, $serial);

        $ordered = $items->sortBy(fn (OrderItem $item) => (int) $item->id === (int) $serial->order_item_id ? 0 : 1)->values();

        $error = null;
        foreach ($ordered as $item) {
            try {
                $outcome = $this->allocation->serialScanOutcome($item, $serial, $this->claimedSerialIds($claims, $item));
            } catch (InvalidStateException $e) {
                $error ??= $e;

                continue;
            }

            if ($outcome !== 'confirm') {
                $this->authorizeChange($user, $item, $outcome, $claims);
            }

            return $item;
        }

        throw $error ?? StationRefusal::because('That serial or batch was not found.');
    }

    /**
     * Check $quantity units of a batch scanned onto an order line at pick.
     * Changes nothing.
     *
     * @throws StationRefusal|InvalidStateException
     */
    public function checkBatch(User $user, Order $order, OrderItem $item, ProductBatch $batch, int $quantity): void
    {
        $claims = $this->claims($order);
        $floors = $this->batchFloors($claims, $item);
        $floors[$batch->id] = ($floors[$batch->id] ?? 0) + $quantity;

        $outcome = $this->allocation->batchScanOutcome($item, $batch, $floors[$batch->id], $this->protectedBatchIds($item, $floors, (int) $batch->id));

        if ($outcome !== 'confirm') {
            $this->authorizeChange($user, $item, $outcome, $claims);
        }
    }

    /**
     * Whether a unit already scanned in a verify session is allocated to the
     * order. A serial must be pinned to one of its lines, a batch allocated
     * to one; units shipped separately are therefore never mismatches.
     */
    public function allocatedToOrder(int $orderId, ?ProductSerial $serial, ?ProductBatch $batch): bool
    {
        $itemIds = OrderItem::where('order_id', $orderId)->pluck('id')->all();

        if ($serial !== null) {
            return in_array((int) $serial->order_item_id, array_map('intval', $itemIds), true);
        }

        if ($batch !== null) {
            return OrderItemBatchAllocation::withoutGlobalScopes()
                ->whereIn('order_item_id', $itemIds)
                ->where('product_batch_id', $batch->id)
                ->exists();
        }

        return true;
    }

    /**
     * Record a scanned serial or batch on a session line.
     */
    public function record(ScanSessionLine $line, ?ProductSerial $serial, ?ProductBatch $batch, int $quantity): ScanSessionUnit
    {
        return ScanSessionUnit::create([
            'organization_id' => $line->organization_id,
            'scan_session_line_id' => $line->id,
            'product_serial_id' => $serial?->id,
            'product_batch_id' => $batch?->id,
            'quantity' => $serial !== null ? 1 : $quantity,
        ]);
    }

    /**
     * Whether a serial was already scanned in this session.
     */
    public function scannedInSession(ScanSession $session, ProductSerial $serial): bool
    {
        return ScanSessionUnit::query()
            ->join('scan_session_lines', 'scan_session_lines.id', '=', 'scan_session_units.scan_session_line_id')
            ->where('scan_session_lines.scan_session_id', $session->id)
            ->where('scan_session_units.product_serial_id', $serial->id)
            ->exists();
    }

    // ==================== COMPLETION ====================

    /**
     * Write a pick session's units to the order lines, inside the completion
     * transaction and with the order row already locked. Every unit is
     * checked again; if any is refused, nothing is written (the caller's
     * transaction rolls back) and the refusal lists the units to rescan.
     *
     * @throws StationRefusal
     */
    public function complete(User $user, ScanSession $session, Order $order): void
    {
        $units = ScanSessionUnit::query()
            ->join('scan_session_lines', 'scan_session_lines.id', '=', 'scan_session_units.scan_session_line_id')
            ->where('scan_session_lines.scan_session_id', $session->id)
            ->where('scan_session_units.organization_id', $order->organization_id)
            ->orderBy('scan_session_units.id')
            ->get(['scan_session_units.*', 'scan_session_lines.source_id as item_id', 'scan_session_lines.label as line_label']);

        if ($units->isEmpty()) {
            return;
        }

        $items = OrderItem::where('order_id', $order->id)
            ->whereIn('id', $units->pluck('item_id')->filter()->unique()->all())
            ->get()
            ->keyBy('id');

        // Lock order: products, then serials and batches (the order row is
        // already locked by the caller).
        Product::withoutGlobalScopes()
            ->whereIn('id', $items->pluck('product_id')->filter()->unique()->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $serials = ProductSerial::withoutGlobalScopes()
            ->where('organization_id', $order->organization_id)
            ->whereIn('id', $units->pluck('product_serial_id')->filter()->unique()->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
        $batches = ProductBatch::withoutGlobalScopes()
            ->where('organization_id', $order->organization_id)
            ->whereIn('id', $units->pluck('product_batch_id')->filter()->unique()->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $claims = $this->claims($order);
        $failures = [];

        foreach ($units->whereNotNull('product_serial_id') as $unit) {
            $item = $items->get($unit->item_id);
            $serial = $serials->get($unit->product_serial_id);

            // A line that no longer records serials takes nothing.
            if ($item === null || $this->tracking($item) !== TrackingType::SERIAL->value) {
                continue;
            }

            try {
                if ($serial === null) {
                    throw StationRefusal::because('That serial or batch was not found.');
                }

                $this->assertSerialUnclaimed($claims, $session, $order, $serial, atCompletion: true);
                $protected = $this->claimedSerialIds($claims, $item);
                $outcome = $this->allocation->serialScanOutcome($item, $serial, $protected);

                if ($outcome !== 'confirm') {
                    $this->authorizeChange($user, $item, $outcome, $claims);
                }

                $this->allocation->applyScannedSerial($item, $serial, $protected);
            } catch (StationRefusal|InvalidStateException $e) {
                $failures[] = $this->failure($serial?->serial_number ?? '#'.$unit->product_serial_id, $unit->line_label, $e);
            }
        }

        $groups = $units->whereNotNull('product_batch_id')->groupBy(fn ($unit) => $unit->item_id.':'.$unit->product_batch_id);
        foreach ($groups as $group) {
            $unit = $group->first();
            $item = $items->get($unit->item_id);
            $batch = $batches->get($unit->product_batch_id);

            if ($item === null || $this->tracking($item) !== TrackingType::BATCH->value) {
                continue;
            }

            try {
                if ($batch === null) {
                    throw StationRefusal::because('That serial or batch was not found.');
                }

                $floors = $this->batchFloors($claims, $item);
                $target = $floors[$batch->id] ?? (int) $group->sum('quantity');
                $outcome = $this->allocation->batchScanOutcome($item, $batch, $target, $this->protectedBatchIds($item, $floors, (int) $batch->id));

                if ($outcome !== 'confirm') {
                    $this->authorizeChange($user, $item, $outcome, $claims);
                }

                $this->applyBatch($item, $batch, $target, $floors);
            } catch (StationRefusal|InvalidStateException $e) {
                $failures[] = $this->failure($batch?->batch_number ?? '#'.$unit->product_batch_id, $unit->line_label, $e);
            }
        }

        if ($failures !== []) {
            throw StationRefusal::rescan($failures);
        }
    }

    // ==================== RESULTS AND DISPLAY ====================

    /**
     * Units a verification scanned that are not allocated to the order.
     *
     * @return list<array{type: string, code: string, label: string|null, quantity: int}>
     */
    public function mismatchedUnits(ScanSession $session): array
    {
        $orderId = $this->orderIdFor($session);
        if ($orderId === null) {
            return [];
        }

        $mismatched = [];
        foreach ($this->sessionUnits($session) as $unit) {
            $serial = $unit->product_serial_id ? ProductSerial::withoutGlobalScopes()->find($unit->product_serial_id) : null;
            $batch = $unit->product_batch_id ? ProductBatch::withoutGlobalScopes()->find($unit->product_batch_id) : null;

            if ($serial === null && $batch === null) {
                continue;
            }

            if (! $this->allocatedToOrder($orderId, $serial, $batch)) {
                $mismatched[] = [
                    'type' => $serial !== null ? 'serial' : 'batch',
                    'code' => (string) ($serial?->serial_number ?? $batch?->batch_number),
                    'label' => $unit->line_label,
                    'quantity' => (int) $unit->quantity,
                ];
            }
        }

        return $mismatched;
    }

    /**
     * Per session line: what pick records for it, and the units scanned on
     * it (batches summed).
     *
     * @return array<int, array{tracking: string|null, units: list<array<string, mixed>>}>
     */
    public function lineDetails(ScanSession $session): array
    {
        $details = [];

        if ($session->workflow === 'pick') {
            $lines = ScanSessionLine::where('scan_session_id', $session->id)->whereNotNull('source_id')->get();
            $items = OrderItem::where('order_id', (int) $session->reference_id)
                ->whereIn('id', $lines->pluck('source_id')->all())
                ->get()
                ->keyBy('id');

            foreach ($lines as $line) {
                $item = $items->get($line->source_id);
                $details[$line->id] = ['tracking' => $item ? $this->tracking($item) : null, 'units' => []];
            }
        }

        $units = $this->sessionUnits($session);
        $serials = ProductSerial::withoutGlobalScopes()
            ->whereIn('id', $units->pluck('product_serial_id')->filter()->unique()->all())
            ->pluck('serial_number', 'id');
        $batches = ProductBatch::withoutGlobalScopes()
            ->whereIn('id', $units->pluck('product_batch_id')->filter()->unique()->all())
            ->pluck('batch_number', 'id');

        foreach ($units->groupBy('scan_session_line_id') as $lineId => $rows) {
            $list = [];
            foreach ($rows as $unit) {
                if ($unit->product_serial_id) {
                    $list[] = ['serial' => (string) ($serials[$unit->product_serial_id] ?? ''), 'quantity' => 1];
                } elseif ($unit->product_batch_id) {
                    $key = 'batch:'.$unit->product_batch_id;
                    $list[$key] ??= ['batch' => (string) ($batches[$unit->product_batch_id] ?? ''), 'quantity' => 0];
                    $list[$key]['quantity'] += (int) $unit->quantity;
                }
            }

            $details[(int) $lineId] = ['tracking' => $details[(int) $lineId]['tracking'] ?? null, 'units' => array_values($list)];
        }

        return $details;
    }

    /**
     * The order a pick or verify session works on.
     */
    public function orderIdFor(ScanSession $session): ?int
    {
        return match ($session->reference_type) {
            'order' => $session->reference_id,
            'shipment' => ($id = Shipment::withoutGlobalScopes()
                ->where('organization_id', $session->organization_id)
                ->whereKey($session->reference_id)
                ->value('order_id')) === null ? null : (int) $id,
            default => null,
        };
    }

    /**
     * The products on a session's order, which narrow batch number lookups
     * (a batch number may be shared by several products).
     *
     * @return list<int>|null
     */
    public function productIdsFor(ScanSession $session): ?array
    {
        if (! in_array($session->workflow, ['pick', 'verify'], true)) {
            return null;
        }

        $orderId = $this->orderIdFor($session);
        if ($orderId === null) {
            return null;
        }

        return OrderItem::where('order_id', $orderId)
            ->whereNotNull('product_id')
            ->pluck('product_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    // ==================== HELPERS ====================

    /**
     * Units of this order's pick sessions that count as picked: open
     * sessions, and completed ones whose shipment is not cancelled.
     *
     * @return Collection<int, object>
     */
    private function claims(Order $order): Collection
    {
        return DB::table('scan_session_units')
            ->join('scan_session_lines', 'scan_session_lines.id', '=', 'scan_session_units.scan_session_line_id')
            ->join('scan_sessions', 'scan_sessions.id', '=', 'scan_session_lines.scan_session_id')
            ->leftJoin('shipments', 'shipments.id', '=', 'scan_sessions.shipment_id')
            ->where('scan_sessions.organization_id', $order->organization_id)
            ->where('scan_sessions.workflow', 'pick')
            ->where('scan_sessions.reference_type', 'order')
            ->where('scan_sessions.reference_id', $order->id)
            ->where(fn ($q) => $q->where('scan_sessions.status', ScanSession::OPEN)
                ->orWhere(fn ($q) => $q->where('scan_sessions.status', ScanSession::COMPLETED)
                    ->where('shipments.status', '!=', ShipmentStatus::CANCELLED->value)))
            ->get([
                'scan_sessions.id as session_id',
                'scan_sessions.status as status',
                'scan_session_lines.source_id as item_id',
                'scan_session_units.product_serial_id as serial_id',
                'scan_session_units.product_batch_id as batch_id',
                'scan_session_units.quantity as quantity',
            ]);
    }

    /**
     * @param  Collection<int, object>  $claims
     *
     * @throws StationRefusal
     */
    private function assertSerialUnclaimed(Collection $claims, ScanSession $session, Order $order, ProductSerial $serial, bool $atCompletion = false): void
    {
        foreach ($claims as $claim) {
            if ((int) $claim->serial_id !== (int) $serial->id) {
                continue;
            }

            if ((int) $claim->session_id === (int) $session->id) {
                if (! $atCompletion) {
                    throw StationRefusal::because('Serial :serial was already scanned in this session.', ['serial' => $serial->serial_number]);
                }

                continue;
            }

            // Two open sessions can only both hold a serial through a race
            // past the scan-time check; the first to complete keeps it.
            if ($atCompletion && $claim->status !== ScanSession::COMPLETED) {
                continue;
            }

            throw StationRefusal::because('Serial :serial is already picked in another session for :order.', [
                'serial' => $serial->serial_number,
                'order' => $order->order_number,
            ]);
        }
    }

    /**
     * Serials claimed on a line: they are never swapped out.
     *
     * @param  Collection<int, object>  $claims
     * @return list<int>
     */
    private function claimedSerialIds(Collection $claims, OrderItem $item): array
    {
        return $claims
            ->filter(fn ($c) => (int) $c->item_id === (int) $item->id && $c->serial_id !== null)
            ->map(fn ($c) => (int) $c->serial_id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Units claimed on a line per batch: the line must keep at least this
     * many of each.
     *
     * @param  Collection<int, object>  $claims
     * @return array<int, int> batch id => units
     */
    private function batchFloors(Collection $claims, OrderItem $item): array
    {
        $floors = [];
        foreach ($claims as $claim) {
            if ((int) $claim->item_id === (int) $item->id && $claim->batch_id !== null) {
                $floors[(int) $claim->batch_id] = ($floors[(int) $claim->batch_id] ?? 0) + (int) $claim->quantity;
            }
        }

        return $floors;
    }

    /**
     * Batches a move may not take from: those the line holds no more of than
     * was claimed. A batch holding more than its claims may give up the
     * surplus, which applyBatch() never exceeds.
     *
     * @param  array<int, int>  $floors
     * @return list<int>
     */
    private function protectedBatchIds(OrderItem $item, array $floors, int $scannedBatchId): array
    {
        $protected = [];
        foreach ($this->allocations($item) as $batchId => $held) {
            if ($batchId !== $scannedBatchId && $held <= ($floors[$batchId] ?? 0)) {
                $protected[] = $batchId;
            }
        }

        return $protected;
    }

    /**
     * @return array<int, int> batch id => units the line holds
     */
    private function allocations(OrderItem $item): array
    {
        $held = [];
        foreach (OrderItemBatchAllocation::withoutGlobalScopes()->where('order_item_id', $item->id)->get() as $row) {
            $held[(int) $row->product_batch_id] = ($held[(int) $row->product_batch_id] ?? 0) + (int) $row->quantity;
        }

        return $held;
    }

    /**
     * Make the line hold $target units of $batch without taking any other
     * batch below its claimed floor.
     *
     * TrackedStockAllocationService protects whole batches. Each step here
     * takes no more than the smallest surplus among the batches it may take
     * from, so whichever one it draws on, no claimed unit is given back.
     *
     * @param  array<int, int>  $floors
     */
    private function applyBatch(OrderItem $item, ProductBatch $batch, int $target, array $floors): void
    {
        for ($step = 0; $step < 1000; $step++) {
            $held = $this->allocations($item);
            $have = $held[$batch->id] ?? 0;

            if ($have >= $target) {
                return;
            }

            $needed = $target - $have;
            $protected = [];
            $surplus = [];
            foreach ($held as $batchId => $quantity) {
                if ($batchId === (int) $batch->id) {
                    continue;
                }

                $floor = $floors[$batchId] ?? 0;
                if ($quantity <= $floor) {
                    $protected[] = $batchId;
                } else {
                    $surplus[] = $quantity - $floor;
                }
            }

            $take = $surplus === [] ? $needed : min($needed, min($surplus));
            $this->allocation->applyScannedBatch($item, $batch, $have + $take, $protected);
        }
    }

    /**
     * Swapping, moving or freshly assigning a unit changes serial and batch
     * records: it needs edit_products, the warehouse rule OrderService
     * applies to tracked stock, and (for a swap or move) a line no shipment
     * outside the station has shipped part of.
     *
     * @param  Collection<int, object>  $claims
     *
     * @throws StationRefusal
     */
    private function authorizeChange(User $user, OrderItem $item, string $outcome, Collection $claims): void
    {
        $product = Product::withoutGlobalScopes()->find($item->product_id);
        $label = (string) ($item->sku ?: $product?->sku);
        $assigned = $this->assignedUnits($item, $claims);

        if (! $user->hasPermission('edit_products')) {
            throw $assigned === ''
                ? StationRefusal::because('Picking :item needs permission to edit products: none of its units are assigned yet.', ['item' => $label])
                : StationRefusal::because('Scan an assigned unit of :item (:units). Picking a different one needs permission to edit products.', ['item' => $label, 'units' => $assigned]);
        }

        if ($product === null || ! $this->warehouseAllows($user, $product)) {
            throw $assigned === ''
                ? StationRefusal::because('The stock of :item is in warehouses you cannot access, so an unrestricted user must pick it.', ['item' => $label])
                : StationRefusal::because('Scan an assigned unit of :item (:units). Its stock is also in warehouses you cannot access.', ['item' => $label, 'units' => $assigned]);
        }

        if (in_array($outcome, ['swap', 'move'], true) && $this->shippedElsewhere($item) > 0) {
            throw StationRefusal::because('Part of :item was shipped outside the scan station, so only its assigned units can be picked: :units.', ['item' => $label, 'units' => $assigned]);
        }
    }

    /**
     * OrderService::authorizeTrackedStock's rule: tracked records have no
     * location, so a restricted user may change them only when the
     * product's home bin and every bin holding it are accessible.
     */
    private function warehouseAllows(User $user, Product $product): bool
    {
        if (! $this->warehouseAccess->isRestricted($user)) {
            return true;
        }

        if (! $this->warehouseAccess->canAccessLocation($user, $product->location_id)) {
            return false;
        }

        foreach ($this->locationStock->breakdown($product) as $bin) {
            if (! $this->warehouseAccess->canAccessLocation($user, (int) $bin->location_id)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Units of the line in non-cancelled shipments the station did not
     * create.
     */
    private function shippedElsewhere(OrderItem $item): int
    {
        $organizationId = (int) Order::withoutGlobalScopes()->whereKey($item->order_id)->value('organization_id');

        return (int) DB::table('shipment_items')
            ->join('shipments', 'shipments.id', '=', 'shipment_items.shipment_id')
            ->where('shipments.organization_id', $organizationId)
            ->where('shipment_items.order_item_id', $item->id)
            ->where('shipments.status', '!=', ShipmentStatus::CANCELLED->value)
            ->whereNotIn('shipments.id', ScanSession::query()
                ->select('shipment_id')
                ->where('organization_id', $organizationId)
                ->where('workflow', 'pick')
                ->whereNotNull('shipment_id'))
            ->sum('shipment_items.quantity');
    }

    /**
     * The units core assigned to the line that are still to pick, for the
     * refusal message (all of them when every one is claimed).
     *
     * @param  Collection<int, object>  $claims
     */
    private function assignedUnits(OrderItem $item, Collection $claims): string
    {
        if ($this->tracking($item) === TrackingType::SERIAL->value) {
            $pinned = ProductSerial::withoutGlobalScopes()
                ->where('order_item_id', $item->id)
                ->where('status', ProductSerial::STATUS_SOLD)
                ->orderBy('id')
                ->get(['id', 'serial_number']);
            $claimed = $this->claimedSerialIds($claims, $item);
            $open = $pinned->reject(fn (ProductSerial $s) => in_array((int) $s->id, $claimed, true));

            return ($open->isEmpty() ? $pinned : $open)->take(10)->pluck('serial_number')->implode(', ');
        }

        $names = ProductBatch::withoutGlobalScopes()->whereIn('id', array_keys($this->allocations($item)))->pluck('batch_number', 'id');

        return collect($this->allocations($item))
            ->map(fn (int $quantity, int $batchId) => ($names[$batchId] ?? '#'.$batchId).' x '.$quantity)
            ->take(10)
            ->implode(', ');
    }

    /**
     * @return Collection<int, ScanSessionUnit>
     */
    private function sessionUnits(ScanSession $session): Collection
    {
        return ScanSessionUnit::query()
            ->join('scan_session_lines', 'scan_session_lines.id', '=', 'scan_session_units.scan_session_line_id')
            ->where('scan_session_lines.scan_session_id', $session->id)
            ->orderBy('scan_session_units.id')
            ->get(['scan_session_units.*', 'scan_session_lines.label as line_label'])
            ->toBase();
    }

    /**
     * @return array{code: string, label: string|null, reason: string}
     */
    private function failure(string $code, ?string $label, \Throwable $e): array
    {
        return ['code' => $code, 'label' => $label, 'reason' => $e->getMessage()];
    }
}
