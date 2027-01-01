<?php

declare(strict_types=1);

namespace App\Domains\Approvals\Services;

use App\Domains\Approvals\Exceptions\ApprovalException;
use App\Domains\Approvals\Support\ApprovalSettings;
use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Currency\Services\OrganizationCurrencyConverter;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\ActiveOrganization;
use App\Domains\Organizations\Services\TokenAbilities;
use App\Domains\Platform\Exceptions\BusinessRuleException;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Platform\Models\ActivityLog;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Sales\Enums\OrderApprovalStatus;
use App\Domains\Sales\Enums\OrderStatus;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Services\OrderService;
use App\Domains\Stock\Exceptions\InsufficientStockException;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Models\StockAdjustmentRequest;
use App\Domains\Stock\Models\StockTransfer;
use App\Domains\Stock\Services\InventoryWorkflowLock;
use App\Domains\Stock\Services\StockReservationService;
use App\Domains\Stock\Services\StockTransferService;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Models\Scopes\OrganizationScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The approval workflows for purchase orders, manual stock adjustments and
 * stock transfers.
 *
 * Each workflow is off until an organization turns it on (see
 * ApprovalSettings). The web UI, the REST API, the MCP tools and GraphQL all
 * go through this one service, so the rules are the same everywhere:
 *
 *  - only a user with the matching approve_* permission can decide;
 *  - nobody decides on their own request, except an admin when the
 *    organization allows it (the default);
 *  - a request is decided once, under a row lock;
 *  - a held stock adjustment only moves stock on approval, through
 *    StockAdjustment::adjust()/adjustVariant() with negative stock re-checked;
 *  - a held transfer marked complete_on_approval (a scan station move) is
 *    completed on approval, as the approver, or the approval is refused;
 *  - a reviewed transfer (a scan station move booked in review-after mode)
 *    is acknowledged on approval, and moved back by a second transfer on
 *    rejection, or the rejection is refused and the review stays open.
 */
final class ApprovalService
{
    public const PURCHASE_ORDER = 'purchase_order';

    public const STOCK_ADJUSTMENT = 'stock_adjustment';

    public const STOCK_TRANSFER = 'stock_transfer';

    /**
     * A sales order waiting for approval (when the organization requires
     * order approval). Decided through OrderService::approve()/reject().
     */
    public const SALES_ORDER = 'sales_order';

    public const TYPES = [self::PURCHASE_ORDER, self::STOCK_ADJUSTMENT, self::STOCK_TRANSFER, self::SALES_ORDER];

    /**
     * @var array<string, Permission>
     */
    private const PERMISSIONS = [
        self::PURCHASE_ORDER => Permission::APPROVE_PURCHASE_ORDERS,
        self::STOCK_ADJUSTMENT => Permission::APPROVE_STOCK_ADJUSTMENTS,
        self::STOCK_TRANSFER => Permission::APPROVE_STOCK_TRANSFERS,
        self::SALES_ORDER => Permission::APPROVE_ORDERS,
    ];

    /**
     * Token abilities that let an API token see its user's own requests of
     * each type (any one of them): raising the request, or deciding it.
     *
     * @var array<string, array<int, string>>
     */
    private const REQUEST_ABILITIES = [
        self::PURCHASE_ORDER => ['view_purchase_orders', 'edit_purchase_orders', 'approve_purchase_orders'],
        self::STOCK_ADJUSTMENT => ['manage_stock', 'approve_stock_adjustments'],
        self::STOCK_TRANSFER => ['transfer_stock', 'approve_stock_transfers'],
        self::SALES_ORDER => ['view_orders', 'create_orders', 'approve_orders'],
    ];

    public function __construct(private readonly WarehouseAccessService $warehouseAccess) {}

    public static function permissionFor(string $type): Permission
    {
        return self::PERMISSIONS[$type] ?? throw ApprovalException::notFound("Unknown approval type '{$type}'.");
    }

    // ==================== PURCHASE ORDERS ====================

    /**
     * Put a draft purchase order in front of the approvers.
     *
     * @throws ApprovalException when the PO does not need approval or is not in a state to be submitted
     */
    public function submitPurchaseOrder(PurchaseOrder $purchaseOrder, User $user): PurchaseOrder
    {
        $this->assertSameOrganization($purchaseOrder, $user);

        $purchaseOrder = DB::transaction(function () use ($purchaseOrder, $user) {
            $po = PurchaseOrder::withoutGlobalScope(OrganizationScope::class)->whereKey($purchaseOrder->getKey())->lockForUpdate()->firstOrFail();

            if ($po->status === PurchaseOrder::STATUS_DRAFT && ! $po->needsApproval()) {
                throw ApprovalException::notRequired("Purchase order {$po->po_number} does not need approval and can be sent as it is.");
            }

            if (! $po->canBeSubmittedForApproval()) {
                throw ApprovalException::invalidState(match (true) {
                    $po->approval_status === PurchaseOrder::APPROVAL_PENDING => "Purchase order {$po->po_number} is already waiting for approval.",
                    $po->approval_status === PurchaseOrder::APPROVAL_APPROVED => "Purchase order {$po->po_number} is already approved.",
                    $po->status !== PurchaseOrder::STATUS_DRAFT => "Only draft purchase orders can be submitted for approval.",
                    default => "Add at least one item before submitting purchase order {$po->po_number} for approval.",
                });
            }

            $po->forceFill([
                'approval_status' => PurchaseOrder::APPROVAL_PENDING,
                'approval_requested_by' => $user->id,
                'approval_requested_at' => now(),
                'approved_by' => null,
                'approved_at' => null,
                'approval_notes' => null,
            ])->save();

            $this->log($po, $user, 'approval_requested', "Submitted purchase order {$po->po_number} for approval");

            return $po;
        });

        DB::afterCommit(fn () => $this->notifyApprovers(self::PURCHASE_ORDER, $purchaseOrder, $user));
        DB::afterCommit(fn () => $this->announceRequest(self::PURCHASE_ORDER, $purchaseOrder, $user));

        return $purchaseOrder;
    }

