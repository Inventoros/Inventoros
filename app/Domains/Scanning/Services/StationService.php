<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Services;

use App\Domains\Approvals\Exceptions\ApprovalException;
use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Fulfillment\Enums\ShipmentStatus;
use App\Domains\Fulfillment\Exceptions\ShippingException;
use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Fulfillment\Models\ShipmentItem;
use App\Domains\Fulfillment\Services\ShipmentService;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Platform\Models\ActivityLog;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Purchasing\Models\PurchaseOrderItem;
use App\Domains\Purchasing\Services\PurchaseOrderService;
use App\Domains\Sales\Enums\OrderStatus;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Models\OrderItem;
use App\Domains\Scanning\Exceptions\StationRefusal;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Scanning\Models\ScanSession;
use App\Domains\Scanning\Models\ScanSessionLine;
use App\Domains\Scanning\Models\ScanSessionUnit;
use App\Domains\Scanning\Support\Commands;
use App\Domains\Scanning\Support\PendingUndo;
use App\Domains\Scanning\Support\StationPermissions;
use App\Domains\Scanning\Support\VariantBins;
use App\Domains\Stock\Exceptions\InsufficientStockException;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\ProductSerial;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Models\StockAdjustmentRequest;
use App\Domains\Stock\Models\StockAudit;
use App\Domains\Stock\Models\StockAuditItem;
use App\Domains\Stock\Models\StockTransfer;
use App\Domains\Stock\Services\InventoryWorkflowLock;
use App\Domains\Stock\Services\StockAuditService;
use App\Domains\Stock\Services\StockTransferService;
use App\Domains\Stock\Services\WarehouseAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The scan station's write side. Every inventory change goes through the
 * core service that owns it, so approvals, warehouse access, row locks,
 * ledger rows and hooks behave exactly as they do on the other core screens:
 *
 *   receive against a purchase order  PurchaseOrderService::receive()
 *   receive without one (blind)        ApprovalService::submitStockAdjustment()
 *   adjust                             ApprovalService::submitStockAdjustment()
 *   move between locations             StockTransferService::create() + complete()
 *   count                              StockAuditService::recordCount()
 *   pick, then hand off                ShipmentService::create() (pending shipment)
 *
 * Picking and verifying never change stock: core took the stock out when the
 * order was created, and a shipment only records which units left.
 *
 * Each scan carries a client id. The first request with a given id claims a
 * row under a unique index inside the same transaction as its effect, so a
 * retried, double-submitted or concurrent duplicate returns the first result
 * and applies nothing.
 */
class StationService
{
    public const MAX_QUANTITY = 99999;

    public function __construct(
        private readonly ApprovalService $approvals,
        private readonly PurchaseOrderService $purchaseOrders,
        private readonly StockTransferService $transfers,
        private readonly StockAuditService $audits,
        private readonly ShipmentService $shipments,
        private readonly WarehouseAccessService $warehouseAccess,
        private readonly PickTrackedUnits $trackedUnits,
    ) {}

    // ==================== SESSIONS ====================

    /**
     * Open a session, or resume the user's open one for the same workflow
     * and document.
     *
     * @throws StationRefusal
     * @throws AuthorizationException
     */
    public function open(User $user, string $workflow, ?string $documentType = null, ?int $documentId = null): ScanSession
    {
        $this->authorizeWorkflow($user, $workflow, $documentType);

        // The document and its warehouse are checked first: a user who lost
        // access does not get an open session back.
        $reference = $this->reference($user, $workflow, $documentType, $documentId);

        $findOpen = fn (): ?ScanSession => ScanSession::forOrganization((int) $user->organization_id)
            ->where('user_id', $user->id)
            ->where('workflow', $workflow)
            ->where('status', ScanSession::OPEN)
            ->where('reference_type', $reference['type'])
            ->where('reference_id', $reference['id'])
            ->latest('id')
            ->first();
        $existing = $findOpen();

        if ($existing !== null) {
            // An order held since the pick started (backorder, street date,
            // approval, status) still gives the picker the session back, so it
            // can be abandoned; picking and Done stay refused (assertPickable).
            return $existing;
        }

        if ($workflow === 'pick') {
            $this->assertPickable($reference['model']);
        }

        try {
            return $this->createSession($user, $workflow, $reference);
        } catch (UniqueConstraintViolationException $e) {
            // Another request opened the same document between the lookup
            // above and this create (ScanSession::$open_key): resume it.
            return $findOpen() ?? throw $e;
        }
    }

    /**
     * @param  array{type: string|null, id: int|null, label: string|null, model: mixed}  $reference
     */
    private function createSession(User $user, string $workflow, array $reference): ScanSession
    {
        return DB::transaction(function () use ($user, $workflow, $reference) {
            // A pick holds the order's line rows until it is handed off, so
            // order line edits and deletes refuse while it is open
            // (OpenPickSessionGuard). Taking the order lock they hold keeps
            // one from slipping in between that check and this pick list.
            if ($workflow === 'pick') {
                Order::withoutGlobalScopes()->whereKey($reference['id'])->lockForUpdate()->first();
            }

            $session = ScanSession::create([
                'organization_id' => (int) $user->organization_id,
                'user_id' => $user->id,
                'workflow' => $workflow,
                'status' => ScanSession::OPEN,
                'reference_type' => $reference['type'],
                'reference_id' => $reference['id'],
                'reference_label' => $reference['label'],
            ]);

            if ($workflow === 'verify') {
                $this->seedVerifyLines($session, $reference['model']);
            }

            if ($workflow === 'pick') {
                $this->seedPickLines($session, $reference['model']);
            }

            return $session;
        });
    }

    /**
     * Why an open pick session's order cannot be picked now (a hold that came
     * after the pick started, see open()), as the refusal a pick scan would
     * get; null when it can be picked, and for any other session.
     */
    public function pickHold(ScanSession $session): ?string
    {
        if ($session->workflow !== 'pick' || $session->reference_type !== 'order' || ! $session->isOpen()) {
            return null;
        }

        $order = Order::withoutGlobalScopes()
            ->where('organization_id', $session->organization_id)
            ->find($session->reference_id);

        if ($order === null) {
            return null;
        }

        try {
            $this->assertPickable($order);
        } catch (StationRefusal $refusal) {
            return $refusal->getMessage();
        }

        return null;
    }

    /**
     * Close a session without handing anything off. Nothing in core changes:
     * picked and verified units were only recorded in the session.
     *
     * An admin may cancel anyone's session in the organization, so a pick
     * session someone left open stops holding its order's units.
     *
     * The document's warehouse is not checked here: a user who lost access to
     * it can still get rid of the session, which changes nothing in core.
     */
    public function cancel(User $user, ScanSession $session): ScanSession
    {
        if ($session->user_id !== $user->id || $session->organization_id !== (int) $user->organization_id) {
            $this->assertAdminOfSession($user, $session);
        }

        return DB::transaction(function () use ($session) {
            $locked = ScanSession::whereKey($session->id)->lockForUpdate()->firstOrFail();

            if ($locked->isOpen()) {
                $locked->update(['status' => ScanSession::CANCELLED, 'completed_at' => now()]);
            }

            return $locked;
        });
    }

    /**
     * Finish a session. A pick session hands its picked units to a new
     * pending core shipment; a verification stores its result.
     *
     * A verification changes nothing in core, unless the user chose "Record
     * scanned serials" ($recordSerials): then the free serials it scanned are
     * written to their order lines first (PickTrackedUnits::
     * recordFreeSerials()), all or none, and the result is compared after.
     *
     * @throws StationRefusal
     */
    public function complete(User $user, ScanSession $session, bool $recordSerials = false): ScanSession
    {
        $this->assertOwnSession($user, $session);
        $this->authorizeWorkflow($user, $session->workflow, $session->reference_type);
        $this->authorizeSessionDocument($user, $session);

        $recordSerials = $recordSerials && $session->workflow === 'verify';

        try {
            return DB::transaction(function () use ($user, $session, $recordSerials) {
                // A pick locks its order before the session, as every pick
                // scan does, so completion and picking cannot deadlock.
                // Recording serials at Verify changes the order's serials, so
                // it takes the same locks in the same order.
                $orderId = match (true) {
                    $session->workflow === 'pick' => $session->reference_id,
                    $recordSerials => $this->trackedUnits->orderIdFor($session)
                        ?? throw StationRefusal::because('That document was not found.'),
                    default => null,
                };
                $order = $orderId !== null
                    ? Order::withoutGlobalScopes()
                        ->where('organization_id', $user->organization_id)
                        ->whereKey($orderId)
                        ->lockForUpdate()
                        ->firstOrFail()
                    : null;

                $locked = ScanSession::whereKey($session->id)->lockForUpdate()->firstOrFail();

                if (! $locked->isOpen()) {
                    // A repeated "done" (double press, retry) finds the session
                    // already closed and changes nothing.
                    return $locked;
                }

                if ($order !== null && $locked->workflow === 'pick') {
                    $this->handOffPicks($user, $locked, $order);
                }

                if ($locked->workflow === 'verify') {
                    // Compare with the document as it is now, and say when it
                    // changed after the session opened.
                    $changed = $this->refreshVerifyLines($locked);

                    $recorded = [];
                    if ($order !== null) {
                        // Never on a document that cannot be verified any
                        // more (cancelled or delivered since it opened).
                        $document = $this->verifiedDocument($locked);
                        if ($document === null) {
                            throw StationRefusal::because('That document was not found.');
                        }
                        $this->assertVerifiable($document);

                        $recorded = $this->trackedUnits->recordFreeSerials($user, $locked, $order);
                    }

                    $locked->summary = $this->verificationSummary($locked) + ['document_changed' => $changed]
                        + ($recorded === [] ? [] : ['recorded_serials' => $recorded]);

                    // The document may have been cancelled or delivered since
                    // the session opened: the scans cannot "match" it then.
                    $document = $this->verifiedDocument($locked);
                    $gone = $document !== null ? $this->unverifiableStatus($document) : null;
                    if ($gone !== null) {
                        $summary = $locked->summary;
                        $summary['result'] = 'mismatch';
                        $summary['reason'] = __(':document was :status while it was being verified.', [
                            'document' => $gone['label'],
                            'status' => $gone['status'],
                        ]);
                        $locked->summary = $summary;
                    }
                }

                $locked->status = ScanSession::COMPLETED;
                $locked->completed_at = now();
                $locked->save();

                return $locked;
            });
        } catch (ShippingException|InvalidStateException $e) {
            throw new StationRefusal($e->getMessage(), 0, $e);
        }
    }

    // ==================== SCANS ====================

