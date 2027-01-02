<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Approvals\Exceptions\ApprovalException;
use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Documents\Exceptions\DocumentEmailException;
use App\Domains\Platform\Exceptions\BusinessRuleException;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Purchasing\Services\PurchaseOrderEmailService;
use App\Domains\Purchasing\Services\PurchaseOrderService;
use App\Http\Controllers\Api\Concerns\HandlesApiResponses;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\PurchaseOrder\ReceivePurchaseOrderRequest;
use App\Http\Requests\Api\PurchaseOrder\StorePurchaseOrderRequest;
use App\Http\Requests\Api\PurchaseOrder\UpdatePurchaseOrderRequest;
use App\Http\Requests\SendDocumentEmailRequest;
use App\Http\Resources\PurchaseOrderResource;
use App\Support\ListSortColumns;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @tags Purchase Orders
 */
class PurchaseOrderController extends Controller
{
    use HandlesApiResponses;

    /**
     * List purchase orders.
     */
    #[QueryParameter('search', description: 'Search by PO number or supplier name', type: 'string')]
    #[QueryParameter('status', description: 'Filter by status', type: 'string', enum: ['draft', 'sent', 'partial', 'received', 'cancelled'])]
    #[QueryParameter('supplier_id', description: 'Filter by supplier ID', type: 'integer')]
    #[QueryParameter('sort_by', description: 'Sort field (default: order_date)', type: 'string')]
    #[QueryParameter('sort_dir', description: 'Sort direction: asc or desc (default: desc)', type: 'string', enum: ['asc', 'desc'])]
    #[QueryParameter('per_page', description: 'Items per page (default: 15, max: 100)', type: 'integer')]
    public function index(Request $request): AnonymousResourceCollection
    {
        $organizationId = $request->user()->organization_id;

        $query = PurchaseOrder::with(['supplier', 'creator'])
            ->withCount('items')
            ->forOrganization($organizationId)
            ->when($this->filter($request, 'search'), function ($query, $search) {
                $query->search($search);
            })
            ->when($this->filterValues($request, 'status'), function ($query, $statuses) {
                $query->whereIn('purchase_orders.status', $statuses);
            })
            ->when($request->input('supplier_id'), function ($query, $supplierId) {
                $query->bySupplier($supplierId);
            });

        // Sorting (allowlist to prevent SQL injection)
        $allowedSortColumns = ListSortColumns::PURCHASE_ORDERS;
        $sortBy = in_array($request->input('sort_by'), $allowedSortColumns) ? $request->input('sort_by') : 'order_date';
        $sortDir = strtolower((string) $this->filter($request, 'sort_dir')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortBy, $sortDir);

        $perPage = $this->perPage($request);
        $purchaseOrders = $query->paginate($perPage);

        return PurchaseOrderResource::collection($purchaseOrders);
    }

    /**
     * Store a newly created purchase order.
     *
     * @param  Request  $request  The incoming HTTP request containing purchase order data
     */
    public function store(StorePurchaseOrderRequest $request, PurchaseOrderService $purchaseOrders): JsonResponse
    {
        $purchaseOrder = $purchaseOrders->create($request->user()->organization_id, $request->user(), $request->validated());

        return response()->json([
            'message' => __('Purchase order created successfully'),
            'data' => new PurchaseOrderResource($purchaseOrder->load(['supplier', 'items.product'])),
        ], 201);
    }