    // ==================== STOCK TRANSFERS ====================

    /**
     * Hold a newly created transfer for approval when the organization
     * requires it. A no-op otherwise.
     *
     * $origin is where the caller created it (StockTransfer::ORIGIN_*),
     * never request data. A reversal is never held. In review-after mode a
     * scan station move is not held either: it is marked for review here,
     * so the decision is taken once, and raiseTransferReview() raises the
     * review after the move is booked.
     */
    public function holdTransferIfRequired(StockTransfer $transfer, User $user, string $origin = StockTransfer::ORIGIN_MANUAL): StockTransfer
    {
        if ($origin === StockTransfer::ORIGIN_REVERSAL) {
            return $transfer;
        }

        $settings = ApprovalSettings::forOrganization($transfer->organization_id);

        if (! $settings->stockTransfersEnabled) {
            return $transfer;
        }

        if ($origin === StockTransfer::ORIGIN_STATION && $settings->reviewsStationTransfers()) {
            $transfer->forceFill(['approval_kind' => StockTransfer::KIND_REVIEW])->save();

            return $transfer;
        }

        $transfer->forceFill([
            'approval_status' => StockTransfer::APPROVAL_PENDING,
            'approval_requested_by' => $user->id,
            'approval_requested_at' => now(),
        ])->save();

        $this->log($transfer, $user, 'approval_requested', "Transfer {$transfer->transfer_number} is waiting for approval");

        DB::afterCommit(fn () => $this->notifyApprovers(self::STOCK_TRANSFER, $transfer, $user));
        DB::afterCommit(fn () => $this->announceRequest(self::STOCK_TRANSFER, $transfer, $user));

        return $transfer;
    }

    /**
     * Raise a booked scan station move for review (review-after mode): it
     * goes in front of the approvers like a held transfer, but its goods
     * have already moved. Approving it acknowledges it; rejecting it moves
     * the goods back with a second transfer (see decide()). A no-op unless
     * holdTransferIfRequired() marked the transfer for review. Call it in
     * the transaction that booked the move; approvers are told after commit.
     */
    public function raiseTransferReview(StockTransfer $transfer, User $user): StockTransfer
    {
        if (! $transfer->isReview() || $transfer->approval_status !== null) {
            return $transfer;
        }

        $transfer->forceFill([
            'approval_status' => StockTransfer::APPROVAL_PENDING,
            'approval_requested_by' => $user->id,
            'approval_requested_at' => now(),
        ])->save();

        $this->log($transfer, $user, 'approval_requested', "Transfer {$transfer->transfer_number} was booked at the scan station and is waiting for review");

        DB::afterCommit(fn () => $this->notifyApprovers(self::STOCK_TRANSFER, $transfer, $user));
        DB::afterCommit(fn () => $this->announceRequest(self::STOCK_TRANSFER, $transfer, $user));

        return $transfer;
    }

    /**
     * @throws ApprovalException when the transfer may not ship or complete yet
     */
    public function assertTransferMayProceed(StockTransfer $transfer): void
    {
        // A review is raised after the move: it never holds the transfer.
        if ($transfer->isReview()) {
            return;
        }

        if ($transfer->approval_status === StockTransfer::APPROVAL_PENDING) {
            throw ApprovalException::invalidState("Transfer {$transfer->transfer_number} is waiting for approval.");
        }

        if ($transfer->approval_status === StockTransfer::APPROVAL_REJECTED) {
            throw ApprovalException::invalidState("Transfer {$transfer->transfer_number} was rejected.");
        }
    }

    // ==================== STOCK ADJUSTMENTS ====================

    /**
     * The money value of an adjustment in the organization's currency:
     * |quantity| x unit cost, using the variant's cost for a variant and
     * falling back to the selling price when no purchase price is recorded.
     * Null when there is no cost, or when the product is priced in another
     * currency with no stored exchange rate.
     */
    public function adjustmentValue(Product $product, ?ProductVariant $variant, int $quantity): ?float
    {
        return $this->organizationAdjustmentValue($product, $variant, $quantity)['value'];
    }

    public function stockAdjustmentNeedsApproval(Product $product, ?ProductVariant $variant, int $quantity): bool
    {
        $value = $this->organizationAdjustmentValue($product, $variant, $quantity);

        // A value that cannot be converted cannot be shown to be under the
        // threshold, so it is treated as over it (as purchase orders are).
        return ApprovalSettings::forOrganization($product->organization_id)
            ->stockAdjustmentNeedsApproval($quantity, $value['unconvertible'] ? PHP_FLOAT_MAX : $value['value']);
    }

    /**
     * @return array{value: float|null, unconvertible: bool}
     */
    private function organizationAdjustmentValue(Product $product, ?ProductVariant $variant, int $quantity): array
    {
        $unit = $variant
            ? ($variant->purchase_price ?? $variant->price ?? $product->purchase_price ?? $product->price)
            : ($product->purchase_price ?? $product->price);

        if ($unit === null) {
            return ['value' => null, 'unconvertible' => false];
        }

        $value = round(abs($quantity) * (float) $unit, 2);

        // Product prices are in the product's own currency; the threshold is
        // in the organization's.
        $converted = app(OrganizationCurrencyConverter::class)
            ->toOrganizationCurrency((int) $product->organization_id, $value, $product->currency);

        if ($converted === null) {
            return ['value' => $value, 'unconvertible' => false]; // same currency
        }

        return $converted['amount'] === null
            ? ['value' => null, 'unconvertible' => true]
            : ['value' => round((float) $converted['amount'], 2), 'unconvertible' => false];
    }