    /**
     * Commit one scan in a session.
     *
     * @param  array<string, mixed>  $input  client_id, product_id, variant_id, location_id, to_location_id, quantity, type, reason, reset, code
     * @return array{scan: Scan, duplicate: bool}
     *
     * @throws AuthorizationException
     */
    public function commit(User $user, ScanSession $session, array $input): array
    {
        $this->assertOwnSession($user, $session);
        $this->authorizeSessionDocument($user, $session);

        // A retry of a scan that was applied before the session closed gets
        // its first answer, not a refusal.
        $existing = $this->existingFor($user, (string) $input['client_id']);
        if ($existing !== null) {
            return ['scan' => $existing, 'duplicate' => true];
        }

        if (! $session->isOpen()) {
            throw StationRefusal::because('This session is closed. Start a new one.');
        }

        $this->authorizeWorkflow($user, $session->workflow, $session->reference_type);

        return $this->once($user, $session, (string) $input['client_id'], $session->workflow, $input, function (Scan $scan) use ($user, $session, $input) {
            match ($session->workflow) {
                'receive' => $this->receive($user, $session, $input, $scan),
                'adjust' => $this->adjust($user, $input, $scan),
                'move' => $this->move($user, $input, $scan),
                'pick' => $this->pick($user, $session, $input, $scan),
                'verify' => $this->verify($user, $session, $input, $scan),
                'count' => $this->count($user, $session, $input, $scan),
                default => throw StationRefusal::because('Nothing to confirm in this workflow.'),
            };
        });
    }

    /**
     * Record a lookup (identify, locate) in the session history.
     *
     * @param  array<string, mixed>|null  $result  the presented lookup result
     */
    public function recordLookup(User $user, ScanSession $session, string $code, ?array $result): Scan
    {
        return Scan::create([
            'organization_id' => (int) $user->organization_id,
            'scan_session_id' => $session->id,
            'user_id' => $user->id,
            'workflow' => $session->workflow,
            'action' => 'lookup',
            'outcome' => $result === null ? Scan::REFUSED : Scan::LOOKUP,
            'code' => mb_substr($code, 0, 255),
            'product_id' => $result['product']['id'] ?? null,
            'product_variant_id' => $result['variant']['id'] ?? null,
            'location_id' => $result['location']['id'] ?? null,
            'message' => $result === null
                ? __('Nothing matches :code.', ['code' => mb_substr($code, 0, 80)])
                : ($result['product']['name'] ?? $result['location']['name'] ?? $result['document']['label'] ?? null),
        ]);
    }

    /**
     * Undo a scan where that is safe. Inventory changes are reversed through
     * the same core path (so approvals apply to the reversal too); session
     * tallies are decremented. Receipts against a purchase order and changes
     * still waiting for approval cannot be undone here.
     *
     * A reversal held for approval does not undo the scan yet: the scan links
     * to the held request (PendingUndo) and stays "undo pending" until it is
     * decided. Undoing it again then settles the link: still pending is
     * refused, applied marks the scan undone, failed runs the undo again.
     *
     * @return array{scan: Scan, duplicate: bool}
     */
    public function undo(User $user, Scan $original, string $clientId): array
    {
        if ($original->organization_id !== (int) $user->organization_id) {
            throw new AuthorizationException;
        }

        if ($original->user_id !== $user->id && ! $user->isAdmin()) {
            throw new AuthorizationException(__('Only the person who scanned it, or an admin, can undo this scan.'));
        }

        $session = $original->session;
        if ($session === null) {
            throw StationRefusal::because('This scan cannot be undone here.');
        }

        $this->authorizeWorkflow($user, $original->workflow, $session->reference_type);
        $this->authorizeSessionDocument($user, $session);

        return $this->once($user, $session, $clientId, $original->workflow, ['undo' => true], function (Scan $scan) use ($user, $original, $session) {
            $locked = Scan::whereKey($original->id)->lockForUpdate()->firstOrFail();

            if ($locked->undone_at !== null) {
                throw StationRefusal::because('This scan was already undone.');
            }

            $plan = $locked->undo_data ?? [];
            if (($plan['kind'] ?? null) === null) {
                throw StationRefusal::because('This scan cannot be undone here.');
            }

            $pending = PendingUndo::of($locked);
            if ($pending !== null) {
                $state = PendingUndo::state($locked);
                if ($state === PendingUndo::PENDING) {
                    throw StationRefusal::because('The undo of scan #:scan is waiting for approval.', ['scan' => $locked->id]);
                }

                unset($plan['pending']);

                if ($state === PendingUndo::APPLIED) {
                    // The held reversal went through since: the scan is undone,
                    // by whoever sent that undo. Recorded as a refusal without
                    // throwing, so the settled state is kept.
                    $undoneBy = Scan::whereKey($pending['scan_id'])->value('user_id');
                    $locked->forceFill([
                        'undo_data' => $plan,
                        'undone_at' => now(),
                        'undone_by' => $undoneBy !== null ? (int) $undoneBy : $user->id,
                    ])->save();

                    $scan->forceFill([
                        'action' => 'undo',
                        'outcome' => Scan::REFUSED,
                        'message' => __('This scan was already undone.'),
                    ]);

                    return;
                }

                // Rejected or cancelled: nothing was reversed, undo it again.
            }

            $scan->forceFill([
                'action' => 'undo',
                'undo_of_id' => $locked->id,
                'product_id' => $locked->product_id,
                'product_variant_id' => $locked->product_variant_id,
                'location_id' => $locked->location_id,
                'to_location_id' => $locked->to_location_id,
                'quantity' => $locked->quantity,
            ]);

            match ($plan['kind']) {
                'reverse_adjustment' => $this->undoAdjustment($user, $locked, $scan),
                'reverse_move' => $this->undoMove($user, $locked, $scan),
                'cancel_transfer' => $this->undoHeldMove($user, $locked, $scan),
                'unpick', 'unverify' => $this->undoTally($session, $plan, $scan),
                'uncount' => $this->undoCount($user, $session, $plan, $scan),
                default => throw StationRefusal::because('This scan cannot be undone here.'),
            };

            if ($scan->outcome === Scan::HELD) {
                // The reversal waits for an approver: not undone yet.
                $locked->forceFill(['undo_data' => $plan + ['pending' => PendingUndo::link($scan)]])->save();
            } else {
                $locked->forceFill(['undo_data' => $plan, 'undone_at' => now(), 'undone_by' => $user->id])->save();

                if ($plan['kind'] === 'unverify' && ($plan['unreadable'] ?? false)) {
                    $this->logSerialUnreadableUndone($user, $session, $locked, $scan);
                }
            }
        });
    }

    /**
     * Record the serial of a unit a finished verification took without it
     * (an Unreadable override), once the serial is known. The serial is
     * confirmed when the unit's order line already holds it; otherwise it is
     * recorded on the line under the rules of "Record scanned serials"
     * (PickTrackedUnits::resolveUnreadable()). The session's summary no
     * longer counts the unit as verified without its serial.
     *
     * Appended, never edited: a new scan row in the session and a
     * serial_unreadable_resolved entry pointing at the override's entry.
     * Needs verify_without_serial and edit_products, besides the verify
     * workflow and the document's warehouse; any such user may do it, not
     * only the one who verified. Refused while the session is open (undo the
     * scan instead), on a cancelled document, and on a line with a return.
     *
     * Locks the order, then the override scan (an undo locks the scan before
     * the session), then the session, the product and the serials.
     *
     * @param  array<string, mixed>  $input  client_id, and serial_id or serial (the serial number)
     * @return array{scan: Scan, duplicate: bool}
     *
     * @throws AuthorizationException
     */
    public function resolveUnreadable(User $user, ScanSession $session, Scan $original, array $input): array
    {
        if ($session->organization_id !== (int) $user->organization_id || (int) $original->scan_session_id !== $session->id
            || $session->workflow !== 'verify') {
            throw new AuthorizationException;
        }

        $this->authorizeWorkflow($user, $session->workflow, $session->reference_type);
        $this->authorizeSessionDocument($user, $session);

        if (! $user->hasPermission(Permission::VERIFY_WITHOUT_SERIAL) || ! $user->hasPermission('edit_products')) {
            throw new AuthorizationException(__('Recording the serial of a unit verified without it needs permission to verify without the serial and to edit products.'));
        }

        $number = trim((string) ($input['serial'] ?? ''));
        $request = ['action' => 'resolve_serial', 'code' => $number !== '' ? $number : null];

        return $this->once($user, $session, (string) $input['client_id'], 'verify', $request, function (Scan $scan) use ($user, $session, $original, $input, $number) {
            $orderId = $this->trackedUnits->orderIdFor($session) ?? throw StationRefusal::because('That document was not found.');
            $order = Order::withoutGlobalScopes()
                ->where('organization_id', $session->organization_id)
                ->whereKey($orderId)
                ->lockForUpdate()
                ->first() ?? throw StationRefusal::because('That document was not found.');

            $locked = Scan::whereKey($original->id)->lockForUpdate()->firstOrFail();
            $plan = (array) ($locked->undo_data ?? []);
            if ($locked->action !== 'verify' || $locked->outcome !== Scan::RECORDED || $locked->undone_at !== null || ! ($plan['unreadable'] ?? false)) {
                throw StationRefusal::because('This scan did not verify a unit without its serial.');
            }

            $lockedSession = ScanSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($lockedSession->status === ScanSession::OPEN) {
                throw StationRefusal::because('Finish the verification first, or undo the scan and scan the serial.');
            }
            if ($lockedSession->status !== ScanSession::COMPLETED) {
                throw StationRefusal::because('This verification was cancelled.');
            }

            if ($this->resolutionOf($locked) !== null) {
                throw StationRefusal::because('The serial of this unit was already recorded.');
            }

            $document = $this->verifiedDocument($lockedSession) ?? throw StationRefusal::because('That document was not found.');
            if ($order->status === OrderStatus::CANCELLED || ($document instanceof Shipment && $document->status === ShipmentStatus::CANCELLED)) {
                throw StationRefusal::because(':document is cancelled, so the serial cannot be recorded.', ['document' => $lockedSession->reference_label]);
            }

            $line = ScanSessionLine::where('scan_session_id', $session->id)
                ->where('line_key', (string) array_key_first((array) ($plan['lines'] ?? [])))
                ->first();
            $item = $line !== null ? $this->trackedUnits->orderItemForLine($line->line_key, $line->source_id) : null;
            if ($line === null || $item === null || (int) $item->order_id !== (int) $order->id || $this->trackedUnits->tracking($item) !== 'serial') {
                throw StationRefusal::because('This order line does not record serials.');
            }

            $serials = ProductSerial::withoutGlobalScopes()
                ->where('organization_id', $session->organization_id)
                ->where('product_id', $item->product_id);
            $serial = match (true) {
                ! empty($input['serial_id']) => $serials->find((int) $input['serial_id']),
                $number !== '' => $serials->where('serial_number', $number)->orderBy('id')->first(),
                default => null,
            } ?? throw StationRefusal::because('That serial or batch was not found.');

            $result = $this->trackedUnits->resolveUnreadable($user, $lockedSession, $order, $line, $item, $serial);

            $override = $this->overrideEntry($lockedSession, $locked);
            $label = $this->overrideItem($override, $locked);
            $replace = ['serial' => $serial->serial_number, 'item' => $label, 'scan' => $locked->id];

            $scan->forceFill([
                'action' => 'resolve_serial',
                'outcome' => $result['outcome'] === 'confirm' ? Scan::RECORDED : Scan::APPLIED,
                'code' => mb_substr((string) $serial->serial_number, 0, 255),
                'product_id' => $item->product_id,
                'quantity' => 1,
                'effect_type' => 'scan',
                'effect_id' => $locked->id,
                'message' => match ($result['outcome']) {
                    'confirm' => __('Serial :serial confirmed for :item, verified without its serial in scan #:scan.', $replace),
                    'swap' => __('Serial :serial recorded for :item, verified without its serial in scan #:scan. It replaced :replaced on the line.', $replace + ['replaced' => (string) $result['replaced']]),
                    default => __('Serial :serial recorded for :item, verified without its serial in scan #:scan.', $replace),
                },
            ])->save();

            $this->logSerialUnreadableResolved($user, $lockedSession, $locked, $scan, $override, $label, (string) $serial->serial_number, $result);

            // The stored result no longer counts the unit as taken on trust,
            // and lists the serials recorded since.
            $summary = (array) ($lockedSession->summary ?? []);
            $summary['without_serial'] = $this->verifiedWithoutSerial($lockedSession);
            $summary['resolved_serials'] = [...(array) ($summary['resolved_serials'] ?? []), [
                'serial' => (string) $serial->serial_number,
                'replaced' => $result['replaced'],
                'label' => $line->label,
                'scan_id' => $locked->id,
            ]];
            $lockedSession->summary = $summary;
            $lockedSession->save();
        });
    }