    /**
     * Display the specified purchase order.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  PurchaseOrder  $purchaseOrder  The purchase order to display
     */
    public function show(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        if ($purchaseOrder->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Purchase order not found'),
                'error' => 'not_found',
            ], 404);
        }

        $purchaseOrder->load(['supplier', 'creator', 'items.product']);

        return response()->json([
            'data' => new PurchaseOrderResource($purchaseOrder),
        ]);
    }

    /**
     * Update the specified purchase order.
     *
     * @param  Request  $request  The incoming HTTP request containing updated purchase order data
     * @param  PurchaseOrder  $purchaseOrder  The purchase order to update
     */
    public function update(UpdatePurchaseOrderRequest $request, PurchaseOrder $purchaseOrder, PurchaseOrderService $purchaseOrders): JsonResponse
    {
        if ($purchaseOrder->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Purchase order not found'),
                'error' => 'not_found',
            ], 404);
        }

        try {
            $updated = $purchaseOrders->update($purchaseOrder, $request->user()->organization_id, $request->validated(), $request->user());
        } catch (InvalidStateException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => $e->errorCode,
            ], 422);
        }

        return response()->json([
            'message' => __('Purchase order updated successfully'),
            'data' => new PurchaseOrderResource($updated->load(['supplier', 'items.product'])),
        ]);
    }

    /**
     * Remove the specified purchase order.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  PurchaseOrder  $purchaseOrder  The purchase order to delete
     */
    public function destroy(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        if ($purchaseOrder->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Purchase order not found'),
                'error' => 'not_found',
            ], 404);
        }

        if ($purchaseOrder->status !== PurchaseOrder::STATUS_DRAFT) {
            return response()->json([
                'message' => __('Only draft purchase orders can be deleted'),
                'error' => 'cannot_delete',
            ], 422);
        }

        $purchaseOrder->delete();

        return response()->json([
            'message' => __('Purchase order deleted successfully'),
        ]);
    }

    /**
     * Receive items for a purchase order.
     *
     * @param  Request  $request  The incoming HTTP request containing received quantities
     * @param  PurchaseOrder  $purchaseOrder  The purchase order to receive items for
     */
    public function receive(ReceivePurchaseOrderRequest $request, PurchaseOrder $purchaseOrder, PurchaseOrderService $purchaseOrders): JsonResponse
    {
        if ($purchaseOrder->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Purchase order not found'),
                'error' => 'not_found',
            ], 404);
        }

        if (! $purchaseOrder->canReceiveItems()) {
            return response()->json([
                'message' => __('This purchase order cannot receive items'),
                'error' => 'cannot_receive',
            ], 422);
        }

        try {
            $receivedCount = $purchaseOrders->receive($purchaseOrder, $request->user(), $request->validated()['items']);
        } catch (BusinessRuleException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'cannot_receive',
            ], 422);
        }

        if ($receivedCount === 0) {
            return response()->json([
                'message' => __('No items were received'),
                'error' => 'no_items_received',
            ], 422);
        }

        return response()->json([
            'message' => __('Items received successfully'),
            'data' => new PurchaseOrderResource($purchaseOrder->fresh()->load(['supplier', 'items.product'])),
        ]);
    }

    /**
     * Email a purchase order to its supplier and mark it sent.
     *
     * Queues an email to the supplier (or `to`, when given) with the PO PDF
     * attached. A draft moves to `sent`; an order already sent (or partly
     * received) can be re-sent and keeps its status. Fails with 422
     * `missing_recipient` when there is no valid recipient, in which case the
     * status is left unchanged.
     *
     * @param  SendDocumentEmailRequest  $request  Optional `to`, `cc` (array or comma separated) and `message`
     * @param  PurchaseOrder  $purchaseOrder  The purchase order to send
     */
    public function send(SendDocumentEmailRequest $request, PurchaseOrder $purchaseOrder, PurchaseOrderEmailService $emails): JsonResponse
    {
        if ($purchaseOrder->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Purchase order not found'),
                'error' => 'not_found',
            ], 404);
        }

        try {
            $purchaseOrder = $emails->send(
                $purchaseOrder,
                $request->user(),
                $request->recipient(),
                $request->ccList(),
                $request->customMessage(),
            );
        } catch (DocumentEmailException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => $e->reason,
            ], $e->status());
        }

        return response()->json([
            'message' => __('Purchase order sent'),
            'data' => new PurchaseOrderResource($purchaseOrder),
        ]);
    }

    /**
     * Mark a draft purchase order as sent without emailing the supplier.
     *
     * For orders placed with the supplier some other way. Same permission
     * and approval rules as `send`: 422 `approval_required` while the draft
     * needs approval, 422 `cannot_send` when the PO is not a draft or has
     * no items. Nothing is emailed.
     *
     * @param  PurchaseOrder  $purchaseOrder  The draft to mark as sent
     */
    public function markSent(Request $request, PurchaseOrder $purchaseOrder, PurchaseOrderEmailService $emails): JsonResponse
    {
        if ($purchaseOrder->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Purchase order not found'),
                'error' => 'not_found',
            ], 404);
        }

        try {
            $purchaseOrder = $emails->markSent($purchaseOrder, $request->user());
        } catch (DocumentEmailException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => $e->reason,
            ], $e->status());
        }

        return response()->json([
            'message' => __('Purchase order marked as sent'),
            'data' => new PurchaseOrderResource($purchaseOrder),
        ]);
    }

    /**
     * Submit a draft purchase order for approval.
     *
     * Only needed when the organization requires approval for this PO
     * (see the approval settings); approvers are notified.
     */
    public function submitForApproval(Request $request, PurchaseOrder $purchaseOrder, ApprovalService $approvals): JsonResponse
    {
        try {
            $purchaseOrder = $approvals->submitPurchaseOrder($purchaseOrder, $request->user());
        } catch (ApprovalException $e) {
            return response()->json(['message' => $e->getMessage(), 'error' => $e->reason], $e->status());
        }

        return response()->json([
            'message' => __('Purchase order submitted for approval'),
            'data' => new PurchaseOrderResource($purchaseOrder),
        ]);
    }

    /**
     * Cancel a purchase order.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  PurchaseOrder  $purchaseOrder  The purchase order to cancel
     */
    public function cancel(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        if ($purchaseOrder->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Purchase order not found'),
                'error' => 'not_found',
            ], 404);
        }

        if (! $purchaseOrder->canBeCancelled()) {
            return response()->json([
                'message' => __('This purchase order cannot be cancelled'),
                'error' => 'cannot_cancel',
            ], 422);
        }

        try {
            $purchaseOrder->cancel();
        } catch (InvalidStateException $e) {
            return response()->json([
                'message' => __('This purchase order cannot be cancelled'),
                'error' => $e->errorCode,
            ], 422);
        }

        return response()->json([
            'message' => __('Purchase order cancelled'),
            'data' => new PurchaseOrderResource($purchaseOrder),
        ]);
    }
}