    /**
     * Make a manual stock adjustment, or hold it for approval when the
     * organization's rules say it needs one.
     *
     * @return StockAdjustment|StockAdjustmentRequest the ledger row when applied, the request when held
     *
     * @throws InsufficientStockException when the change would take stock below zero
     * @throws InvalidStateException when no variant is named for a product sold by variant
     */
    public function submitStockAdjustment(
        User $user,
        Product $product,
        ?ProductVariant $variant,
        int $quantity,
        string $type,
        ?string $reason = null,
        ?string $notes = null,
        ?int $locationId = null,
    ): StockAdjustment|StockAdjustmentRequest {
        if ($this->stockAdjustmentNeedsApproval($product, $variant, $quantity)) {
            return $this->requestStockAdjustment($user, $product, $variant, $quantity, $type, $reason, $notes, $locationId);
        }

        return $this->applyAdjustment($product, $variant, $quantity, $type, $reason, $notes, $locationId, $user, null);
    }

    /**
     * Hold a manual stock adjustment for approval. Stock is not touched.
     *
     * @throws InsufficientStockException when the change would already take stock below zero
     * @throws InvalidStateException when no variant is named for a product sold by variant
     */
    public function requestStockAdjustment(
        User $user,
        Product $product,
        ?ProductVariant $variant,
        int $quantity,
        string $type,
        ?string $reason = null,
        ?string $notes = null,
        ?int $locationId = null,
    ): StockAdjustmentRequest {
        // A product sold by variant keeps its stock on the variants.
        if ($variant === null) {
            StockAdjustment::assertProductLevelAdjustable($product);
        }

        // Refuse up front what could never be approved, so the requester
        // hears it now rather than from the approver later. Approval checks
        // again under the row lock.
        $onHand = (int) ($variant?->stock ?? $product->stock);
        if ($quantity < 0 && $onHand + $quantity < 0) {
            throw new InsufficientStockException('Cannot remove '.abs($quantity)." units; only {$onHand} on hand.");
        }

        // Units promised by stock reservations cannot be removed either,
        // except by a physical correction (see StockAdjustment::adjust()).
        $reservations = app(StockReservationService::class);
        if ($quantity < 0 && ! $reservations->isPhysicalCorrection($type)) {
            $reserved = $reservations->reservedTotal((int) $product->id, $variant?->id);
            if ($reserved > 0 && $onHand + $quantity < $reserved) {
                throw new InsufficientStockException(
                    'Cannot remove '.abs($quantity).' units; only '.max(0, $onHand - $reserved)." available ({$onHand} on hand, {$reserved} reserved)."
                );
            }
        }

        $request = DB::transaction(function () use ($user, $product, $variant, $quantity, $type, $reason, $notes, $locationId) {
            $request = StockAdjustmentRequest::create([
                'organization_id' => $product->organization_id,
                'product_id' => $product->id,
                'product_variant_id' => $variant?->id,
                'location_id' => $locationId,
                'requested_by' => $user->id,
                'type' => $type,
                'quantity' => $quantity,
                'value' => $this->adjustmentValue($product, $variant, $quantity),
                'reason' => $reason,
                'notes' => $notes,
                'status' => StockAdjustmentRequest::STATUS_PENDING,
            ]);

            $label = $this->productLabel($product, $variant);
            $this->log($request, $user, 'approval_requested', "Requested a stock adjustment of {$this->signed($quantity)} for {$label}");

            return $request;
        });

        DB::afterCommit(fn () => $this->notifyApprovers(self::STOCK_ADJUSTMENT, $request, $user));
        DB::afterCommit(fn () => $this->announceRequest(self::STOCK_ADJUSTMENT, $request, $user));

        return $request;
    }

    // ==================== DECISIONS ====================

    /**
     * @throws ApprovalException
     */
    public function approve(User $user, string $type, int $id, ?string $notes = null): Model
    {
        return $this->decide($user, $type, $id, true, $notes);
    }

    /**
     * @throws ApprovalException
     */
    public function reject(User $user, string $type, int $id, string $notes): Model
    {
        return $this->decide($user, $type, $id, false, $notes);
    }

    /**
     * Whether $user may decide on this request (permission plus the
     * self-approval rule). Never throws.
     */
    public function canDecide(User $user, string $type, Model $subject): bool
    {
        try {
            $this->authorizeDecision($user, $type, $subject);

            return true;
        } catch (ApprovalException) {
            return false;
        }
    }

