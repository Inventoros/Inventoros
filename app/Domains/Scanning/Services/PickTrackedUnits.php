<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Services;

use App\Domains\Catalog\Models\Product;
use App\Domains\Fulfillment\Enums\ShipmentStatus;
use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Fulfillment\Models\ShipmentItem;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Models\OrderItem;
use App\Domains\Sales\Models\OrderItemBatchAllocation;
use App\Domains\Scanning\Exceptions\StationRefusal;
use App\Domains\Scanning\Models\ScanSession;
use App\Domains\Scanning\Models\ScanSessionLine;
use App\Domains\Scanning\Models\ScanSessionUnit;
use App\Domains\Scanning\Support\ScanningSettings;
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
    public function checkBatch(User $user, ScanSession $session, Order $order, OrderItem $item, ProductBatch $batch, int $quantity): void
    {
        $claims = $this->claims($order);
        $target = $this->batchTarget($claims, $session, $item, (int) $batch->id) + $quantity;

        $outcome = $this->allocation->batchScanOutcome($item, $batch, $target, [], $this->batchFloors($claims, $item));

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
     * The shipment of the same order, other than the one a verify session
     * checks, that a completed station pick put this serial into and that is
     * not cancelled. Null when no such shipment exists: core does not record
     * which serials left in a shipment created outside the station, and a
     * shipment of another order says nothing about this one.
     *
     * @param  int|null  $orderId  the session's order, when the caller already has it
     * @return array{id: int, number: string}|null
     */
    public function pickedShipmentFor(ScanSession $session, ProductSerial $serial, ?int $orderId = null): ?array
    {
        $orderId ??= $this->orderIdFor($session);
        if ($orderId === null) {
            return null;
        }

        // Filtered on the units' organization and serial, so the lookup runs
        // from the (organization_id, product_serial_id) index.
        $id = DB::table('scan_session_units')
            ->join('scan_session_lines', 'scan_session_lines.id', '=', 'scan_session_units.scan_session_line_id')
            ->join('scan_sessions', 'scan_sessions.id', '=', 'scan_session_lines.scan_session_id')
            ->join('shipments', 'shipments.id', '=', 'scan_sessions.shipment_id')
            ->where('scan_session_units.organization_id', $session->organization_id)
            ->where('scan_sessions.organization_id', $session->organization_id)
            ->where('shipments.organization_id', $session->organization_id)
            ->where('shipments.order_id', $orderId)
            ->where('scan_sessions.workflow', 'pick')
            ->where('scan_sessions.status', ScanSession::COMPLETED)
            ->where('scan_session_units.product_serial_id', $serial->id)
            ->where('shipments.id', '!=', (int) $session->reference_id)
            ->where('shipments.status', '!=', ShipmentStatus::CANCELLED->value)
            ->orderByDesc('shipments.id')
            ->value('shipments.id');

        return $id === null ? null : ['id' => (int) $id, 'number' => ScanResolver::SHIPMENT_PREFIX.$id];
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

            try {
                // The product's tracking changed since the scan, or the line
                // left the order: the unit cannot be recorded as scanned.
                if ($item === null || $this->tracking($item) !== TrackingType::SERIAL->value) {
                    throw StationRefusal::because('This order line does not record serials.');
                }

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

            try {
                if ($item === null || $this->tracking($item) !== TrackingType::BATCH->value) {
                    throw StationRefusal::because('This order line does not record batches.');
                }

                if ($batch === null) {
                    throw StationRefusal::because('That serial or batch was not found.');
                }

                // The line must hold what this session picked from the batch
                // plus what completed picks took from it; other batches keep
                // every unit any open or completed pick claimed.
                $target = $this->batchTarget($claims, $session, $item, (int) $batch->id);
                $floors = $this->batchFloors($claims, $item);
                $outcome = $this->allocation->batchScanOutcome($item, $batch, $target, [], $floors);

                if ($outcome !== 'confirm') {
                    $this->authorizeChange($user, $item, $outcome, $claims);
                }

                // One call does the whole move; it throws line_full rather
                // than stopping short of the target.
                $this->allocation->applyScannedBatch($item, $batch, $target, [], $floors);
            } catch (StationRefusal|InvalidStateException $e) {
                $failures[] = $this->failure($batch?->batch_number ?? '#'.$unit->product_batch_id, $unit->line_label, $e);
            }
        }

        if ($failures !== []) {
            throw StationRefusal::rescan($failures);
        }
    }

    // ==================== FREE SERIALS AT VERIFY ====================

    /**
     * Whether a serial scanned at Verify that is allocated to no line of the
     * order is a "free serial" the session can record on $item, the order
     * line it was scanned for. Changes nothing.
     *
     * Null when it is not one, and the scan stays a plain "not allocated"
     * unit: the organization has verify_serial_substitution off; the session
     * checks a shipment a station pick created (there a free serial is a
     * packing mistake, and the picked unit may be in a tote rather than its
     * bin); the line is not a serial line of the serial's product; or the
     * serial is not free (not available, held by a stock reservation, of
     * another product, or held by an open pick of any order).
     *
     * Otherwise 'recordable' says whether it can be recorded now; when not,
     * 'reason' says why (a line partly shipped by a shipment the station did
     * not create, nothing left on the line to replace, or a swap on a line
     * not every unit of which was scanned: an assigned serial that was not
     * scanned may still be in the box).
     *
     * @return array{recordable: bool, reason: string|null}|null
     */
    public function freeSerial(ScanSession $session, ?OrderItem $item, ProductSerial $serial): ?array
    {
        if ($item === null || $session->workflow !== 'verify'
            || ! ScanningSettings::forOrganization((int) $session->organization_id)->verifySerialSubstitution
            || $this->pickedAtStation($session)
            || (int) $item->order_id !== (int) $this->orderIdFor($session)
            || $this->tracking($item) !== TrackingType::SERIAL->value
            || $this->heldByOpenPick($session, $serial)) {
            return null;
        }

        $order = Order::withoutGlobalScopes()->find($item->order_id);
        if ($order === null) {
            return null;
        }

        try {
            $outcome = $this->allocation->serialScanOutcome($item, $serial, $this->protectedSerialIds($session, $order, $item));
        } catch (InvalidStateException $e) {
            return $e->errorCode === 'line_full' ? ['recordable' => false, 'reason' => $e->getMessage()] : null;
        }

        if ($this->shippedElsewhere($item, $this->verifiedShipmentId($session)) > 0) {
            return ['recordable' => false, 'reason' => $this->shippedElsewhereReason($item)];
        }

        $blocked = $outcome === 'swap' ? $this->swapBlockedReason($session, $item) : null;
        if ($blocked !== null) {
            return ['recordable' => false, 'reason' => $blocked];
        }

        return ['recordable' => true, 'reason' => null];
    }

    /**
     * How many free serials a verify session could record, and whether this
     * user may record them ("Record scanned serials" on Done): the setting is
     * on, the user may edit products, the session does not check a shipment
     * a station pick created, and the warehouse rule for tracked stock allows
     * every product of the free serials.
     *
     * @return array{free: int, allowed: bool}
     */
    public function recordableSerials(User $user, ScanSession $session): array
    {
        $free = array_values(array_filter($this->mismatchedUnits($session), fn (array $unit) => $unit['kind'] === 'free'));

        // The warehouse rule recordScannedSerial() applies, for the products
        // of the free serials, so a user it refuses is not offered the button.
        $products = Product::withoutGlobalScopes()
            ->whereIn('id', ProductSerial::withoutGlobalScopes()
                ->where('organization_id', $session->organization_id)
                ->whereIn('serial_number', array_column($free, 'code'))
                ->whereIn('product_id', $this->productIdsFor($session) ?? [])
                ->pluck('product_id')
                ->all())
            ->get();

        return [
            'free' => count($free),
            'allowed' => ScanningSettings::forOrganization((int) $session->organization_id)->verifySerialSubstitution
                && $user->hasPermission('edit_products')
                && ! $this->pickedAtStation($session)
                && $products->every(fn (Product $product) => $this->warehouseAllows($user, $product)),
        ];
    }

    /**
     * "Record scanned serials": write every free serial a verify session
     * scanned to its order line, inside the completion transaction. The
     * caller holds the order row lock, then the session lock; this takes the
     * products, then the serials, as pick completion does.
     *
     * All or nothing: if any free serial cannot be recorded, nothing is
     * written (the caller's transaction rolls back) and the refusal lists
     * why. Units that are not free serials stay as they are, mismatches.
     *
     * @return list<array{serial: string, replaced: string|null, label: string|null}>
     *
     * @throws StationRefusal
     */
    public function recordFreeSerials(User $user, ScanSession $session, Order $order): array
    {
        $this->authorizeRecording($user, $session);

        $candidates = [];
        $blocked = [];
        foreach ($this->sessionUnits($session)->whereNotNull('product_serial_id') as $unit) {
            $serial = ProductSerial::withoutGlobalScopes()->find($unit->product_serial_id);
            if ($serial === null || $this->allocatedToOrder((int) $order->id, $serial, null)) {
                continue;
            }

            $free = $this->freeSerial($session, $this->unitItem($unit), $serial);
            if ($free === null) {
                continue;
            }

            if (! $free['recordable']) {
                $blocked[] = (string) $free['reason'];

                continue;
            }

            $candidates[] = ['item' => $this->unitItem($unit), 'serial' => $serial, 'label' => $unit->line_label];
        }

        if ($candidates === []) {
            throw new StationRefusal($blocked[0] ?? __('No scanned serial can be recorded.'));
        }

        // Lock order: products, then serials (the order row and the session
        // are already locked by the caller).
        Product::withoutGlobalScopes()
            ->whereIn('id', array_unique(array_map(fn (array $c) => (int) $c['item']->product_id, $candidates)))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        ProductSerial::withoutGlobalScopes()
            ->where('organization_id', $order->organization_id)
            ->whereIn('id', array_map(fn (array $c) => (int) $c['serial']->id, $candidates))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $recorded = [];
        $failures = [];
        foreach ($candidates as $candidate) {
            try {
                $replaced = $this->recordScannedSerial($user, $session, $order, $candidate['item'], $candidate['serial']);
                $recorded[] = ['serial' => (string) $candidate['serial']->serial_number, 'replaced' => $replaced, 'label' => $candidate['label']];
            } catch (StationRefusal|InvalidStateException $e) {
                $failures[] = $this->failure((string) $candidate['serial']->serial_number, $candidate['label'], $e);
            }
        }

        if ($failures !== []) {
            throw StationRefusal::notRecorded($failures);
        }

        return $recorded;
    }

    /**
     * Record one serial scanned in a verify session on an order line of the
     * session's order: confirmed when the line already holds it, otherwise
     * assigned to a short line or swapped in for a serial the line holds that
     * was not scanned in the session and that no pick holds. Writes the
     * scanned_serial_assigned or scanned_serial_swapped activity entry.
     *
     * Checked here, again, under locks: verify_serial_substitution, the
     * session not checking a station-picked shipment, edit_products, the
     * warehouse rule OrderService applies to tracked stock, a line no shipment
     * outside the station (other than the one verified) has shipped part of,
     * a serial that is free, and, for a swap, a session line on which every
     * unit was scanned.
     *
     * The caller holds the transaction and the order row lock, then the
     * session lock; this locks the product, then the serials.
     *
     * @return string|null the serial number swapped out, if any
     *
     * @throws StationRefusal|InvalidStateException
     */
    public function recordScannedSerial(User $user, ScanSession $session, Order $order, OrderItem $item, ProductSerial $serial): ?string
    {
        $this->authorizeRecording($user, $session);

        if ((int) $item->order_id !== (int) $order->id || (int) $order->id !== (int) $this->orderIdFor($session)
            || $this->tracking($item) !== TrackingType::SERIAL->value) {
            throw StationRefusal::because('This order line does not record serials.');
        }

        $product = Product::withoutGlobalScopes()->whereKey($item->product_id)->lockForUpdate()->first();
        $label = (string) ($item->sku ?: $product?->sku);

        if ($product === null || ! $this->warehouseAllows($user, $product)) {
            throw StationRefusal::because('The stock of :item is also in warehouses you cannot access, so its serials cannot be recorded here.', ['item' => $label]);
        }

        if ($this->shippedElsewhere($item, $this->verifiedShipmentId($session)) > 0) {
            throw new StationRefusal($this->shippedElsewhereReason($item));
        }

        if ($this->heldByOpenPick($session, $serial)) {
            throw StationRefusal::because('Serial :serial is held by an open pick.', ['serial' => $serial->serial_number]);
        }

        $protected = $this->protectedSerialIds($session, $order, $item);

        // A swap releases an assigned serial that was not scanned. That is
        // only safe once every unit of the line was scanned by its serial:
        // otherwise it may still be in the box. Filling a line that holds
        // fewer serials than it fulfilled releases nothing.
        if ($this->allocation->serialScanOutcome($item, $serial, $protected) === 'swap') {
            $blocked = $this->swapBlockedReason($session, $item);
            if ($blocked !== null) {
                throw new StationRefusal($blocked);
            }
        }

        $before = $this->pinnedSerials($item);
        $outcome = $this->allocation->applyScannedSerial($item, $serial, $protected, [
            'scan_session_id' => $session->id,
            'document' => $session->reference_label,
        ]);

        if ($outcome !== 'swap') {
            return null;
        }

        $out = array_diff_key($before, $this->pinnedSerials($item));

        return $out === [] ? null : (string) reset($out);
    }

    /**
     * Record the serial of a unit a finished verification counted without it
     * (Unreadable), on the session line it was counted on. The caller holds
     * the transaction, the order row lock and the session lock; this locks
     * the product, then the serial.
     *
     * The unit is recorded on the session first, as if it had been scanned
     * by its serial: it is in the box, so it is never swapped out, and it no
     * longer counts as a unit without a serial. Then the serial is confirmed
     * when the line already holds it (core is unchanged), or recorded through
     * recordScannedSerial() under its rules: a swap is still refused while
     * another unit of the line has no serial, since that unit may be the
     * assigned serial a swap would release.
     *
     * Refused on a line with a return that was not rejected (core releases
     * a returned line's serials without knowing which units came back), for
     * a serial already scanned in the session (another unit), and, on a
     * shipment, for a serial a station pick put into another shipment.
     *
     * @return array{outcome: 'confirm'|'assign'|'swap', replaced: string|null}
     *
     * @throws StationRefusal|InvalidStateException
     */
    public function resolveUnreadable(User $user, ScanSession $session, Order $order, ScanSessionLine $line, OrderItem $item, ProductSerial $serial): array
    {
        $label = (string) ($item->sku ?: Product::withoutGlobalScopes()->whereKey($item->product_id)->value('sku'));

        if ($this->onReturn($item)) {
            throw StationRefusal::because(':item is on a return, so its serials cannot be recorded here.', ['item' => $label]);
        }

        if ($this->scannedInSession($session, $serial)) {
            throw StationRefusal::because('Serial :serial was already scanned in this session.', ['serial' => $serial->serial_number]);
        }

        $elsewhere = $session->reference_type === 'shipment' ? $this->pickedShipmentFor($session, $serial, (int) $order->id) : null;
        if ($elsewhere !== null) {
            throw StationRefusal::because('Serial :serial belongs to :shipment, not :document.', [
                'serial' => $serial->serial_number,
                'shipment' => $elsewhere['number'],
                'document' => $session->reference_label,
            ]);
        }

        // Lock order: the product, then the serial.
        Product::withoutGlobalScopes()->whereKey($item->product_id)->lockForUpdate()->first();
        $locked = ProductSerial::withoutGlobalScopes()->whereKey($serial->id)->lockForUpdate()->first()
            ?? throw StationRefusal::because('That serial or batch was not found.');
        $serial->setRawAttributes($locked->getAttributes(), true);

        $this->record($line, $serial, null, 1);

        try {
            $outcome = $this->allocation->serialScanOutcome($item, $serial, $this->protectedSerialIds($session, $order, $item));
        } catch (InvalidStateException $e) {
            // Not a confirm: when recording is not allowed here at all (the
            // setting, the permission, a station-picked shipment), say that
            // rather than why this serial would not fit.
            $this->authorizeRecording($user, $session);

            throw $e;
        }

        if ($outcome === 'confirm') {
            return ['outcome' => 'confirm', 'replaced' => null];
        }

        $replaced = $this->recordScannedSerial($user, $session, $order, $item, $serial);

        return ['outcome' => $replaced === null ? 'assign' : 'swap', 'replaced' => $replaced];
    }

    /**
     * Whether a return that was not rejected names the order line.
     */
    private function onReturn(OrderItem $item): bool
    {
        return DB::table('return_order_items')
            ->join('return_orders', 'return_orders.id', '=', 'return_order_items.return_order_id')
            ->where('return_order_items.order_item_id', $item->id)
            ->where('return_orders.status', '!=', 'rejected')
            ->exists();
    }

    /**
     * The order line a verify session line stands for: an order line, or the
     * order line of a shipment item. Null for a product not on the document.
     */
    public function orderItemForLine(string $lineKey, ?int $sourceId): ?OrderItem
    {
        if ($sourceId === null) {
            return null;
        }

        if (str_starts_with($lineKey, 'shipment_item:')) {
            $itemId = ShipmentItem::query()->whereKey($sourceId)->value('order_item_id');

            return $itemId === null ? null : OrderItem::find((int) $itemId);
        }

        return str_starts_with($lineKey, 'item:') ? OrderItem::find($sourceId) : null;
    }

    /**
     * The order line a session unit (as sessionUnits() reads it) was scanned
     * for.
     */
    private function unitItem(object $unit): ?OrderItem
    {
        return $this->orderItemForLine((string) $unit->line_key, $unit->line_source_id === null ? null : (int) $unit->line_source_id);
    }

    /**
     * Whether a verify session checks a shipment a station pick created.
     */
    public function pickedAtStation(ScanSession $session): bool
    {
        return $session->reference_type === 'shipment' && ScanSession::query()
            ->where('organization_id', $session->organization_id)
            ->where('workflow', 'pick')
            ->where('shipment_id', $session->reference_id)
            ->exists();
    }

    /**
     * The rules every recording of a scanned serial at Verify checks first.
     *
     * @throws StationRefusal
     */
    private function authorizeRecording(User $user, ScanSession $session): void
    {
        if ($session->workflow !== 'verify' || ! in_array($session->reference_type, ['order', 'shipment'], true)) {
            throw StationRefusal::because('Nothing to confirm in this workflow.');
        }

        if (! ScanningSettings::forOrganization((int) $session->organization_id)->verifySerialSubstitution) {
            throw StationRefusal::because('Recording scanned serials at Verify is turned off for this organization.');
        }

        if (! $user->hasPermission('edit_products')) {
            throw StationRefusal::because('Recording scanned serials needs permission to edit products.');
        }

        if ($this->pickedAtStation($session)) {
            throw StationRefusal::because(':shipment was picked at the scan station, so its serials cannot be changed at Verify. A serial that is not allocated to it was packed by mistake.', [
                'shipment' => $session->reference_label,
            ]);
        }
    }

    /**
     * Serials a recording at Verify never swaps out of $item: every serial
     * scanned in the session (they are in the box), and the serials picks
     * hold on the line.
     *
     * @return list<int>
     */
    private function protectedSerialIds(ScanSession $session, Order $order, OrderItem $item): array
    {
        $scanned = $this->sessionUnits($session)
            ->whereNotNull('product_serial_id')
            ->map(fn ($unit) => (int) $unit->product_serial_id)
            ->all();

        return array_values(array_unique([...$scanned, ...$this->claimedSerialIds($this->claims($order), $item)]));
    }

    /**
     * Whether an open pick session, of any order, holds the serial: that
     * pick writes it to its own order line when it is finished.
     */
    private function heldByOpenPick(ScanSession $session, ProductSerial $serial): bool
    {
        return DB::table('scan_session_units')
            ->join('scan_session_lines', 'scan_session_lines.id', '=', 'scan_session_units.scan_session_line_id')
            ->join('scan_sessions', 'scan_sessions.id', '=', 'scan_session_lines.scan_session_id')
            ->where('scan_session_units.organization_id', $session->organization_id)
            ->where('scan_session_units.product_serial_id', $serial->id)
            ->where('scan_sessions.organization_id', $session->organization_id)
            ->where('scan_sessions.workflow', 'pick')
            ->where('scan_sessions.status', ScanSession::OPEN)
            ->exists();
    }

    private function verifiedShipmentId(ScanSession $session): ?int
    {
        return $session->reference_type === 'shipment' ? (int) $session->reference_id : null;
    }

    /**
     * Why the session may not swap a serial out of the order line, or null
     * when it may: every unit of the line in the box must have been scanned
     * by its serial, so an assigned serial that was not scanned is not in
     * the box. Refused when a unit was counted without a serial (Unreadable,
     * or the plain barcode of a product whose serial is optional at Verify),
     * and when fewer units were scanned than expected. Summed over the
     * session lines for that order line.
     */
    private function swapBlockedReason(ScanSession $session, OrderItem $item): ?string
    {
        $lines = ScanSessionLine::where('scan_session_id', $session->id)
            ->whereNotNull('source_id')
            ->get()
            ->filter(fn (ScanSessionLine $line) => (int) $this->orderItemForLine($line->line_key, $line->source_id)?->id === (int) $item->id);

        $withSerial = ScanSessionUnit::whereIn('scan_session_line_id', $lines->pluck('id')->all())
            ->whereNotNull('product_serial_id')
            ->count();
        $label = (string) ($item->sku ?: Product::withoutGlobalScopes()->whereKey($item->product_id)->value('sku'));

        return match (true) {
            (int) $lines->sum('quantity') > $withSerial => __('A unit of :item was verified without its serial, so its serials cannot be recorded here.', ['item' => $label]),
            (int) $lines->sum('quantity') < (int) $lines->sum('expected') => __('Scan every unit of :item before recording its serials.', ['item' => $label]),
            default => null,
        };
    }

    private function shippedElsewhereReason(OrderItem $item): string
    {
        $label = (string) ($item->sku ?: Product::withoutGlobalScopes()->whereKey($item->product_id)->value('sku'));

        return __('Part of :item was shipped outside the scan station, so it cannot be recorded here.', ['item' => $label]);
    }

    /**
     * @return array<int, string> serial id => serial number, of the serials pinned to the line
     */
    private function pinnedSerials(OrderItem $item): array
    {
        return ProductSerial::withoutGlobalScopes()
            ->where('order_item_id', $item->id)
            ->where('status', ProductSerial::STATUS_SOLD)
            ->pluck('serial_number', 'id')
            ->mapWithKeys(fn ($number, $id) => [(int) $id => (string) $number])
            ->all();
    }

    // ==================== RESULTS AND DISPLAY ====================

    /**
     * Units a verification scanned that the document does not account for:
     *
     * - kind "not_allocated": a serial or batch allocated to no line of the
     *   order (one entry per scan, as before), with a "reason" when it is a
     *   free serial that cannot be recorded (freeSerial());
     * - kind "free": a serial allocated to no line of the order that the
     *   session can record on its line ("Record scanned serials" on Done);
     * - kind "other_shipment": on a shipment, a serial of the order that a
     *   station pick put into another shipment of the order that is not
     *   cancelled (one entry per scan, with that shipment's number).
     *   Shipments created outside the station record no serials, so theirs
     *   are never flagged;
     * - kind "surplus": a batch of the order scanned more times than the
     *   document records for it (one entry per batch, with the scanned and
     *   recorded totals; quantity is the surplus). Scanning fewer is left to
     *   the line counts.
     *
     * @return list<array{type: string, code: string, label: string|null, quantity: int, kind: string, reason?: string, shipment?: string, scanned?: int, recorded?: int, surplus?: int}>
     */
    public function mismatchedUnits(ScanSession $session): array
    {
        $orderId = $this->orderIdFor($session);
        if ($orderId === null) {
            return [];
        }

        $mismatched = [];
        $scannedBatches = [];
        foreach ($this->sessionUnits($session) as $unit) {
            $serial = $unit->product_serial_id ? ProductSerial::withoutGlobalScopes()->find($unit->product_serial_id) : null;
            $batch = $unit->product_batch_id ? ProductBatch::withoutGlobalScopes()->find($unit->product_batch_id) : null;

            if ($serial === null && $batch === null) {
                continue;
            }

            if (! $this->allocatedToOrder($orderId, $serial, $batch)) {
                // A free serial (see freeSerial()) can be recorded on Done;
                // one that cannot be recorded yet says why.
                $free = $serial !== null ? $this->freeSerial($session, $this->unitItem($unit), $serial) : null;

                $mismatched[] = [
                    'type' => $serial !== null ? 'serial' : 'batch',
                    'code' => (string) ($serial?->serial_number ?? $batch?->batch_number),
                    'label' => $unit->line_label,
                    'quantity' => (int) $unit->quantity,
                    'kind' => ($free['recordable'] ?? false) ? 'free' : 'not_allocated',
                ] + (($free['reason'] ?? null) !== null ? ['reason' => $free['reason']] : []);

                continue;
            }

            $elsewhere = $serial !== null && $session->reference_type === 'shipment'
                ? $this->pickedShipmentFor($session, $serial, $orderId)
                : null;
            if ($elsewhere !== null) {
                $mismatched[] = [
                    'type' => 'serial',
                    'code' => (string) $serial->serial_number,
                    'label' => $unit->line_label,
                    'quantity' => 1,
                    'kind' => 'other_shipment',
                    'shipment' => $elsewhere['number'],
                ];

                continue;
            }

            if ($serial === null && $batch !== null) {
                $scannedBatches[(int) $batch->id] ??= ['code' => (string) $batch->batch_number, 'label' => $unit->line_label, 'scanned' => 0];
                $scannedBatches[(int) $batch->id]['scanned'] += (int) $unit->quantity;
            }
        }

        if ($scannedBatches !== []) {
            $recorded = $this->recordedBatches($session, $orderId);

            foreach ($scannedBatches as $batchId => $row) {
                $held = $recorded[$batchId] ?? 0;
                if ($row['scanned'] <= $held) {
                    continue;
                }

                $mismatched[] = [
                    'type' => 'batch',
                    'code' => $row['code'],
                    'label' => $row['label'],
                    'quantity' => $row['scanned'] - $held,
                    'kind' => 'surplus',
                    'scanned' => $row['scanned'],
                    'recorded' => $held,
                    'surplus' => $row['scanned'] - $held,
                ];
            }
        }

        return $mismatched;
    }

    /**
     * Units per batch the verified document records.
     *
     * An order: its lines' batch allocations. A shipment: core does not
     * record which batches went into a shipment, so the station's pick that
     * created it is the shipment's record for every product it scanned
     * batches of (never more than the order still holds); for other
     * products, and shipments created outside the station, the order's
     * allocation is the upper bound.
     *
     * @return array<int, int> batch id => units
     */
    private function recordedBatches(ScanSession $session, int $orderId): array
    {
        $itemIds = OrderItem::where('order_id', $orderId)->pluck('id')->all();

        $allocated = [];
        foreach (OrderItemBatchAllocation::withoutGlobalScopes()->whereIn('order_item_id', $itemIds)->get(['product_batch_id', 'quantity']) as $row) {
            $allocated[(int) $row->product_batch_id] = ($allocated[(int) $row->product_batch_id] ?? 0) + (int) $row->quantity;
        }

        if ($session->reference_type !== 'shipment') {
            return $allocated;
        }

        $picked = $this->pickedIntoShipment($session);
        if ($picked === []) {
            return $allocated;
        }

        $products = ProductBatch::withoutGlobalScopes()
            ->whereIn('id', array_keys($allocated + $picked))
            ->pluck('product_id', 'id')
            ->map(fn ($id) => (int) $id);
        $pickedProducts = array_unique(array_map(fn (int $batchId) => $products[$batchId] ?? 0, array_keys($picked)));

        $recorded = [];
        foreach ($allocated as $batchId => $quantity) {
            $recorded[$batchId] = in_array($products[$batchId] ?? 0, $pickedProducts, true)
                ? min($picked[$batchId] ?? 0, $quantity)
                : $quantity;
        }

        return $recorded;
    }

    /**
     * Units per batch the completed station pick that created a shipment
     * put into it (empty when the shipment was created outside the station).
     *
     * @return array<int, int> batch id => units
     */
    private function pickedIntoShipment(ScanSession $session): array
    {
        return DB::table('scan_session_units')
            ->join('scan_session_lines', 'scan_session_lines.id', '=', 'scan_session_units.scan_session_line_id')
            ->join('scan_sessions', 'scan_sessions.id', '=', 'scan_session_lines.scan_session_id')
            ->where('scan_sessions.organization_id', $session->organization_id)
            ->where('scan_sessions.workflow', 'pick')
            ->where('scan_sessions.status', ScanSession::COMPLETED)
            ->where('scan_sessions.shipment_id', $session->reference_id)
            ->whereNotNull('scan_session_units.product_batch_id')
            ->groupBy('scan_session_units.product_batch_id')
            ->selectRaw('scan_session_units.product_batch_id as batch_id, SUM(scan_session_units.quantity) as units')
            ->pluck('units', 'batch_id')
            ->mapWithKeys(fn ($units, $batchId) => [(int) $batchId => (int) $units])
            ->all();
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
     * Units of a batch the line must hold for a pick of it to be recorded:
     * what this session picked from the batch, plus what completed picks
     * (with a live shipment) took from it. Other open sessions' units never
     * count: they are written when that session completes, if it does.
     *
     * @param  Collection<int, object>  $claims
     */
    private function batchTarget(Collection $claims, ScanSession $session, OrderItem $item, int $batchId): int
    {
        return (int) $claims
            ->filter(fn ($c) => (int) $c->item_id === (int) $item->id
                && (int) $c->batch_id === $batchId
                && ((int) $c->session_id === (int) $session->id || $c->status === ScanSession::COMPLETED))
            ->sum('quantity');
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
     * create, other than $exceptShipmentId (the shipment a verify session
     * checks: its units are the ones being scanned).
     */
    private function shippedElsewhere(OrderItem $item, ?int $exceptShipmentId = null): int
    {
        $organizationId = (int) Order::withoutGlobalScopes()->whereKey($item->order_id)->value('organization_id');

        return (int) DB::table('shipment_items')
            ->join('shipments', 'shipments.id', '=', 'shipment_items.shipment_id')
            ->where('shipments.organization_id', $organizationId)
            ->where('shipment_items.order_item_id', $item->id)
            ->where('shipments.status', '!=', ShipmentStatus::CANCELLED->value)
            ->when($exceptShipmentId !== null, fn ($q) => $q->where('shipments.id', '!=', $exceptShipmentId))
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
            ->get(['scan_session_units.*', 'scan_session_lines.label as line_label', 'scan_session_lines.line_key as line_key', 'scan_session_lines.source_id as line_source_id'])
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