    /**
     * The scan that recorded the serial of a unit an override verified
     * without it, if any.
     */
    private function resolutionOf(Scan $override): ?Scan
    {
        return Scan::where('scan_session_id', $override->scan_session_id)
            ->where('action', 'resolve_serial')
            ->where('outcome', '!=', Scan::REFUSED)
            ->where('effect_type', 'scan')
            ->where('effect_id', $override->id)
            ->first();
    }

    /**
     * Record that the serial of a unit verified without it is now known. A
     * new entry pointing at the override's own, which is never changed.
     *
     * @param  array{outcome: string, replaced: string|null}  $result
     */
    private function logSerialUnreadableResolved(User $user, ScanSession $session, Scan $original, Scan $scan, ?ActivityLog $override, string $item, string $serial, array $result): void
    {
        $replaced = $result['replaced'] !== null ? ", replacing {$result['replaced']}" : '';

        ActivityLog::create([
            'organization_id' => $session->organization_id,
            'user_id' => $user->id,
            'subject_type' => $session->getMorphClass(),
            'subject_id' => $session->getKey(),
            'action' => 'serial_unreadable_resolved',
            'description' => "Recorded serial {$serial} for {$item} verified without its serial (scan #{$original->id}) in scan session #{$session->id} for {$session->reference_label}{$replaced}",
            'properties' => [
                'scan_id' => $scan->id,
                'resolves_scan_id' => $original->id,
                'reverses_activity_id' => $override?->id,
                'overridden_by' => $original->user_id,
                'scan_session_id' => $session->id,
                'document' => $session->reference_label,
                'product_id' => $original->product_id,
                'product' => $item,
                'serial' => $serial,
                'outcome' => $result['outcome'],
                'replaced' => $result['replaced'],
            ],
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);
    }

    // ==================== WORKFLOWS ====================

    /**
     * @param  array<string, mixed>  $input
     */
    private function receive(User $user, ScanSession $session, array $input, Scan $scan): void
    {
        [$product, $variant] = $this->productAndVariant($user, $input);
        $quantity = $this->positiveQuantity($input);

        if ($session->reference_type === 'purchase_order') {
            $this->receiveAgainstPurchaseOrder($user, $session, $product, $variant, $quantity, $scan);

            return;
        }

        // Blind receipt: stock arrives without a purchase order, so it is a
        // manual adjustment, held for approval when the rules say so. It goes
        // into the bin scanned. Only a variant that keeps no stock in bins
        // (none yet, and no product location to start one) may come in
        // without one, and then, as on the adjustment screen, only for users
        // not restricted to warehouses.
        if ($variant === null || ! empty($input['location_id']) || VariantBins::binned($product, $variant)) {
            $locationId = $this->requiredLocationId($user, $input, 'location_id');
        } else {
            $locationId = null;
            $this->warehouseAccess->authorizeLocation($user, null);
        }

        $result = $this->approvals->submitStockAdjustment(
            user: $user,
            product: $product,
            variant: $variant,
            quantity: $quantity,
            type: 'manual',
            reason: __('Received by scan without a purchase order'),
            notes: __('Scan station session #:session', ['session' => $session->id]),
            locationId: $locationId,
        );

        $this->fillAdjustmentResult($scan, 'receive_blind', $product, $variant, $locationId, $quantity, $result);
    }

    private function receiveAgainstPurchaseOrder(User $user, ScanSession $session, Product $product, ?ProductVariant $variant, int $quantity, Scan $scan): void
    {
        $po = PurchaseOrder::withoutGlobalScopes()
            ->where('organization_id', $user->organization_id)
            ->findOrFail($session->reference_id);

        $lines = PurchaseOrderItem::query()
            ->where('purchase_order_id', $po->id)
            ->where('product_id', $product->id)
            ->where('product_variant_id', $variant?->id)
            ->orderBy('id')
            ->get();

        if ($lines->isEmpty()) {
            throw StationRefusal::because(':item is not on :po.', ['item' => $this->label($product, $variant), 'po' => $po->po_number]);
        }

        $line = $lines->first(fn (PurchaseOrderItem $l) => $l->remaining_quantity > 0);
        if ($line === null) {
            throw StationRefusal::because(':item on :po is already fully received.', ['item' => $this->label($product, $variant), 'po' => $po->po_number]);
        }

        if ($quantity > $line->remaining_quantity) {
            throw StationRefusal::because('Only :remaining left to receive for :item.', ['remaining' => $line->remaining_quantity, 'item' => $this->label($product, $variant)]);
        }

        // The check above read the line without a lock; another receipt (the
        // core PO screen, a second station) can take part or all of it before
        // core locks the PO. Record what core actually booked.
        try {
            $booked = $this->purchaseOrders->receiveLines($po, $user, [['id' => $line->id, 'quantity_to_receive' => $quantity]]);
        } catch (InvalidStateException) {
            if ($line->fresh()?->remaining_quantity === 0) {
                throw StationRefusal::because(':item on :po is already fully received.', ['item' => $this->label($product, $variant), 'po' => $po->po_number]);
            }
            throw StationRefusal::because(':po cannot receive items (it must be sent or partly received).', ['po' => $po->po_number]);
        }

        $receipt = collect($booked)->firstWhere('item_id', $line->id);
        $received = $receipt === null ? 0 : (int) $receipt['quantity'];
        if ($receipt === null || $received <= 0) {
            throw StationRefusal::because(':item on :po is already fully received.', ['item' => $this->label($product, $variant), 'po' => $po->po_number]);
        }

        // Name the bin core booked into: the line's own receiving location
        // when it has one, otherwise the product's.
        $location = $variant === null && $receipt['location_id'] !== null
            ? ProductLocation::withoutGlobalScopes()->withTrashed()->find($receipt['location_id'])
            : null;

        $replace = ['qty' => $received, 'item' => $this->label($product, $variant), 'po' => $po->po_number];
        if ($location) {
            $replace['location'] = $location->code ?: $location->name;
        }
        if ($received < $quantity) {
            $replace['scanned'] = $quantity;
            $message = $location
                ? __('Received :qty of :scanned x :item on :po into :location. The rest was already received.', $replace)
                : __('Received :qty of :scanned x :item on :po. The rest was already received.', $replace);
        } else {
            $message = $location
                ? __('Received :qty x :item on :po into :location.', $replace)
                : __('Received :qty x :item on :po.', $replace);
        }

        $scan->forceFill([
            'action' => 'receive_po',
            'outcome' => Scan::APPLIED,
            'product_id' => $product->id,
            'product_variant_id' => $variant?->id,
            'location_id' => $location?->id,
            'quantity' => $received,
            'effect_type' => 'stock_adjustment',
            'effect_id' => $receipt['stock_adjustment_id'],
            // Core has no "un-receive": a mistaken receipt is corrected with
            // an adjustment, which keeps the PO's received quantities honest.
            'undo_data' => null,
            'message' => $message,
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function adjust(User $user, array $input, Scan $scan): void
    {
        [$product, $variant] = $this->productAndVariant($user, $input);

        $quantity = (int) ($input['quantity'] ?? 0);
        if ($quantity === 0 || abs($quantity) > self::MAX_QUANTITY) {
            throw StationRefusal::because('Enter a quantity between 1 and 99999.');
        }

        $type = (string) ($input['type'] ?? 'manual');
        if (! in_array($type, Commands::REASONS, true)) {
            throw StationRefusal::because('Choose an adjustment reason.');
        }

        $locationId = empty($input['location_id']) ? null : $this->locationId($user, (int) $input['location_id']);

        // Same rule as the core adjustment form: a restricted user changes
        // stock only in a bin of one of their warehouses.
        $this->warehouseAccess->authorizeLocation($user, $locationId);

        $reason = trim((string) ($input['reason'] ?? ''));

        $result = $this->approvals->submitStockAdjustment(
            user: $user,
            product: $product,
            variant: $variant,
            quantity: $quantity,
            type: $type,
            reason: $reason !== '' ? mb_substr($reason, 0, 255) : __('Scan station adjustment'),
            notes: __('Scan station session #:session', ['session' => $scan->scan_session_id]),
            locationId: $locationId,
        );

        $this->fillAdjustmentResult($scan, 'adjust', $product, $variant, $locationId, $quantity, $result);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function move(User $user, array $input, Scan $scan): void
    {
        [$product, $variant] = $this->productAndVariant($user, $input);
        if ($variant === null && $product->stocksOnVariants()) {
            throw StationRefusal::because(':item is sold by variant. Scan the variant to move it.', ['item' => $this->label($product, null)]);
        }

        $quantity = $this->positiveQuantity($input);
        $from = $this->requiredLocationId($user, $input, 'location_id');
        $to = $this->requiredLocationId($user, $input, 'to_location_id', authorize: false);

        if ($from === $to) {
            throw StationRefusal::because('The destination is the same as the source.');
        }

        $transfer = $this->transferAndMaybeComplete($user, $product, $variant, $from, $to, $quantity);

        $held = $transfer->approval_status === StockTransfer::APPROVAL_PENDING && ! $transfer->isReview();
        $replace = [
            'qty' => $quantity,
            'item' => $this->label($product, $variant),
            'from' => $this->locationLabel($from),
            'to' => $this->locationLabel($to),
            'transfer' => $transfer->transfer_number,
        ];

        $scan->forceFill([
            'action' => 'move',
            'outcome' => $held ? Scan::HELD : Scan::APPLIED,
            'product_id' => $product->id,
            'product_variant_id' => $variant?->id,
            'location_id' => $from,
            'to_location_id' => $to,
            'quantity' => $quantity,
            'effect_type' => 'stock_transfer',
            'effect_id' => $transfer->id,
            'undo_data' => ['kind' => $held ? 'cancel_transfer' : 'reverse_move'],
            'message' => match (true) {
                $held => __('Move of :qty x :item from :from to :to is waiting for approval (:transfer). It is booked when approved.', $replace),
                $transfer->isReview() => __('Moved :qty x :item from :from to :to (:transfer). It is waiting for review.', $replace),
                default => __('Moved :qty x :item from :from to :to (:transfer).', $replace),
            },
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function pick(User $user, ScanSession $session, array $input, Scan $scan): void
    {
        [$product, $variant] = $this->productAndVariant($user, $input);
        [$serial, $batch] = $this->trackedUnits->scannedUnit($user, $product, $input);
        $quantity = $this->positiveQuantity($input);
        $locationId = $this->requiredLocationId($user, $input, 'location_id');

        // Serialize every picker of this order on the order row, so two
        // sessions can never pick the same remaining units twice.
        $order = Order::withoutGlobalScopes()
            ->where('organization_id', $user->organization_id)
            ->whereKey($session->reference_id)
            ->lockForUpdate()
            ->firstOrFail();

        $this->assertPickable($order);

        $lockedSession = ScanSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
        if (! $lockedSession->isOpen()) {
            throw StationRefusal::because('This session is closed. Start a new one.');
        }

        $remaining = $this->shipments->remainingQuantities($order);
        $pickedElsewhere = $this->pickedInOtherSessions($order, $session);

        $items = OrderItem::where('order_id', $order->id)
            ->where('product_id', $product->id)
            ->where('product_variant_id', $variant?->id)
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            throw StationRefusal::because(':item is not on :order.', ['item' => $this->label($product, $variant), 'order' => $order->order_number]);
        }

        // A serial- or batch-tracked line records the unit picked; variant
        // and kit lines hold no tracked units in core and pick as before.
        $tracking = $this->trackedUnits->tracking($items->first());
        if ($tracking === 'serial') {
            if ($serial === null) {
                throw StationRefusal::because('Scan the serial number of :item.', ['item' => $this->label($product, $variant)]);
            }
            if ($quantity !== 1) {
                throw StationRefusal::because('Scan serials one at a time.');
            }
        }
        if ($tracking === 'batch' && $batch === null) {
            throw StationRefusal::because('Scan the batch number of :item.', ['item' => $this->label($product, $variant)]);
        }

        $lines = ScanSessionLine::where('scan_session_id', $session->id)->get()->keyBy('line_key');

        $room = [];
        foreach ($items as $item) {
            $already = (int) ($lines->get('item:'.$item->id)?->quantity ?? 0);
            $available = ($remaining[$item->id] ?? 0) - ($pickedElsewhere[$item->id] ?? 0) - $already;
            if ($available > 0) {
                $room[$item->id] = $available;
            }
        }

        $plan = [];
        $left = $quantity;
        if ($tracking === 'serial' && $room !== []) {
            $line = $this->trackedUnits->checkSerial($user, $session, $order, $items->whereIn('id', array_keys($room))->values(), $serial);
            $plan[$line->id] = 1;
            $left = 0;
        } else {
            foreach ($room as $itemId => $available) {
                $take = min($available, $left);
                $plan[$itemId] = $take;
                $left -= $take;
                if ($left === 0) {
                    break;
                }
            }
        }

        if ($left > 0) {
            throw StationRefusal::because('Only :available left to pick for :item on :order.', [
                'available' => $quantity - $left,
                'item' => $this->label($product, $variant),
                'order' => $order->order_number,
            ]);
        }

        if ($tracking === 'batch') {
            foreach ($plan as $itemId => $take) {
                $this->trackedUnits->checkBatch($user, $session, $order, $items->firstWhere('id', $itemId), $batch, $take);
            }
        }

        $unitIds = [];
        foreach ($plan as $itemId => $take) {
            $line = ScanSessionLine::firstOrCreate(
                ['scan_session_id' => $session->id, 'line_key' => 'item:'.$itemId],
                [
                    'organization_id' => $session->organization_id,
                    'source_id' => $itemId,
                    'product_id' => $product->id,
                    'product_variant_id' => $variant?->id,
                    'label' => $this->label($product, $variant),
                    'expected' => (int) ($remaining[$itemId] ?? 0),
                    'quantity' => 0,
                ],
            );
            $line->forceFill(['quantity' => $line->quantity + $take, 'location_id' => $locationId])->save();

            if ($tracking !== null) {
                $unitIds[] = $this->trackedUnits->record($line, $tracking === 'serial' ? $serial : null, $tracking === 'batch' ? $batch : null, $take)->id;
            }
        }

        $replace = [
            'qty' => $quantity,
            'item' => $this->label($product, $variant),
            'location' => $this->locationLabel($locationId),
            'order' => $order->order_number,
        ];

        $scan->forceFill([
            'action' => 'pick',
            'outcome' => Scan::RECORDED,
            'product_id' => $product->id,
            'product_variant_id' => $variant?->id,
            'location_id' => $locationId,
            'quantity' => $quantity,
            'undo_data' => ['kind' => 'unpick', 'lines' => array_combine(
                array_map(fn ($id) => 'item:'.$id, array_keys($plan)),
                array_values($plan),
            ), 'units' => $unitIds],
            'message' => match ($tracking) {
                'serial' => __('Picked :item serial :serial from :location for :order.', $replace + ['serial' => $serial->serial_number]),
                'batch' => __('Picked :qty x :item from batch :batch at :location for :order.', $replace + ['batch' => $batch->batch_number]),
                default => __('Picked :qty x :item from :location for :order.', $replace),
            },
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function verify(User $user, ScanSession $session, array $input, Scan $scan): void
    {
        [$product, $variant] = $this->productAndVariant($user, $input);
        [$serial, $batch] = $this->trackedUnits->scannedUnit($user, $product, $input);
        $quantity = $this->positiveQuantity($input);
        if ($serial !== null && $quantity !== 1) {
            throw StationRefusal::because('Scan serials one at a time.');
        }

        $locked = ScanSession::whereKey($session->id)->lockForUpdate()->firstOrFail();

        if (! $locked->isOpen()) {
            throw StationRefusal::because('This session is closed. Start a new one.');
        }

        if ($serial !== null && $this->trackedUnits->scannedInSession($session, $serial)) {
            throw StationRefusal::because('Serial :serial was already scanned in this session.', ['serial' => $serial->serial_number]);
        }

        $lines = ScanSessionLine::where('scan_session_id', $session->id)
            ->where('product_id', $product->id)
            ->where('product_variant_id', $variant?->id)
            ->orderBy('id')
            ->get();

        // A unit whose serial label cannot be read: a user with
        // verify_without_serial sends the refused scan again with
        // serial_unreadable, and it is verified at product level.
        $unreadable = false;
        if ($serial === null && $this->verifyNeedsSerial($product, $variant, $lines)) {
            if (! filter_var($input['serial_unreadable'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                throw StationRefusal::coded(StationRefusal::SERIAL_REQUIRED, 'Scan the serial number of :item.', ['item' => $this->label($product, $variant)]);
            }

            if (! $user->hasPermission(Permission::VERIFY_WITHOUT_SERIAL)) {
                throw StationRefusal::because('You may not verify without the serial.');
            }

            // One unit per override, as serials are scanned one at a time.
            if ($quantity !== 1) {
                throw StationRefusal::because('Scan serials one at a time.');
            }

            $unreadable = true;
        }

        $extra = $lines->isEmpty();
        $line = $lines->first(fn (ScanSessionLine $l) => $l->quantity < $l->expected) ?? $lines->last();

        if ($line === null) {
            $line = ScanSessionLine::create([
                'organization_id' => $session->organization_id,
                'scan_session_id' => $session->id,
                'line_key' => 'extra:'.$product->id.':'.($variant?->id ?? 0),
                'product_id' => $product->id,
                'product_variant_id' => $variant?->id,
                'label' => $this->label($product, $variant),
                'expected' => 0,
                'quantity' => 0,
            ]);
        }

        $line->forceFill(['quantity' => $line->quantity + $quantity])->save();

        // A scanned serial or batch is flagged here when it is allocated to no
        // line of the order. On a shipment, a serial is also flagged when a
        // station pick put it into another shipment of the order that is not
        // cancelled; units of shipments created outside the station are not
        // known, so those pass. The summary also compares each batch's total
        // with what is recorded.
        $units = [];
        $foreign = false;
        $elsewhere = null;
        $free = null;
        if ($serial !== null || $batch !== null) {
            $units[] = $this->trackedUnits->record($line, $serial, $batch, $quantity)->id;
            $orderId = $this->trackedUnits->orderIdFor($session);
            $foreign = ! $extra && $orderId !== null && ! $this->trackedUnits->allocatedToOrder($orderId, $serial, $batch);

            if (! $extra && ! $foreign && $serial !== null && $session->reference_type === 'shipment') {
                $elsewhere = $this->trackedUnits->pickedShipmentFor($session, $serial, $orderId);
            }

            // A free serial can be recorded on its line on Done (Record
            // scanned serials); nothing changes now.
            if ($foreign && $serial !== null) {
                $free = $this->trackedUnits->freeSerial($session, $this->trackedUnits->orderItemForLine($line->line_key, $line->source_id), $serial);
            }
        }

        $over = $line->quantity > $line->expected;
        $item = $this->label($product, $variant);

        // The override's log entry is written in this transaction, before the
        // scan row is saved, so the scan keeps its id: undoing the scan and
        // recording the unit's serial later both point at that entry.
        $override = $unreadable ? $this->logSerialUnreadable($user, $session, $scan, $product, $item, $quantity) : null;

        $scan->forceFill([
            'action' => 'verify',
            'outcome' => Scan::RECORDED,
            'product_id' => $product->id,
            'product_variant_id' => $variant?->id,
            'quantity' => $quantity,
            'undo_data' => ['kind' => 'unverify', 'lines' => [$line->line_key => $quantity], 'units' => $units]
                + ($override !== null ? ['unreadable' => true, 'activity_id' => $override->id] : []),
            'message' => match (true) {
                $extra => __(':item is not on :document.', ['item' => $item, 'document' => $session->reference_label]),
                $foreign && $serial !== null => __('Serial :serial is not allocated to :document.', ['serial' => $serial->serial_number, 'document' => $session->reference_label])
                    .match (true) {
                        $free === null => '',
                        $free['recordable'] => ' '.__('It is free: record it on Done.'),
                        default => ' '.$free['reason'],
                    },
                $foreign => __('Batch :batch is not allocated to :document.', ['batch' => $batch->batch_number, 'document' => $session->reference_label]),
                $elsewhere !== null => __('Serial :serial belongs to :shipment, not :document.', ['serial' => $serial->serial_number, 'shipment' => $elsewhere['number'], 'document' => $session->reference_label]),
                $over => __('Too many: :item scanned :scanned, expected :expected.', ['item' => $item, 'scanned' => $line->quantity, 'expected' => $line->expected]),
                $unreadable => __(':item verified without its serial (unreadable).', ['item' => $item]),
                default => __(':item: :scanned of :expected.', ['item' => $item, 'scanned' => $line->quantity, 'expected' => $line->expected]),
            },
        ]);
    }

    /**
     * The activity entry an Unreadable override wrote. Scans made since the
     * scan keeps its id read it directly; older ones fall back to the
     * session's serial_unreadable entries, matched on the scan id they name.
     */
    private function overrideEntry(ScanSession $session, Scan $override): ?ActivityLog
    {
        $entries = ActivityLog::where('organization_id', $session->organization_id)
            ->where('action', 'serial_unreadable')
            ->where('subject_type', $session->getMorphClass())
            ->where('subject_id', $session->getKey());

        $id = (int) ($override->undo_data['activity_id'] ?? 0);
        if ($id > 0) {
            $entry = (clone $entries)->whereKey($id)->first();
            if ($entry !== null) {
                return $entry;
            }
        }

        return $entries->get()->first(fn (ActivityLog $entry) => (int) ($entry->properties['scan_id'] ?? 0) === $override->id);
    }

    /**
     * Record that a unit verified without its serial was undone. A new entry
     * pointing at the override's own, which is never changed, so the log
     * shows both who verified it without the serial and who took it back.
     */
    private function logSerialUnreadableUndone(User $user, ScanSession $session, Scan $original, Scan $scan): void
    {
        $override = $this->overrideEntry($session, $original);
        $item = $this->overrideItem($override, $original);

        ActivityLog::create([
            'organization_id' => $session->organization_id,
            'user_id' => $user->id,
            'subject_type' => $session->getMorphClass(),
            'subject_id' => $session->getKey(),
            'action' => 'serial_unreadable_undone',
            'description' => "Undid scan #{$original->id}: {$item} verified without its serial in scan session #{$session->id} for {$session->reference_label}",
            'properties' => [
                'scan_id' => $scan->id,
                'undo_of_scan_id' => $original->id,
                'reverses_activity_id' => $override?->id,
                'overridden_by' => $original->user_id,
                'scan_session_id' => $session->id,
                'document' => $session->reference_label,
                'product_id' => $original->product_id,
                'product' => $item,
                'quantity' => (int) $original->quantity,
            ],
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);
    }

    /**
     * The unit an override verified, as the station showed it: from the
     * override's entry, else from the scan's product.
     */
    private function overrideItem(?ActivityLog $override, Scan $original): string
    {
        $item = (string) ($override?->properties['product'] ?? '');
        if ($item === '' && $original->product_id !== null) {
            $product = Product::withoutGlobalScopes()->find($original->product_id);
            $variant = $original->product_variant_id !== null ? ProductVariant::withoutGlobalScopes()->find($original->product_variant_id) : null;
            $item = $product !== null ? $this->label($product, $variant) : '';
        }

        return $item;
    }

    /**
     * Record in the activity log who verified a unit without its serial, in
     * which session and of which product. Written in the scan's transaction,
     * so a scan that is rolled back leaves no entry; undoing the scan later
     * keeps it and writes its own (logSerialUnreadableUndone), and so does
     * recording the unit's serial later (logSerialUnreadableResolved).
     */
    private function logSerialUnreadable(User $user, ScanSession $session, Scan $scan, Product $product, string $item, int $quantity): ActivityLog
    {
        return ActivityLog::create([
            'organization_id' => $session->organization_id,
            'user_id' => $user->id,
            'subject_type' => $session->getMorphClass(),
            'subject_id' => $session->getKey(),
            'action' => 'serial_unreadable',
            'description' => "Verified {$item} without its serial (unreadable) in scan session #{$session->id} for {$session->reference_label}",
            'properties' => [
                'scan_id' => $scan->id,
                'scan_session_id' => $session->id,
                'document' => $session->reference_label,
                'product_id' => $product->id,
                'product' => $item,
                'quantity' => $quantity,
            ],
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);
    }

    /**
     * Whether a verify scan must name the serial: the product is on the
     * document on a line without a variant, that line is serial-tracked as
     * pick records it, and the product does not accept its plain barcode at
     * Verify (Product::requiresSerialAtVerify()). Extras (not on the
     * document) and variant lines are verified by barcode as before.
     *
     * @param  Collection<int, ScanSessionLine>  $lines  the session's lines of the scanned product and variant
     */
    private function verifyNeedsSerial(Product $product, ?ProductVariant $variant, Collection $lines): bool
    {
        if ($variant !== null || ! $product->requiresSerialAtVerify()) {
            return false;
        }

        $line = $lines->first(fn (ScanSessionLine $line) => $line->source_id !== null);
        if ($line === null) {
            return false;
        }

        $item = str_starts_with($line->line_key, 'shipment_item:')
            ? ShipmentItem::find($line->source_id)?->orderItem
            : OrderItem::find($line->source_id);

        return $item !== null && $this->trackedUnits->tracking($item) === 'serial';
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function count(User $user, ScanSession $session, array $input, Scan $scan): void
    {
        [$product, $variant] = $this->productAndVariant($user, $input);

        $reset = filter_var($input['reset'] ?? false, FILTER_VALIDATE_BOOL);
        $quantity = (int) ($input['quantity'] ?? 0);
        if ($quantity < 0 || $quantity > self::MAX_QUANTITY || ($quantity === 0 && ! $reset)) {
            throw StationRefusal::because('Enter a quantity between 1 and 99999.');
        }

        // The audit before its line, the order core's recordCount() and
        // complete() lock them in, so a count here cannot deadlock with them.
        $audit = StockAudit::withoutGlobalScopes()
            ->where('organization_id', $user->organization_id)
            ->lockForUpdate()
            ->findOrFail($session->reference_id);

        $item = StockAuditItem::query()
            ->where('stock_audit_id', $audit->id)
            ->where('product_id', $product->id)
            ->where('product_variant_id', $variant?->id)
            ->lockForUpdate()
            ->first();

        if ($item === null) {
            throw StationRefusal::because(':item is not part of :audit.', ['item' => $this->label($product, $variant), 'audit' => $audit->audit_number]);
        }

        $previous = $item->counted_quantity;
        $counted = ($reset ? 0 : (int) ($previous ?? 0)) + $quantity;

        try {
            $this->audits->recordCount($audit, $item, $user, $counted);
        } catch (InvalidStateException) {
            throw StationRefusal::because(':audit is not in progress.', ['audit' => $audit->audit_number]);
        }

        $line = ScanSessionLine::firstOrCreate(
            ['scan_session_id' => $session->id, 'line_key' => 'audit_item:'.$item->id],
            [
                'organization_id' => $session->organization_id,
                'source_id' => $item->id,
                'product_id' => $product->id,
                'product_variant_id' => $variant?->id,
                'label' => $this->label($product, $variant),
                'expected' => 0,
                'quantity' => 0,
            ],
        );
        $line->forceFill(['quantity' => $counted])->save();

        $scan->forceFill([
            'action' => $reset ? 'recount' : 'count',
            'outcome' => Scan::APPLIED,
            'product_id' => $product->id,
            'product_variant_id' => $variant?->id,
            'quantity' => $quantity,
            'effect_type' => 'stock_audit_item',
            'effect_id' => $item->id,
            'undo_data' => ['kind' => 'uncount', 'item_id' => $item->id, 'previous' => $previous, 'set_to' => $counted],
            'message' => __(':item counted: :counted (:audit).', ['item' => $this->label($product, $variant), 'counted' => $counted, 'audit' => $audit->audit_number]),
        ]);
    }

    // ==================== UNDO ====================

    private function undoAdjustment(User $user, Scan $original, Scan $scan): void
    {
        $adjustment = StockAdjustment::query()
            ->where('organization_id', $user->organization_id)
            ->findOrFail($original->effect_id);

        $product = $this->productById($user, (int) $adjustment->product_id);
        $variant = $adjustment->product_variant_id
            ? ProductVariant::where('product_id', $product->id)->findOrFail($adjustment->product_variant_id)
            : null;

        $this->warehouseAccess->authorizeLocation($user, $adjustment->location_id);

        $result = $this->approvals->submitStockAdjustment(
            user: $user,
            product: $product,
            variant: $variant,
            quantity: -1 * (int) $adjustment->adjustment_quantity,
            type: 'correction',
            reason: __('Undo of scan station scan #:scan', ['scan' => $original->id]),
            notes: __('Scan station session #:session', ['session' => $original->scan_session_id]),
            locationId: $adjustment->location_id,
        );

        $held = $result instanceof StockAdjustmentRequest;

        $scan->forceFill([
            'outcome' => $held ? Scan::HELD : Scan::APPLIED,
            'effect_type' => $held ? 'stock_adjustment_request' : 'stock_adjustment',
            'effect_id' => $result->id,
            'message' => $this->undoneMessage($original->id, $held),
        ]);
    }

    private function undoMove(User $user, Scan $original, Scan $scan): void
    {
        // Serialize with a review decision, which takes the same lock before
        // it reverses a move: whichever comes second sees the first.
        InventoryWorkflowLock::acquire((int) $user->organization_id);

        // A reviewed move whose review was rejected has been moved back
        // already, by the approver's reversing transfer.
        $moved = $original->effect_type === 'stock_transfer'
            ? StockTransfer::withoutGlobalScopes()->where('organization_id', $user->organization_id)->lockForUpdate()->find($original->effect_id)
            : null;
        if ($moved?->reversal_transfer_id !== null) {
            // A locking read, like the one above: under MySQL's repeatable
            // read a plain read could use an older snapshot that predates a
            // reversal committed while this undo waited for the lock, and
            // name no transfer.
            throw StationRefusal::because('This move was reversed when its review was rejected (:transfer).', [
                'transfer' => StockTransfer::withoutGlobalScopes()->whereKey($moved->reversal_transfer_id)->lockForUpdate()->value('transfer_number'),
            ]);
        }

        $product = $this->productById($user, (int) $original->product_id);
        $variant = $original->product_variant_id === null ? null : $this->variantById($product, (int) $original->product_variant_id);

        $transfer = $this->transferAndMaybeComplete($user, $product, $variant, (int) $original->to_location_id, (int) $original->location_id, $original->quantity);
        $held = $transfer->approval_status === StockTransfer::APPROVAL_PENDING && ! $transfer->isReview();

        // A reviewed move undone here must not be moved back again by
        // rejecting its review (see ApprovalService::decide()).
        if ($moved !== null && $moved->isReview()) {
            $moved->forceFill(['undo_transfer_id' => $transfer->id])->save();
        }

        $scan->forceFill([
            'outcome' => $held ? Scan::HELD : Scan::APPLIED,
            'location_id' => $original->to_location_id,
            'to_location_id' => $original->location_id,
            'effect_type' => 'stock_transfer',
            'effect_id' => $transfer->id,
            'message' => $this->undoneMessage($original->id, $held),
        ]);
    }

    private function undoHeldMove(User $user, Scan $original, Scan $scan): void
    {
        $transfer = StockTransfer::withoutGlobalScopes()
            ->where('organization_id', $user->organization_id)
            ->findOrFail($original->effect_id);

        if ($transfer->status === 'completed') {
            // Approved and completed since the scan: move it back instead.
            $this->undoMove($user, $original, $scan);

            return;
        }

        if ($transfer->status !== 'pending') {
            throw StationRefusal::because('This scan cannot be undone here.');
        }

        $this->transfers->cancel($transfer, $user);

        $scan->forceFill([
            'outcome' => Scan::APPLIED,
            'effect_type' => 'stock_transfer',
            'effect_id' => $transfer->id,
            'message' => $this->undoneMessage($original->id, false),
        ]);
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function undoTally(ScanSession $session, array $plan, Scan $scan): void
    {
        $locked = ScanSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
        if (! $locked->isOpen()) {
            throw StationRefusal::because('This session is closed. Start a new one.');
        }

        foreach ((array) ($plan['lines'] ?? []) as $key => $quantity) {
            $line = ScanSessionLine::where('scan_session_id', $session->id)->where('line_key', $key)->first();
            if ($line !== null) {
                $line->forceFill(['quantity' => max(0, $line->quantity - (int) $quantity)])->save();
            }
        }

        // The serials and batches the scan recorded go with it.
        $unitIds = array_map('intval', (array) ($plan['units'] ?? []));
        if ($unitIds !== []) {
            ScanSessionUnit::whereIn('id', $unitIds)
                ->whereIn('scan_session_line_id', ScanSessionLine::where('scan_session_id', $session->id)->select('id'))
                ->delete();
        }

        $scan->forceFill([
            'outcome' => Scan::RECORDED,
            'message' => $this->undoneMessage((int) $scan->undo_of_id, false),
        ]);
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function undoCount(User $user, ScanSession $session, array $plan, Scan $scan): void
    {
        // The audit before its line, as in count().
        $auditId = StockAuditItem::query()->whereKey((int) $plan['item_id'])->value('stock_audit_id')
            ?? throw StationRefusal::because('This scan cannot be undone here.');
        $audit = StockAudit::withoutGlobalScopes()
            ->where('organization_id', $user->organization_id)
            ->lockForUpdate()
            ->findOrFail($auditId);
        $item = StockAuditItem::query()->where('stock_audit_id', $audit->id)->lockForUpdate()->findOrFail((int) $plan['item_id']);

        if ($plan['previous'] === null) {
            // Core has no "uncount": recording 0 would book the whole line as
            // missing at completion. The operator recounts instead.
            throw StationRefusal::because('This was the first count of the line. Use Recount and scan the right quantity.');
        }

        if ($item->counted_quantity !== (int) $plan['set_to']) {
            throw StationRefusal::because('The count changed since this scan. Recount the line instead.');
        }

        try {
            $this->audits->recordCount($audit, $item, $user, (int) $plan['previous']);
        } catch (InvalidStateException) {
            throw StationRefusal::because(':audit is not in progress.', ['audit' => $audit->audit_number]);
        }

        ScanSessionLine::where('scan_session_id', $session->id)
            ->where('line_key', 'audit_item:'.$item->id)
            ->update(['quantity' => (int) $plan['previous']]);

        $scan->forceFill([
            'outcome' => Scan::APPLIED,
            'effect_type' => 'stock_audit_item',
            'effect_id' => $item->id,
            'message' => $this->undoneMessage((int) $scan->undo_of_id, false),
        ]);
    }

    private function undoneMessage(int $scanId, bool $held): string
    {
        return $held
            ? __('Undo of scan #:scan sent for approval.', ['scan' => $scanId])
            : __('Scan #:scan undone.', ['scan' => $scanId]);
    }

    // ==================== HAND-OFF AND RESULTS ====================

    /**
     * Hand a pick session's units to a new pending shipment. The caller holds
     * the order row lock, then the session lock.
     */
    private function handOffPicks(User $user, ScanSession $session, Order $order): void
    {
        // The order may have been cancelled, shipped or sent for approval
        // since the units were picked.
        $this->assertPickable($order);

        $picked = ScanSessionLine::where('scan_session_id', $session->id)
            ->where('quantity', '>', 0)
            ->whereNotNull('source_id')
            ->orderBy('id')
            ->get();

        // Units picked against an order line that is gone (the order's lines
        // were replaced since) have nowhere to go. Say so, rather than let
        // the hand-off refuse each one by its internal line id.
        $current = OrderItem::where('order_id', $order->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($picked->contains(fn (ScanSessionLine $line) => ! in_array((int) $line->source_id, $current, true))) {
            throw StationRefusal::because('This order changed while it was being picked. Cancel this pick and start again.');
        }

        $items = $picked
            ->map(fn (ScanSessionLine $line) => ['order_item_id' => $line->source_id, 'quantity' => $line->quantity])
            ->values()
            ->all();

        if ($items === []) {
            throw StationRefusal::because('Nothing has been picked yet.');
        }

        $this->pickCompleting($user, $session, $order);

        // A pending manual shipment: packing, labels and shipping stay on the
        // core shipment screens. Shipping never touches stock.
        $shipment = $this->shipments->create($order, [
            'carrier' => 'manual',
            'items' => $items,
            'notify_customer' => false,
        ], $user);

        $session->shipment_id = $shipment->id;
        $session->summary = ['shipment_id' => $shipment->id, 'units' => array_sum(array_column($items, 'quantity'))];
    }

    /**
     * Runs inside the completion transaction of a pick session, after the
     * order and session rows are locked and before its shipment is created.
     * Throwing here (a StationRefusal) rolls the whole completion back.
     *
     * Writes the scanned serials and batches to the order lines: each is
     * checked again under locks, then confirmed, swapped, moved or assigned.
     */
    protected function pickCompleting(User $user, ScanSession $session, Order $order): void
    {
        $this->trackedUnits->complete($user, $session, $order);
    }

    /**
     * @return array<string, mixed>
     */
    public function verificationSummary(ScanSession $session): array
    {
        $short = [];
        $over = [];
        $extra = [];

        foreach (ScanSessionLine::where('scan_session_id', $session->id)->orderBy('id')->get() as $line) {
            $row = ['label' => $line->label, 'expected' => $line->expected, 'scanned' => $line->quantity];

            if ($line->expected === 0 && $line->quantity > 0) {
                $extra[] = $row;
            } elseif ($line->quantity < $line->expected) {
                $short[] = $row;
            } elseif ($line->quantity > $line->expected) {
                $over[] = $row;
            }
        }

        $mismatched = $this->trackedUnits->mismatchedUnits($session);

        return [
            'result' => $short === [] && $over === [] && $extra === [] && $mismatched === [] ? 'match' : 'mismatch',
            'short' => $short,
            'over' => $over,
            'extra' => $extra,
            'mismatched_units' => $mismatched,
            'without_serial' => $this->verifiedWithoutSerial($session),
        ];
    }

    /**
     * Units verified without their serial (unreadable), not undone and whose
     * serial was not recorded since, per line. They do not make the session a mismatch, but the summary names
     * them so the result does not read as if every serial was checked.
     *
     * @return list<array{label: string, count: int}>
     */
    private function verifiedWithoutSerial(ScanSession $session): array
    {
        $counts = [];
        $scans = Scan::where('scan_session_id', $session->id)
            ->where('action', 'verify')
            ->where('outcome', Scan::RECORDED)
            ->whereNull('undone_at')
            ->orderBy('id')
            ->get(['id', 'undo_data']);

        // Units whose serial was recorded later (resolveUnreadable()).
        $resolved = Scan::where('scan_session_id', $session->id)
            ->where('action', 'resolve_serial')
            ->where('outcome', '!=', Scan::REFUSED)
            ->where('effect_type', 'scan')
            ->pluck('effect_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($scans as $scan) {
            if (! ($scan->undo_data['unreadable'] ?? false) || in_array($scan->id, $resolved, true)) {
                continue;
            }
            foreach ($scan->undo_data['lines'] ?? [] as $key => $quantity) {
                $counts[$key] = ($counts[$key] ?? 0) + (int) $quantity;
            }
        }

        if ($counts === []) {
            return [];
        }

        $rows = [];
        foreach (ScanSessionLine::where('scan_session_id', $session->id)->whereIn('line_key', array_keys($counts))->orderBy('id')->get() as $line) {
            $rows[] = ['label' => $line->label, 'count' => $counts[$line->line_key]];
        }

        return $rows;
    }

    // ==================== HELPERS ====================

    /**
     * Claim the client id, run the work in one transaction, and return the
     * first result for any repeat of the same id.
     *
     * @param  array<string, mixed>  $input
     * @param  \Closure(Scan): void  $work
     * @return array{scan: Scan, duplicate: bool}
     */
    private function once(User $user, ScanSession $session, string $clientId, string $workflow, array $input, \Closure $work): array
    {
        $organizationId = (int) $user->organization_id;

        $existing = $this->existingFor($user, $clientId);
        if ($existing !== null) {
            return ['scan' => $existing, 'duplicate' => true];
        }

        $base = [
            'organization_id' => $organizationId,
            'scan_session_id' => $session->id,
            'user_id' => $user->id,
            'client_id' => $clientId,
            'workflow' => $workflow,
            'code' => isset($input['code']) ? mb_substr((string) $input['code'], 0, 255) : null,
        ];

        try {
            $scan = DB::transaction(function () use ($base, $work) {
                // Claim first: a concurrent duplicate blocks on this unique
                // key and fails once we commit, rolling its own work back.
                $scan = Scan::create($base + ['action' => 'pending', 'outcome' => Scan::REFUSED]);
                $work($scan);
                $scan->save();

                return $scan;
            });

            return ['scan' => $scan, 'duplicate' => false];
        } catch (UniqueConstraintViolationException $e) {
            // The user's own concurrent retry; a colleague's key is refused.
            $existing = $this->existingFor($user, $clientId);
            if ($existing !== null) {
                return ['scan' => $existing, 'duplicate' => true];
            }

            throw $e;
        } catch (StationRefusal|InsufficientStockException|ApprovalException|InvalidStateException|ShippingException $e) {
            // Nothing was applied (the transaction rolled back). Remember the
            // refusal under the same client id so a retry gets the same answer.
            // In its own transaction (a savepoint inside a caller's): on
            // PostgreSQL a failed insert aborts the enclosing transaction, and
            // the lookup in the catch must still be able to run.
            try {
                $scan = DB::transaction(fn () => Scan::create($base + [
                    'action' => $input['action'] ?? (isset($input['undo']) ? 'undo' : $workflow),
                    'outcome' => Scan::REFUSED,
                    'product_id' => isset($input['product_id']) ? (int) $input['product_id'] : null,
                    'quantity' => (int) ($input['quantity'] ?? 0),
                    'message' => mb_substr($e->getMessage(), 0, 500),
                    'refusal_code' => $e instanceof StationRefusal ? $e->refusalCode : null,
                ]));
            } catch (UniqueConstraintViolationException) {
                $scan = $this->existingFor($user, $clientId);
            }

            return ['scan' => $scan, 'duplicate' => false];
        }
    }

    private function existing(int $organizationId, string $clientId): ?Scan
    {
        return Scan::forOrganization($organizationId)->where('client_id', $clientId)->first();
    }

    /**
     * The user's own earlier scan under this client id. The key is unique
     * per organization, so one a colleague already used is refused rather
     * than answered with their scan.
     */
    private function existingFor(User $user, string $clientId): ?Scan
    {
        $scan = $this->existing((int) $user->organization_id, $clientId);

        if ($scan !== null && (int) $scan->user_id !== (int) $user->id) {
            throw StationRefusal::because('This scan could not be sent. Scan it again.');
        }

        return $scan;
    }

    private function transferAndMaybeComplete(User $user, Product $product, ?ProductVariant $variant, int $from, int $to, int $quantity): StockTransfer
    {
        // A variant line moves the variant's own bins (core's transfer does
        // the rest, as on the stock transfer screen).
        $transfer = $this->transfers->create((int) $user->organization_id, $user, [
            'from_location_id' => $from,
            'to_location_id' => $to,
            'notes' => __('Moved at the scan station'),
            'items' => [['product_id' => $product->id, 'product_variant_id' => $variant?->id, 'quantity' => $quantity]],
        ], StockTransfer::ORIGIN_STATION);

        if ($transfer->approval_status === StockTransfer::APPROVAL_PENDING) {
            // The goods have already moved on the floor, so approving the
            // transfer books it (see ApprovalService::decide()).
            $transfer->forceFill(['complete_on_approval' => true])->save();

            return $transfer;
        }

        $transfer = $this->transfers->complete($transfer, $user);

        // Review-after mode: booked now, reviewed afterwards. In this scan's
        // transaction, so a move is never booked without its review.
        return $this->approvals->raiseTransferReview($transfer, $user);
    }

    private function fillAdjustmentResult(Scan $scan, string $action, Product $product, ?ProductVariant $variant, ?int $locationId, int $quantity, StockAdjustment|StockAdjustmentRequest $result): void
    {
        $held = $result instanceof StockAdjustmentRequest;
        $item = $this->label($product, $variant);
        $signed = ($quantity > 0 ? '+' : '').$quantity;

        $scan->forceFill([
            'action' => $action,
            'outcome' => $held ? Scan::HELD : Scan::APPLIED,
            'product_id' => $product->id,
            'product_variant_id' => $variant?->id,
            'location_id' => $locationId,
            'quantity' => $quantity,
            'effect_type' => $held ? 'stock_adjustment_request' : 'stock_adjustment',
            'effect_id' => $result->id,
            // A held request is decided by an approver; it cannot be undone here.
            'undo_data' => $held ? null : ['kind' => 'reverse_adjustment'],
            'message' => match (true) {
                $held => __('Sent for approval: :qty x :item. Stock changes once it is approved.', ['qty' => $signed, 'item' => $item]),
                $action === 'receive_blind' && $locationId !== null => __('Received :qty x :item into :location.', ['qty' => $quantity, 'item' => $item, 'location' => $this->locationLabel($locationId)]),
                $action === 'receive_blind' => __('Received :qty x :item.', ['qty' => $quantity, 'item' => $item]),
                default => __('Adjusted :item by :qty. On hand: :stock.', ['qty' => $signed, 'item' => $item, 'stock' => $variant?->stock ?? $product->stock]),
            },
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: Product, 1: ProductVariant|null}
     */
    private function productAndVariant(User $user, array $input): array
    {
        if (empty($input['product_id'])) {
            throw StationRefusal::because('Scan a product first.');
        }

        $product = $this->productById($user, (int) $input['product_id']);

        $variant = empty($input['variant_id']) ? null : $this->variantById($product, (int) $input['variant_id']);

        return [$product, $variant];
    }

    private function variantById(Product $product, int $id): ProductVariant
    {
        $variant = ProductVariant::withoutGlobalScopes()
            ->where('product_id', $product->id)
            ->whereNull('deleted_at')
            ->find($id);

        if ($variant === null) {
            throw StationRefusal::because('Scan a product first.');
        }

        return $variant;
    }

    private function productById(User $user, int $id): Product
    {
        $product = Product::withoutGlobalScopes()
            ->where('organization_id', $user->organization_id)
            ->whereNull('deleted_at')
            ->find($id);

        if ($product === null) {
            throw StationRefusal::because('Scan a product first.');
        }

        return $product;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function positiveQuantity(array $input): int
    {
        $quantity = (int) ($input['quantity'] ?? 0);

        if ($quantity < 1 || $quantity > self::MAX_QUANTITY) {
            throw StationRefusal::because('Enter a quantity between 1 and 99999.');
        }

        return $quantity;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function requiredLocationId(User $user, array $input, string $key, bool $authorize = true): int
    {
        if (empty($input[$key])) {
            throw StationRefusal::because($key === 'to_location_id' ? 'Scan the destination location.' : 'Scan a location.');
        }

        $id = $this->locationId($user, (int) $input[$key]);

        if ($authorize) {
            $this->warehouseAccess->authorizeLocation($user, $id);
        }

        return $id;
    }

    private function locationId(User $user, int $id): int
    {
        $location = ProductLocation::withoutGlobalScopes()
            ->where('organization_id', $user->organization_id)
            ->whereNull('deleted_at')
            ->find($id);

        if ($location === null) {
            throw StationRefusal::because('Scan a location.');
        }

        return $location->id;
    }

    private function locationLabel(?int $id): string
    {
        if ($id === null) {
            return '';
        }

        $location = ProductLocation::withoutGlobalScopes()->find($id);

        return $location ? ($location->code ?: $location->name) : '#'.$id;
    }

    private function label(Product $product, ?ProductVariant $variant): string
    {
        return $variant ? ($variant->sku ?: $product->sku).' '.$variant->title : (string) $product->sku;
    }

    private function assertOwnSession(User $user, ScanSession $session): void
    {
        if ($session->organization_id !== (int) $user->organization_id || $session->user_id !== $user->id) {
            throw new AuthorizationException(__('This session belongs to another user.'));
        }
    }

    /**
     * The same admin rule as undoing another user's scan.
     *
     * @throws AuthorizationException
     */
    private function assertAdminOfSession(User $user, ScanSession $session): void
    {
        if ($session->organization_id !== (int) $user->organization_id || ! $user->isAdmin()) {
            throw new AuthorizationException(__('Only the person who started it, or an admin, can cancel this session.'));
        }
    }

    /**
     * @throws AuthorizationException
     */
    private function authorizeWorkflow(User $user, string $workflow, ?string $documentType): void
    {
        if (! StationPermissions::allows($user, $workflow, $documentType)) {
            throw new AuthorizationException(__('You do not have permission for this workflow.'));
        }
    }

    /**
     * Resolve and check the document a session works against.
     *
     * @return array{type: string|null, id: int|null, label: string|null, model: mixed}
     */
    private function reference(User $user, string $workflow, ?string $type, ?int $id): array
    {
        $none = ['type' => null, 'id' => null, 'label' => null, 'model' => null];
        $organizationId = (int) $user->organization_id;

        $required = match ($workflow) {
            'pick' => ['order'],
            'verify' => ['order', 'shipment'],
            'count' => ['stock_audit'],
            'receive' => ['purchase_order', null],
            default => [null],
        };

        if (! in_array($type, $required, true) || ($type !== null && $id === null)) {
            throw StationRefusal::because(match ($workflow) {
                'pick' => 'Scan an order to pick.',
                'verify' => 'Scan an order or a shipment to verify.',
                'count' => 'Scan a stock audit number.',
                'receive' => 'Scan a purchase order, or receive without one.',
                default => 'This workflow does not use a document.',
            });
        }

        if ($type === null) {
            return $none;
        }

        switch ($type) {
            case 'purchase_order':
                $po = PurchaseOrder::withoutGlobalScopes()->where('organization_id', $organizationId)->whereNull('deleted_at')->find($id)
                    ?? throw StationRefusal::because('That document was not found.');
                if (! $po->canReceiveItems()) {
                    throw StationRefusal::because(':po cannot receive items (it must be sent or partly received).', ['po' => $po->po_number]);
                }

                return ['type' => $type, 'id' => $po->id, 'label' => $po->po_number, 'model' => $po];

            case 'order':
                $order = Order::withoutGlobalScopes()->where('organization_id', $organizationId)->whereNull('deleted_at')->find($id)
                    ?? throw StationRefusal::because('That document was not found.');
                $this->authorizeDocument($user, $order);
                // Whether a pick may start on it is checked by open(), after
                // looking for the user's open session on it.
                if ($workflow === 'verify') {
                    $this->assertVerifiable($order);
                }

                return ['type' => $type, 'id' => $order->id, 'label' => $order->order_number, 'model' => $order];

            case 'shipment':
                $shipment = Shipment::withoutGlobalScopes()->where('organization_id', $organizationId)->find($id)
                    ?? throw StationRefusal::because('That document was not found.');
                $this->authorizeDocument($user, $shipment);
                if ($workflow === 'verify') {
                    $this->assertVerifiable($shipment);
                }

                return ['type' => $type, 'id' => $shipment->id, 'label' => ScanResolver::SHIPMENT_PREFIX.$shipment->id, 'model' => $shipment];

            case 'stock_audit':
                $audit = StockAudit::withoutGlobalScopes()->where('organization_id', $organizationId)->find($id)
                    ?? throw StationRefusal::because('That document was not found.');
                $this->authorizeDocument($user, $audit);
                if ($audit->status !== 'in_progress') {
                    throw $audit->status === 'draft'
                        ? StationRefusal::because(':audit has not been started. Start it on the stock audit page first.', ['audit' => $audit->audit_number])
                        : StationRefusal::because(':audit is not in progress.', ['audit' => $audit->audit_number]);
                }

                return ['type' => $type, 'id' => $audit->id, 'label' => $audit->audit_number, 'model' => $audit];
        }

        return $none;
    }

    /**
     * The warehouse rule for the document a session works on, the same when
     * the session is opened and on everything done with it after; the
     * resolver hides the same documents (WarehouseAccessService::
     * canAccessDocument()). A purchase order has no warehouse of its own:
     * core checks the bin of each receipt when it books it.
     *
     * @throws AuthorizationException
     */
    private function authorizeDocument(User $user, Order|Shipment|StockAudit|null $document): void
    {
        $this->warehouseAccess->authorizeDocument($user, $document);
    }

    /**
     * The rules open() applies, checked again for an existing session that is
     * shown or used for lookups: the workflow's permissions and the warehouse
     * rule for its document. The user may have lost either since it opened.
     *
     * @throws AuthorizationException
     */
    public function authorizeSession(User $user, ScanSession $session): void
    {
        $this->authorizeWorkflow($user, $session->workflow, $session->reference_type);
        $this->authorizeSessionDocument($user, $session);
    }

    /**
     * Check the warehouse rule again for an existing session's document: the
     * user may have lost access since it was opened. A document that no
     * longer exists counts as one with no warehouse or location.
     *
     * @throws AuthorizationException
     */
    private function authorizeSessionDocument(User $user, ScanSession $session): void
    {
        $model = match ($session->reference_type) {
            'order' => Order::class,
            'shipment' => Shipment::class,
            'stock_audit' => StockAudit::class,
            default => null,
        };

        if ($model === null) {
            return;
        }

        $this->authorizeDocument($user, $model::withoutGlobalScopes()
            ->where('organization_id', $session->organization_id)
            ->find($session->reference_id));
    }

    /**
     * A cancelled or delivered order or shipment (or a shipment of a
     * cancelled order) has nothing left to verify.
     */
    private function assertVerifiable(Order|Shipment $document): void
    {
        $reason = $this->unverifiableStatus($document);

        if ($reason !== null) {
            throw StationRefusal::because(':document is :status and cannot be verified.', [
                'document' => $reason['label'],
                'status' => $reason['status'],
            ]);
        }
    }

    /**
     * @return array{label: string, status: string}|null
     */
    private function unverifiableStatus(Order|Shipment $document): ?array
    {
        if ($document instanceof Order) {
            return in_array($document->status, [OrderStatus::CANCELLED, OrderStatus::DELIVERED], true)
                ? ['label' => (string) $document->order_number, 'status' => $document->status->value]
                : null;
        }

        $label = ScanResolver::SHIPMENT_PREFIX.$document->id;

        if (in_array($document->status, [ShipmentStatus::CANCELLED, ShipmentStatus::DELIVERED], true)) {
            return ['label' => $label, 'status' => $document->status->value];
        }

        $order = Order::withoutGlobalScopes()->find($document->order_id);

        return $order !== null && $order->status === OrderStatus::CANCELLED
            ? ['label' => $label, 'status' => OrderStatus::CANCELLED->value]
            : null;
    }

    /**
     * The document a verify session was opened on, read fresh.
     */
    private function verifiedDocument(ScanSession $session): Order|Shipment|null
    {
        return match ($session->reference_type) {
            'order' => Order::withoutGlobalScopes()->whereKey($session->reference_id)->first(),
            'shipment' => Shipment::withoutGlobalScopes()->whereKey($session->reference_id)->first(),
            default => null,
        };
    }

    private function assertPickable(Order $order): void
    {
        if (! in_array($order->status, [OrderStatus::PENDING, OrderStatus::PROCESSING], true)) {
            throw StationRefusal::because(':order is :status and cannot be picked.', ['order' => $order->order_number, 'status' => $order->status->value]);
        }

        if ($order->isPendingApproval()) {
            throw StationRefusal::because(':order is waiting for approval.', ['order' => $order->order_number]);
        }

        // The same holds core applies when it creates the shipment, checked
        // here so nothing is taken off the shelves for an order that cannot ship.
        if ($order->backordered_at !== null) {
            throw StationRefusal::because(':order has items on backorder and cannot ship until all stock arrives.', ['order' => $order->order_number]);
        }

        $releaseDate = $order->awaitingReleaseUntil();
        if ($releaseDate !== null) {
            throw StationRefusal::because(':order has preorder items and cannot ship before :date.', [
                'order' => $order->order_number,
                'date' => $releaseDate->toDateString(),
            ]);
        }
    }

    /**
     * Units of each order line already picked in other open pick sessions.
     *
     * @return array<int, int>
     */
    private function pickedInOtherSessions(Order $order, ScanSession $session): array
    {
        return ScanSessionLine::query()
            ->join('scan_sessions', 'scan_sessions.id', '=', 'scan_session_lines.scan_session_id')
            ->where('scan_sessions.organization_id', $order->organization_id)
            ->where('scan_sessions.workflow', 'pick')
            ->where('scan_sessions.status', ScanSession::OPEN)
            ->where('scan_sessions.reference_type', 'order')
            ->where('scan_sessions.reference_id', $order->id)
            ->where('scan_sessions.id', '!=', $session->id)
            ->groupBy('scan_session_lines.source_id')
            ->selectRaw('scan_session_lines.source_id as item_id, SUM(scan_session_lines.quantity) as picked')
            ->pluck('picked', 'item_id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /**
     * One line per order line that still has units to ship, so the picker
     * sees the whole pick list from the start.
     */
    private function seedPickLines(ScanSession $session, Order $order): void
    {
        $remaining = $this->shipments->remainingQuantities($order);

        foreach (OrderItem::where('order_id', $order->id)->orderBy('id')->get() as $item) {
            if (($remaining[$item->id] ?? 0) <= 0) {
                continue;
            }

            ScanSessionLine::create([
                'organization_id' => $session->organization_id,
                'scan_session_id' => $session->id,
                'line_key' => 'item:'.$item->id,
                'source_id' => $item->id,
                'product_id' => $item->product_id,
                'product_variant_id' => $item->product_variant_id,
                'label' => mb_substr(trim($item->sku.' '.$item->product_name), 0, 255),
                'expected' => (int) $remaining[$item->id],
                'quantity' => 0,
            ]);
        }
    }

    private function seedVerifyLines(ScanSession $session, mixed $document): void
    {
        foreach ($this->verifyRows($document) as $row) {
            $this->createVerifyLine($session, $row);
        }
    }

    /**
     * Bring a verify session's expected quantities up to date with its
     * document before the result is computed: the order's lines (or the
     * shipment's items) may have been edited since the session opened, and
     * an order edit replaces its lines with new ones.
     *
     * Lines are matched by line first, then by product and variant: what was
     * scanned on a line that is gone (or scanned as not expected) counts
     * toward the current lines of the same product and variant, so an edit
     * that only changed a quantity still reads as one row per product. A
     * product no longer on the document keeps its scans as not expected; a
     * product new to it is added with nothing scanned. The scanned serials
     * and batches move with the count, so they are still checked.
     *
     * The caller holds the session lock.
     *
     * @return bool whether the document changed since the session opened
     */
    private function refreshVerifyLines(ScanSession $session): bool
    {
        $document = $this->verifiedDocument($session);
        $rows = collect($this->verifyRows($document))->keyBy('key');
        $changed = false;

        $lines = ScanSessionLine::where('scan_session_id', $session->id)->orderBy('id')->get()->keyBy('line_key');

        foreach ($lines as $key => $line) {
            if ($line->source_id === null) {
                continue;
            }

            $expected = (int) ($rows->get($key)['expected'] ?? 0);
            if ($line->expected !== $expected) {
                $line->forceFill(['expected' => $expected])->save();
                $changed = true;
            }
        }

        foreach ($rows as $key => $row) {
            if (! $lines->has($key)) {
                $this->createVerifyLine($session, $row);
                $changed = true;
            }
        }

        if (! $changed) {
            return false;
        }

        $lines = ScanSessionLine::where('scan_session_id', $session->id)->orderBy('id')->get();
        $productKey = fn (ScanSessionLine $line) => $line->product_id.':'.($line->product_variant_id ?? 0);
        $current = $lines->filter(fn (ScanSessionLine $line) => $rows->has($line->line_key))->groupBy($productKey);

        foreach ($lines->reject(fn (ScanSessionLine $line) => $rows->has($line->line_key)) as $stale) {
            $targets = $current->get($productKey($stale));

            if ($targets === null) {
                // Not on the document any more: its scans stay as not
                // expected, and an empty line of the old document goes.
                if ($stale->quantity === 0 && $stale->source_id !== null) {
                    $stale->delete();
                }

                continue;
            }

            // Fill the current lines up to what they expect, in order; any
            // surplus lands on the last one.
            $left = $stale->quantity;
            foreach ($targets->values() as $index => $target) {
                $take = $index === $targets->count() - 1 ? $left : min($left, max(0, $target->expected - $target->quantity));
                if ($take > 0) {
                    $target->forceFill(['quantity' => $target->quantity + $take])->save();
                    $left -= $take;
                }
            }

            ScanSessionUnit::where('scan_session_line_id', $stale->id)->update(['scan_session_line_id' => $targets->first()->id]);
            $stale->delete();
        }

        return true;
    }

    /**
     * What a verify session expects: one row per order line, or per
     * shipment item.
     *
     * @return list<array{key: string, source: int, product: int, variant: int|null, label: string, expected: int}>
     */
    private function verifyRows(mixed $document): array
    {
        $rows = [];

        if ($document instanceof Order) {
            foreach (OrderItem::where('order_id', $document->id)->orderBy('id')->get() as $item) {
                $rows[] = ['key' => 'item:'.$item->id, 'source' => $item->id, 'product' => $item->product_id,
                    'variant' => $item->product_variant_id, 'label' => trim($item->sku.' '.$item->product_name), 'expected' => (int) $item->quantity];
            }
        }

        if ($document instanceof Shipment) {
            $items = $document->items()->with('orderItem')->orderBy('id')->get();
            foreach ($items as $shipmentItem) {
                $item = $shipmentItem->orderItem;
                if ($item === null) {
                    continue;
                }
                $rows[] = ['key' => 'shipment_item:'.$shipmentItem->id, 'source' => $shipmentItem->id, 'product' => $item->product_id,
                    'variant' => $item->product_variant_id, 'label' => trim($item->sku.' '.$item->product_name), 'expected' => (int) $shipmentItem->quantity];
            }
        }

        return $rows;
    }

    /**
     * @param  array{key: string, source: int, product: int, variant: int|null, label: string, expected: int}  $row
     */
    private function createVerifyLine(ScanSession $session, array $row): void
    {
        ScanSessionLine::create([
            'organization_id' => $session->organization_id,
            'scan_session_id' => $session->id,
            'line_key' => $row['key'],
            'source_id' => $row['source'],
            'product_id' => $row['product'],
            'product_variant_id' => $row['variant'],
            'label' => mb_substr($row['label'], 0, 255),
            'expected' => $row['expected'],
            'quantity' => 0,
        ]);
    }
}