    private function decide(User $user, string $type, int $id, bool $approve, ?string $notes): Model
    {
        $subject = $this->find($user, $type, $id);
        $this->authorizeDecision($user, $type, $subject);

        if ($type === self::SALES_ORDER) {
            return $this->decideSalesOrder($user, $subject, $approve, $notes);
        }

        $status = $approve ? 'approved' : 'rejected';
        $completed = false;
        $reversal = null;

        $decided = DB::transaction(function () use ($user, $type, $subject, $approve, $notes, $status, &$completed, &$reversal) {
            // Rejecting a review creates a transfer, which takes the
            // organization's inventory workflow lock: take it before the row
            // lock, in the order StockTransferService::create() uses. (Only
            // the kind is read unlocked; it never changes.)
            if ($type === self::STOCK_TRANSFER && ! $approve && $subject->isReview()) {
                InventoryWorkflowLock::acquire((int) $subject->organization_id);
            }

            /** @var PurchaseOrder|StockTransfer|StockAdjustmentRequest $locked */
            $locked = $subject::withoutGlobalScope(OrganizationScope::class)->whereKey($subject->getKey())->lockForUpdate()->firstOrFail();

            if ($this->approvalStatus($type, $locked) !== 'pending') {
                throw ApprovalException::invalidState('This request has already been decided.');
            }

            // Cancelled while it waited: there is nothing left to decide.
            if ($type === self::STOCK_TRANSFER && $locked->status === 'cancelled') {
                throw ApprovalException::invalidState("Transfer {$locked->transfer_number} was cancelled.");
            }
            if ($type === self::PURCHASE_ORDER && $locked->status === PurchaseOrder::STATUS_CANCELLED) {
                throw ApprovalException::invalidState(__('Purchase order :po was cancelled.', ['po' => $locked->po_number]));
            }

            $decision = [
                'approved_by' => $user->id,
                'approved_at' => now(),
                'approval_notes' => $notes,
            ];

            if ($type === self::STOCK_ADJUSTMENT) {
                if ($approve) {
                    $decision['stock_adjustment_id'] = $this->applyHeldAdjustment($locked)->id;
                }
                $locked->forceFill($decision + ['status' => $status])->save();
            } elseif ($type === self::STOCK_TRANSFER && $locked->isReview()) {
                // Already booked: approving acknowledges it, rejecting moves
                // the goods back. Nothing is cancelled or deleted, and when
                // the goods cannot be moved back the whole decision rolls
                // back, so the review stays open.
                if (! $approve) {
                    $this->assertReviewNotUndone($locked);
                    $reversal = $this->reverseReviewedTransfer($locked, $user);
                    $decision['reversal_transfer_id'] = $reversal->id;
                }
                $locked->forceFill($decision + ['approval_status' => $status])->save();
            } else {
                $decision['approval_status'] = $status;
                if ($type === self::STOCK_TRANSFER && ! $approve) {
                    // A rejected transfer is not going anywhere.
                    $decision['status'] = 'cancelled';
                }
                $locked->forceFill($decision)->save();

                if ($type === self::STOCK_TRANSFER && $approve && $locked->complete_on_approval && $locked->status === 'pending') {
                    $locked = $this->completeApprovedTransfer($locked, $user);
                    $completed = true;
                }
            }

            $summary = $this->describe($type, $locked);
            $this->log(
                $locked,
                $user,
                $status,
                match (true) {
                    $reversal !== null => "Rejected {$summary['title']} and reversed it by transfer {$reversal->transfer_number}",
                    $approve && $type === self::STOCK_TRANSFER && $locked->isReview() => "Acknowledged {$summary['title']}",
                    default => ucfirst($status).($completed ? ' and completed' : '')." {$summary['title']}",
                }.($notes ? ": {$notes}" : ''),
                ['notes' => $notes]
                    + ($completed ? ['completed' => true] : [])
                    + ($reversal !== null ? ['reversal_transfer' => $reversal->transfer_number] : []),
            );

            return $locked;
        });

        // The decision itself says whether it booked the transfer; nothing
        // re-derives it from the transfer's state afterwards. A review is
        // never booked by its decision: it was booked when it was raised.
        if ($decided instanceof StockTransfer) {
            $decided->bookedByApproval = $completed;
        }

        DB::afterCommit(fn () => $this->notifyRequester($type, $decided, $user, $status, $notes, $completed));
        DB::afterCommit(fn () => do_action('approval_decided', $this->describe($type, $decided), $decided, $status, $user, $notes));

        return $decided;
    }

    /**
     * Complete a transfer the approval also books (a scan station move,
     * which has already happened on the floor), as the approver, through
     * the transfer service so warehouse access, the approval and the source
     * bin are checked as on the transfer screen. Runs inside the decision's
     * transaction: when the transfer cannot be completed the approval is
     * rolled back with it, so the transfer keeps waiting and can be rejected.
     *
     * @throws ApprovalException when the transfer cannot be completed
     */
    private function completeApprovedTransfer(StockTransfer $transfer, User $approver): StockTransfer
    {
        // Resolved here: the transfer service itself depends on this one.
        $transfers = app(StockTransferService::class);

        try {
            return $transfers->complete($transfer, $approver);
        } catch (BusinessRuleException|AuthorizationException|ModelNotFoundException $e) {
            $reason = $e instanceof ModelNotFoundException ? __('A product or location on it no longer exists.') : __($e->getMessage());

            throw ApprovalException::invalidState(__('Transfer :transfer could not be completed: :reason', [
                'transfer' => $transfer->transfer_number,
                'reason' => $reason,
            ]));
        }
    }

    /**
     * A reviewed move undone at the scan station has had its goods moved
     * back already (or will have, once a held undo is approved). Reversing
     * it again would book the goods back twice whenever the destination bin
     * holds other units, so the rejection is refused while that undo stands;
     * it can be acknowledged instead. A cancelled or rejected undo moved
     * nothing back and does not count. Called under the workflow lock the
     * station's undo takes too.
     *
     * @throws ApprovalException when the move was already undone
     */
    private function assertReviewNotUndone(StockTransfer $transfer): void
    {
        if ($transfer->undo_transfer_id === null) {
            return;
        }

        $undo = StockTransfer::withoutGlobalScope(OrganizationScope::class)->find($transfer->undo_transfer_id);
        if ($undo === null || $undo->status === 'cancelled' || $undo->approval_status === StockTransfer::APPROVAL_REJECTED) {
            return;
        }

        throw ApprovalException::invalidState(__('Transfer :transfer was already undone at the scan station (:undo). Acknowledge it instead.', [
            'transfer' => $transfer->transfer_number,
            'undo' => $undo->transfer_number,
        ]));
    }

    /**
     * Move the goods of a rejected review back: a second transfer from its
     * destination to its source with the same lines, created and completed
     * as the approver through the transfer service, so warehouse access and
     * the destination bin are checked as on the transfer screen. It is
     * never held for approval. Runs inside the decision's transaction: when
     * the goods cannot be moved back (they have moved on, or the approver
     * cannot reach the destination) the rejection is rolled back with the
     * reason, and the review stays pending.
     *
     * @throws ApprovalException when the move cannot be reversed
     */
    private function reverseReviewedTransfer(StockTransfer $transfer, User $approver): StockTransfer
    {
        // Resolved here: the transfer service itself depends on this one.
        $transfers = app(StockTransferService::class);
        $transfer->loadMissing('items');

        try {
            $reversal = $transfers->create((int) $transfer->organization_id, $approver, [
                'from_location_id' => $transfer->to_location_id,
                'to_location_id' => $transfer->from_location_id,
                'notes' => __('Reverses transfer :transfer, whose review was rejected.', ['transfer' => $transfer->transfer_number]),
                'items' => $transfer->items->map(fn ($item): array => [
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'quantity' => $item->quantity,
                ])->all(),
            ], StockTransfer::ORIGIN_REVERSAL);

            return $transfers->complete($reversal, $approver);
        } catch (BusinessRuleException|AuthorizationException|ModelNotFoundException|ValidationException $e) {
            $reason = match (true) {
                $e instanceof ModelNotFoundException => __('A product or location on it no longer exists.'),
                $e instanceof ValidationException => (string) collect($e->errors())->flatten()->first(),
                default => __($e->getMessage()),
            };

            throw ApprovalException::invalidState(__('Transfer :transfer could not be reversed: :reason', [
                'transfer' => $transfer->transfer_number,
                'reason' => $reason,
            ]));
        }
    }

    /**
     * Sales orders are decided by OrderService, the same path as the order
     * page, so a rejection cancels the order and restocks it and the
     * order's own notification goes out. Its state errors are mapped to
     * the approval contract.
     */
    private function decideSalesOrder(User $user, Order $order, bool $approve, ?string $notes): Order
    {
        $orders = app(OrderService::class);

        try {
            $decided = $approve
                ? $orders->approve($order, $user, $notes)
                : $orders->reject($order, $user, (string) $notes);
        } catch (InvalidStateException $e) {
            throw $e->errorCode === 'self_approval'
                ? ApprovalException::selfApproval()
                : ApprovalException::invalidState($e->getMessage());
        }

        $this->log(
            $decided,
            $user,
            $approve ? 'approved' : 'rejected',
            ($approve ? 'Approved' : 'Rejected')." sales order {$decided->order_number}".($notes ? ": {$notes}" : ''),
            ['notes' => $notes],
        );

        return $decided;
    }

    /**
     * Apply a held adjustment through the audited ledger path, under the
     * same row lock a direct adjustment takes, re-checking negative stock
     * against what is on hand now. Attributed to the requester; the
     * approver is recorded on the request, which the ledger row references.
     */
    private function applyHeldAdjustment(StockAdjustmentRequest $request): StockAdjustment
    {
        // Deleted or archived while the request waited: say so instead of a
        // bare 404, and leave the request open so it can be rejected.
        $product = Product::withoutGlobalScope(OrganizationScope::class)->find($request->product_id);
        $variant = $request->product_variant_id
            ? ProductVariant::withoutGlobalScope(OrganizationScope::class)->find($request->product_variant_id)
            : null;
        // Through the request's own relation (archived bins are soft-deleted,
        // so they do not match), kept to the request's organization.
        $locationGone = $request->location_id !== null && ! $request->location()
            ->withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $request->organization_id)
            ->exists();
        if ($product === null || ($request->product_variant_id && $variant === null) || $locationGone) {
            throw ApprovalException::invalidState(__('A product or location on it no longer exists.'));
        }

        try {
            return $this->applyAdjustment(
                $product,
                $variant,
                $request->quantity,
                $request->type,
                $request->reason,
                $request->notes,
                $request->location_id,
                $request->requested_by ? User::find($request->requested_by) : null,
                $request,
            );
        } catch (InsufficientStockException $e) {
            throw ApprovalException::insufficientStock('Cannot approve this adjustment now: '.lcfirst($e->getMessage()));
        } catch (InvalidStateException $e) {
            // The product started selling by variant while the request waited.
            throw ApprovalException::invalidState($e->getMessage());
        }
    }

    private function applyAdjustment(
        Product $product,
        ?ProductVariant $variant,
        int $quantity,
        string $type,
        ?string $reason,
        ?string $notes,
        ?int $locationId,
        ?User $actor,
        ?Model $reference,
    ): StockAdjustment {
        if ($variant) {
            return StockAdjustment::adjustVariant(
                variant: $variant,
                quantity: $quantity,
                type: $type,
                reason: $reason,
                notes: $notes,
                reference: $reference,
                allowNegative: false,
                actor: $actor,
                locationId: $locationId,
            );
        }

        // A product sold by variant keeps its stock on the variants.
        StockAdjustment::assertProductLevelAdjustable($product);

        return StockAdjustment::adjust(
            product: $product,
            quantity: $quantity,
            type: $type,
            reason: $reason,
            notes: $notes,
            reference: $reference,
            allowNegative: false,
            actor: $actor,
            locationId: $locationId,
        );
    }

    /**
     * @throws ApprovalException
     */
    private function authorizeDecision(User $user, string $type, Model $subject): void
    {
        if (! $user->hasPermission(self::permissionFor($type))) {
            throw ApprovalException::forbidden();
        }

        if (! $this->canAccessWarehouseOf($user, $type, $subject)) {
            throw ApprovalException::forbidden('You do not have access to the warehouse this request is for.');
        }

        if (in_array($user->id, $this->requesterIds($type, $subject), true)) {
            $allowed = $user->isAdmin()
                && ApprovalSettings::forOrganization($subject->getAttribute('organization_id'))->adminsCanSelfApprove;

            if (! $allowed) {
                throw ApprovalException::selfApproval();
            }
        }
    }

    /**
     * Everyone who counts as having asked for this: the submitter and, for a
     * PO or transfer, whoever created it.
     *
     * @return array<int, int>
     */
    private function requesterIds(string $type, Model $subject): array
    {
        $ids = match ($type) {
            self::PURCHASE_ORDER => [$subject->approval_requested_by, $subject->created_by],
            self::STOCK_TRANSFER => [$subject->approval_requested_by, $subject->transferred_by],
            self::STOCK_ADJUSTMENT => [$subject->requested_by],
            // The creator, and whoever sent it back for approval by changing it.
            self::SALES_ORDER => [$subject->created_by, $subject->approval_requested_by],
        };

        return array_values(array_map('intval', array_filter($ids)));
    }

    /**
     * Warehouse access (same rules as everywhere else): an adjustment is
     * tied to its bin, a transfer to either end, a purchase order to no
     * warehouse.
     */
    private function canAccessWarehouseOf(User $user, string $type, Model $subject): bool
    {
        return match ($type) {
            self::STOCK_ADJUSTMENT => $this->warehouseAccess->canAccessLocation($user, $subject->location_id),
            self::STOCK_TRANSFER => $this->warehouseAccess->canAccessLocation($user, $subject->from_location_id)
                || $this->warehouseAccess->canAccessLocation($user, $subject->to_location_id),
            // As on the order page (OrderService::approve()): an order with no
            // warehouse is open to every approver.
            self::SALES_ORDER => $this->warehouseAccess->canAccessOrder($user, $subject->warehouse_id),
            default => true,
        };
    }

    private function requesterId(string $type, Model $subject): ?int
    {
        return match ($type) {
            self::PURCHASE_ORDER => $subject->approval_requested_by ?? $subject->created_by,
            self::STOCK_TRANSFER => $subject->approval_requested_by ?? $subject->transferred_by,
            self::STOCK_ADJUSTMENT => $subject->requested_by,
            self::SALES_ORDER => $subject->created_by,
        };
    }

    private function approvalStatus(string $type, Model $subject): ?string
    {
        $status = $type === self::STOCK_ADJUSTMENT ? $subject->status : $subject->approval_status;

        return $status instanceof \BackedEnum ? $status->value : $status;
    }

    /**
     * Resolve a request inside the user's organization.
     *
     * @throws ApprovalException when it does not exist there
     */
    public function find(User $user, string $type, int $id): Model
    {
        $model = match ($type) {
            self::PURCHASE_ORDER => PurchaseOrder::class,
            self::STOCK_ADJUSTMENT => StockAdjustmentRequest::class,
            self::STOCK_TRANSFER => StockTransfer::class,
            self::SALES_ORDER => Order::class,
            default => throw ApprovalException::notFound("Unknown approval type '{$type}'."),
        };

        $subject = $model::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $user->organization_id)
            ->find($id);

        return $subject ?? throw ApprovalException::notFound();
    }

    // ==================== LISTING ====================

    /**
     * Everything waiting for a decision that $user is allowed to make.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function pendingFor(User $user, ?int $limit = null): Collection
    {
        $items = collect();
        // A scoped API token only sees the kinds of request it may decide.
        $tokenAllows = TokenAbilities::tokenAllows($user->currentAccessToken());

        foreach (self::TYPES as $type) {
            $permission = self::permissionFor($type);

            if (! $user->hasPermission($permission) || ! $tokenAllows($permission->value)) {
                continue;
            }

            $query = $this->pendingQuery($type, $user->organization_id);
            $found = 0;
            // GraphQL and MCP request a bounded view; browser lists and counts
            // keep their complete result when no limit is supplied. The bound
            // counts requests the user may decide, so their own do not use it
            // up, and rows are read in batches rather than all at once.
            foreach ($limit === null ? $query->get() : $query->oldest(self::REQUESTED_AT[$type])->oldest('id')->lazy(max(1, $limit)) as $subject) {
                if (! $this->canDecide($user, $type, $subject)) {
                    continue;
                }

                $items->push($this->describe($type, $subject) + ['can_decide' => true]);
                if ($limit !== null && ++$found >= max(1, $limit)) {
                    break;
                }
            }
        }

        $items = $items->sortBy('requested_at')->values();

        return $limit === null ? $items : $items->take(max(1, $limit))->values();
    }

    public function pendingCountFor(User $user): int
    {
        return $this->pendingFor($user)->count();
    }

    /**
     * $user's own requests: the open ones, then recent decisions.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function requestedBy(User $user, int $limit = 25): Collection
    {
        $orgId = $user->organization_id;

        // A scoped API token only sees the kinds of request it has an ability
        // for (raising or deciding them); session auth sees all of its own.
        $tokenAllows = TokenAbilities::tokenAllows($user->currentAccessToken());
        $visible = fn (string $type): bool => collect(self::REQUEST_ABILITIES[$type])->contains($tokenAllows);

        $pos = PurchaseOrder::withoutGlobalScope(OrganizationScope::class)->with(['supplier', 'approvalRequester', 'approver'])
            ->where('organization_id', $orgId)->where('approval_requested_by', $user->id)
            ->whereNotNull('approval_status')->latest('approval_requested_at')->limit($limit)->get();
        $transfers = StockTransfer::withoutGlobalScope(OrganizationScope::class)->with(['fromLocation', 'toLocation', 'transferredBy', 'approver', 'reversalTransfer:id,transfer_number'])->withCount('items')
            ->where('organization_id', $orgId)->where('approval_requested_by', $user->id)
            ->whereNotNull('approval_status')->latest('approval_requested_at')->limit($limit)->get();
        $adjustments = StockAdjustmentRequest::withoutGlobalScope(OrganizationScope::class)->with(['product', 'variant', 'requester', 'approver'])
            ->where('organization_id', $orgId)->where('requested_by', $user->id)
            ->latest()->limit($limit)->get();
        // Orders the user created that waited (or wait) for approval; orders
        // that never needed it are not requests.
        $salesOrders = Order::withoutGlobalScope(OrganizationScope::class)->with(['creator', 'approver'])
            ->where('organization_id', $orgId)->where('created_by', $user->id)
            ->where(fn ($q) => $q->where('approval_status', OrderApprovalStatus::PENDING->value)->orWhereNotNull('approved_by'))
            ->latest()->limit($limit)->get();

        return $pos->map(fn ($s) => $this->describe(self::PURCHASE_ORDER, $s))
            ->concat($salesOrders->map(fn ($s) => $this->describe(self::SALES_ORDER, $s)))
            ->concat($transfers->map(fn ($s) => $this->describe(self::STOCK_TRANSFER, $s)))
            ->concat($adjustments->map(fn ($s) => $this->describe(self::STOCK_ADJUSTMENT, $s)))
            ->filter(fn (array $item): bool => $visible($item['type']))
            ->sortBy([
                fn ($a, $b) => ($a['status'] === 'pending' ? 0 : 1) <=> ($b['status'] === 'pending' ? 0 : 1),
                fn ($a, $b) => strcmp((string) $b['requested_at'], (string) $a['requested_at']),
            ])
            ->take($limit)
            ->values();
    }

    /** The column describe() reports as `requested_at`. */
    private const REQUESTED_AT = [
        self::PURCHASE_ORDER => 'approval_requested_at',
        self::STOCK_TRANSFER => 'approval_requested_at',
        self::STOCK_ADJUSTMENT => 'created_at',
        self::SALES_ORDER => 'created_at',
    ];

    private function pendingQuery(string $type, int $organizationId)
    {
        return match ($type) {
            self::PURCHASE_ORDER => PurchaseOrder::withoutGlobalScope(OrganizationScope::class)->with(['supplier', 'approvalRequester', 'creator'])
                ->where('organization_id', $organizationId)
                ->where('status', PurchaseOrder::STATUS_DRAFT)
                ->where('approval_status', PurchaseOrder::APPROVAL_PENDING),
            self::STOCK_TRANSFER => StockTransfer::withoutGlobalScope(OrganizationScope::class)->with(['fromLocation', 'toLocation', 'transferredBy'])->withCount('items')
                ->where('organization_id', $organizationId)
                ->where('status', '!=', 'cancelled')
                ->where('approval_status', StockTransfer::APPROVAL_PENDING),
            self::STOCK_ADJUSTMENT => StockAdjustmentRequest::withoutGlobalScope(OrganizationScope::class)->with(['product', 'variant', 'requester', 'location'])
                ->where('organization_id', $organizationId)
                ->where('status', StockAdjustmentRequest::STATUS_PENDING),
            self::SALES_ORDER => Order::withoutGlobalScope(OrganizationScope::class)->with(['creator'])
                ->where('organization_id', $organizationId)
                ->where('approval_status', OrderApprovalStatus::PENDING->value)
                ->where('status', '!=', OrderStatus::CANCELLED->value),
        };
    }

    /**
     * A uniform, UI- and API-ready description of a request.
     *
     * @return array<string, mixed>
     */
    public function describe(string $type, Model $subject): array
    {
        $base = match ($type) {
            self::PURCHASE_ORDER => [
                'reference' => $subject->po_number,
                'title' => "purchase order {$subject->po_number}",
                'summary' => trim(($subject->supplier?->name ?? 'Unknown supplier').', '.($subject->currency ?? '').' '.number_format((float) $subject->total, 2)),
                'amount' => (float) $subject->total,
                'url' => route('purchase-orders.show', $subject->id),
                'requested_at' => $subject->approval_requested_at?->toIso8601String(),
                'requester' => ($subject->approvalRequester ?? $subject->creator)?->name,
            ],
            self::STOCK_TRANSFER => [
                'reference' => $subject->transfer_number,
                'title' => "transfer {$subject->transfer_number}",
                'summary' => ($subject->fromLocation?->name ?? '?').' to '.($subject->toLocation?->name ?? '?')
                    .', '.($subject->items_count ?? $subject->items()->count()).' line(s)',
                'amount' => null,
                'url' => route('stock-transfers.show', $subject->id),
                'requested_at' => $subject->approval_requested_at?->toIso8601String(),
                'requester' => $subject->transferredBy?->name,
            ],
            self::STOCK_ADJUSTMENT => [
                'reference' => 'ADJ-REQ-'.$subject->id,
                'title' => 'stock adjustment request ADJ-REQ-'.$subject->id,
                'summary' => $this->productLabel($subject->product, $subject->variant)
                    .': '.$this->signed($subject->quantity).' ('.$subject->type.')'
                    .($subject->reason ? ', '.$subject->reason : ''),
                'amount' => $subject->value !== null ? (float) $subject->value : null,
                'url' => route('approvals.index'),
                'requested_at' => $subject->created_at?->toIso8601String(),
                'requester' => $subject->requester?->name,
            ],
            self::SALES_ORDER => [
                'reference' => $subject->order_number,
                'title' => "sales order {$subject->order_number}",
                'summary' => trim(($subject->customer_name ?: 'No customer').', '.($subject->currency ?? '').' '.number_format((float) $subject->total, 2)),
                'amount' => (float) $subject->total,
                'url' => route('orders.show', $subject->id),
                'requested_at' => $subject->created_at?->toIso8601String(),
                'requester' => $subject->creator?->name,
            ],
        };

        $review = $type === self::STOCK_TRANSFER && $subject->isReview();

        return [
            'type' => $type,
            'id' => $subject->id,
            'status' => $this->approvalStatus($type, $subject),
            'requested_by' => $this->requesterId($type, $subject),
            'approved_by' => $subject->approved_by,
            'approver' => $subject->relationLoaded('approver') ? $subject->approver?->name : null,
            'approved_at' => $subject->approved_at?->toIso8601String(),
            'notes' => $subject->approval_notes,
            // A scan station move held for approval: approving it also books
            // the transfer. Never for a review, which is booked already.
            'complete_on_approval' => $type === self::STOCK_TRANSFER && ! $review && (bool) $subject->complete_on_approval,
            // The transfer's own status (pending, prepared, in_transit,
            // completed or cancelled), so a
            // client sees whether approving it also booked it.
            'transfer_status' => $type === self::STOCK_TRANSFER ? $subject->status : null,
            // `approval`: decided before it goes ahead. `review`: a scan
            // station move booked at once (review-after mode); approving it
            // acknowledges it, rejecting it moves the goods back.
            'kind' => $review ? 'review' : 'approval',
            // The transfer number that moved a rejected review back.
            'reversal_transfer' => $review ? self::reversedBy($subject) : null,
        ] + $base;
    }

    /**
     * Whether approving $decided also booked it: a scan station move, whose
     * goods had already moved, is completed by its approval. Read from the
     * model approve() returned; only a stock transfer can be booked, and a
     * model read back from the database is never reported as booked.
     */
    public static function bookedOnApproval(Model $decided): bool
    {
        return $decided instanceof StockTransfer && $decided->bookedByApproval;
    }

    /**
     * Whether $decided is a reviewed scan station move: booked when it was
     * raised, so approving it acknowledges it and rejecting it reverses it.
     */
    public static function isReview(Model $decided): bool
    {
        return $decided instanceof StockTransfer && $decided->isReview();
    }

    /**
     * The number of the transfer that moved a rejected review back, or null.
     */
    public static function reversedBy(Model $decided): ?string
    {
        if (! $decided instanceof StockTransfer || $decided->reversal_transfer_id === null) {
            return null;
        }

        return $decided->reversalTransfer?->transfer_number;
    }

    // ==================== NOTIFY / LOG ====================

    /**
     * A decided sales order went back to pending because its terms changed
     * (see Order::requireReapprovalIfDecided()): log it and ask the
     * approvers to decide again. Runs after the change is committed.
     */
    public function requestOrderReapproval(Order $order, ?User $editor): void
    {
        $order = $order->fresh() ?? $order;
        // Null when nobody is known (a background job, a creator who left):
        // the approvers are still told, with the change attributed to the system.
        $requester = $editor ?? $order->creator;

        $this->log($order, $requester, 'approval_requested', "Sales order {$order->order_number} changed after its approval decision and is waiting for approval again");
        $this->notifyApprovers(self::SALES_ORDER, $order, $requester);
    }

    private function notifyApprovers(string $type, Model $subject, ?User $requester): void
    {
        $permission = self::permissionFor($type);

        // Members of the request's organization (added ones included), with
        // the permission and warehouse access held THERE.
        $approvers = app(ActiveOrganization::class)
            ->membersIn((int) $subject->getAttribute('organization_id'), $permission)
            ->reject(fn (User $u) => $requester !== null && (int) $u->id === (int) $requester->id)
            ->filter(fn (User $u) => $this->canAccessWarehouseOf($u, $type, $subject))
            ->values();

        NotificationService::createApprovalRequestedNotifications($this->describe($type, $subject->fresh() ?? $subject), $approvers, $requester);
    }

    /**
     * Fire `approval_requested` for plugins (chat notifications, ticketing)
     * once the request is committed. Sales orders are announced by
     * `order_created` (with approval_status pending), `order_approved` and
     * `order_rejected` instead, since the order page decides them too.
     */
    private function announceRequest(string $type, Model $subject, User $requester): void
    {
        $subject = $subject->fresh() ?? $subject;

        do_action('approval_requested', $this->describe($type, $subject), $subject, $requester);
    }

    private function notifyRequester(string $type, Model $subject, User $approver, string $status, ?string $notes, bool $completed = false): void
    {
        $requesterId = $this->requesterId($type, $subject);
        // The requester working in the request's organization (its settings,
        // mail and notification list), or nobody once they left it.
        $requester = $requesterId
            ? app(ActiveOrganization::class)->userIn((int) $requesterId, (int) $subject->getAttribute('organization_id'))
            : null;

        if (! $requester) {
            return;
        }

        NotificationService::createApprovalDecisionNotification($this->describe($type, $subject), $requester, $approver, $status, $notes, $completed);
    }

    /**
     * Write the activity log row directly with the acting user, so API, MCP
     * and GraphQL calls are logged the same as web ones.
     *
     * @param  array<string, mixed>  $properties
     */
    private function log(Model $subject, ?User $actor, string $action, string $description, array $properties = []): void
    {
        ActivityLog::create([
            'organization_id' => $subject->getAttribute('organization_id'),
            'user_id' => $actor?->id,
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
            'action' => $action,
            'description' => $description,
            'properties' => $properties ?: null,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);
    }

    private function assertSameOrganization(Model $subject, User $user): void
    {
        if ((int) $subject->getAttribute('organization_id') !== (int) $user->organization_id) {
            throw ApprovalException::notFound();
        }
    }

    private function productLabel(?Product $product, ?ProductVariant $variant): string
    {
        $name = $product?->name ?? 'Unknown product';

        return $variant ? "{$name} ({$variant->title})" : $name;
    }

    private function signed(int $quantity): string
    {
        return $quantity > 0 ? "+{$quantity}" : (string) $quantity;
    }
}
