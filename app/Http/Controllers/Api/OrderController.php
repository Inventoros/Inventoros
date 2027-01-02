<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Documents\Exceptions\DocumentEmailException;
use App\Domains\Platform\Exceptions\BusinessRuleException;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Sales\Actions\UpdateOrder;
use App\Domains\Sales\Enums\DiscountType;
use App\Domains\Sales\Enums\PaymentStatus;
use App\Domains\Sales\Exceptions\InvalidOrderItemException;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Services\OrderInvoiceEmailService;
use App\Domains\Sales\Services\OrderService;
use App\Domains\Sales\Support\PaymentVisibility;
use App\Domains\Stock\Exceptions\InsufficientStockException;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Controllers\Api\Concerns\HandlesApiResponses;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Order\ApproveOrderRequest;
use App\Http\Requests\Api\Order\RejectOrderRequest;
use App\Http\Requests\Order\StoreOrderRequest;
use App\Http\Requests\SendDocumentEmailRequest;
use App\Http\Resources\OrderResource;
use App\Support\ListSortColumns;
use App\Support\Search;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * @tags Orders
 */
class OrderController extends Controller
{
    use HandlesApiResponses;

    public function __construct(
        protected OrderService $orderService,
    ) {}

    /**
     * List orders.
     */
    #[QueryParameter('search', description: 'Search by order number, customer name, or email', type: 'string')]
    #[QueryParameter('status', description: 'Filter by status', type: 'string', enum: ['pending', 'processing', 'shipped', 'delivered', 'cancelled'])]
    #[QueryParameter('source', description: 'Filter by order source', type: 'string')]
    #[QueryParameter('payment_status', description: 'Filter by payment status (requires view_payments)', type: 'string', enum: ['unpaid', 'partial', 'paid', 'overpaid', 'refunded', 'untracked'])]
    #[QueryParameter('warehouse_id', description: 'Filter by warehouse ID', type: 'integer')]
    #[QueryParameter('date_from', description: 'Filter orders from this date (YYYY-MM-DD)', type: 'string', example: '2025-01-01')]
    #[QueryParameter('date_to', description: 'Filter orders until this date (YYYY-MM-DD)', type: 'string', example: '2025-12-31')]
    #[QueryParameter('sort_by', description: 'Sort field (default: created_at)', type: 'string')]
    #[QueryParameter('sort_dir', description: 'Sort direction: asc or desc (default: desc)', type: 'string', enum: ['asc', 'desc'])]
    #[QueryParameter('per_page', description: 'Items per page (default: 15, max: 100)', type: 'integer')]
    public function index(Request $request): AnonymousResourceCollection
    {
        $organizationId = $request->user()->organization_id;

        // Orders of the user's warehouses and orders with none, the rule the
        // order changes apply (WarehouseAccessService::canAccessOrder).
        $query = Order::withCount('items')
            ->forOrganization($organizationId)
            ->tap(fn ($query) => app(WarehouseAccessService::class)->scopeOrders($query, $request->user()))
            ->when($request->input('warehouse_id'), function ($query, $warehouseId) {
                $query->where('warehouse_id', $warehouseId);
            })
            // An array (?search[]=a) is ignored rather than a 500.
            ->when($this->filter($request, 'search'), function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    Search::apply($q, ['order_number', 'customer_name', 'customer_email', 'external_id', 'external_reference', 'metadata->channel_order_number', 'metadata->shopify->name'], $search);
                });
            })
            ->when($this->filterValues($request, 'status'), function ($query, $statuses) {
                $query->whereIn('orders.status', $statuses);
            })
            ->when($request->input('source'), function ($query, $source) {
                $query->bySource($source);
            })
            ->when($this->dateFilter($request->input('date_from')), function ($query, $dateFrom) {
                $query->where('order_date', '>=', $dateFrom);
            })
            ->when($this->dateFilter($request->input('date_to')), function ($query, $dateTo) {
                $query->where('order_date', '<=', $dateTo);
            })
            // Only for callers who may see payments; otherwise ignored.
            ->when(
                PaymentVisibility::allows($request->user())
                    && in_array($request->input('payment_status'), PaymentStatus::values(), true),
                fn ($query) => $query->where('payment_status', $request->input('payment_status'))
            );

        // Sorting (allowlist to prevent SQL injection)
        $allowedSortColumns = ListSortColumns::ORDERS;
        $sortBy = in_array($request->input('sort_by'), $allowedSortColumns) ? $request->input('sort_by') : 'created_at';
        $sortDir = strtolower((string) $this->filter($request, 'sort_dir')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortBy, $sortDir);

        $perPage = $this->perPage($request);
        $orders = $query->paginate($perPage);

        return OrderResource::collection($orders);
    }

    /**
     * Store a newly created order.
     *
     * @param  Request  $request  The incoming HTTP request containing order data
     */
    public function store(Request $request): JsonResponse
    {
        $organizationId = $request->user()->organization_id;

        if (is_string($request->input('currency'))) {
            $request->merge(['currency' => strtoupper(trim($request->input('currency')))]);
        }

        $validated = $request->validate([
            'source' => ['nullable', 'string', 'max:255'],
            'external_id' => ['nullable', 'string', 'max:255'],
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            // TEXT columns: 16,000 characters fit on MySQL in any character
            // set. The date is a timestamp column. Same bounds as the web form.
            'customer_address' => ['nullable', 'string', 'max:16000'],
            'status' => ['nullable', 'string', 'in:pending,processing,shipped,delivered,cancelled'],
            // A currency the web order form offers, in capitals.
            'currency' => ['nullable', 'string', Rule::in(StoreOrderRequest::currencyCodes((int) $organizationId))],
            'order_date' => ['nullable', 'date', 'after_or_equal:1970-01-02', 'before:2038-01-19'],
            'notes' => ['nullable', 'string', 'max:16000'],
            'metadata' => ['nullable', 'array'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('organization_id', $organizationId)->whereNull('deleted_at')],
            'items.*.product_variant_id' => ['nullable', 'integer', Rule::exists('product_variants', 'id')->where('organization_id', $organizationId)],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'items.*.unit_price' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            // Tax amount for a line without a rate (kept as sent).
            'items.*.tax' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            // Tax rate in percent: the server computes the line's tax from it
            // (after discounts) and ignores items.*.tax for that line.
            'items.*.tax_rate' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:100'],
            'items.*.discount_type' => ['nullable', Rule::in(DiscountType::values())],
            'items.*.discount_value' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999'],
            'discount_type' => ['nullable', Rule::in(DiscountType::values())],
            'discount_value' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999'],
        ]);

        // API-specific defaults; the OrderService owns the create invariant
        // (lock → validate → ledger + decrement, wrapped in SequenceNumberRetry)
        // shared with the web/GraphQL/MCP surfaces.
        $validated['status'] ??= 'pending';
        // No currency: OrderService uses the organization's currency.

        try {
            $order = $this->orderService->create(
                $validated,
                $request->user(),
                $validated['source'] ?? 'api'
            );
        } catch (InsufficientStockException|InvalidOrderItemException $e) {
            // Preserve the API's 422 contract: stock/variant problems surface as
            // an `items` validation error rather than a generic 500.
            throw ValidationException::withMessages(['items' => [$e->getMessage()]]);
        } catch (InvalidStateException $e) {
            // The order can't start in the requested status (an order on
            // backorder or waiting for approval cannot be created shipped).
            throw ValidationException::withMessages(['status' => [$e->getMessage()]]);
        } catch (BusinessRuleException $e) {
            throw ValidationException::withMessages(['items' => [$e->getMessage()]]);
        }

        $order->load('items');

        return response()->json([
            'message' => __('Order created successfully'),
            'data' => new OrderResource($order),
        ], 201);
    }

    /**
     * Display the specified order.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Order  $order  The order to display
     */
    public function show(Request $request, Order $order): JsonResponse
    {
        if ($order->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Order not found'),
                'error' => 'not_found',
            ], 404);
        }

        app(WarehouseAccessService::class)->authorizeOrder($request->user(), $order->warehouse_id);

        $order->load('items.product');

        return response()->json([
            'data' => new OrderResource($order),
        ]);
    }

    /**
     * Update the specified order.
     *
     * @param  Request  $request  The incoming HTTP request containing updated order data
     * @param  Order  $order  The order to update
     */
    public function update(Request $request, Order $order, UpdateOrder $updateOrder): JsonResponse
    {
        if ($order->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Order not found'),
                'error' => 'not_found',
            ], 404);
        }

        $validated = $request->validate([
            'customer_name' => ['sometimes', 'string', 'max:255'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            'customer_address' => ['nullable', 'string', 'max:16000'],
            'status' => ['nullable', 'string', 'in:pending,processing,shipped,delivered,cancelled'],
            'notes' => ['nullable', 'string', 'max:16000'],
            'metadata' => ['nullable', 'array'],
            // Order-level discount; the totals are recomputed on the server.
            'discount_type' => ['sometimes', 'nullable', Rule::in(DiscountType::values())],
            'discount_value' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999'],
        ]);

        try {
            $order = $updateOrder->handle($order, $validated);
        } catch (InvalidStateException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => $e->errorCode,
            ], 422);
        } catch (BusinessRuleException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'invalid_state_transition',
            ], 422);
        }

        $order->load('items');

        return response()->json([
            'message' => __('Order updated successfully'),
            'data' => new OrderResource($order),
        ]);
    }

    /**
     * Remove the specified order.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Order  $order  The order to delete
     */
    public function destroy(Request $request, Order $order): JsonResponse
    {
        if ($order->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Order not found'),
                'error' => 'not_found',
            ], 404);
        }

        // A cancelled or shipped order restocks nothing, so deleting it never
        // reaches the restock's warehouse check: check the order's here.
        app(WarehouseAccessService::class)->authorizeOrder($request->user(), $order->warehouse_id);

        try {
            return DB::transaction(function () use ($order) {
                // Restock only when the units are still on hand and unreturned. The
                // service re-reads the locked status so a shipped/delivered order
                // (goods gone) or an already-cancelled order (already restocked)
                // isn't restocked into phantom inventory.
                $this->orderService->restockForDeletion($order);

                // Soft-deleted with its lines kept, as on the web: deleting
                // the lines would cascade to shipment lines and batch
                // allocations and unlink the serials they sold.
                $order->delete();

                return response()->json([
                    'message' => __('Order deleted successfully'),
                ]);
            });
        } catch (BusinessRuleException $e) {
            // A partially shipped order: its shipped units cannot be restocked.
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'invalid_state_transition',
            ], 422);
        }
    }

    /**
     * Approve an order that is pending approval.
     */
    public function approve(ApproveOrderRequest $request, Order $order): JsonResponse
    {
        try {
            $approved = $this->orderService->approve($order, $request->user(), $request->validated()['notes'] ?? null);
        } catch (InvalidStateException $e) {
            return response()->json(['message' => $e->getMessage(), 'error' => $e->errorCode], 422);
        }

        return response()->json([
            'message' => __('Order approved successfully'),
            'data' => new OrderResource($approved->load(['items', 'approver'])),
        ]);
    }

    /**
     * Reject an order that is pending approval.
     *
     * The order is cancelled and the stock it reserved is restored.
     */
    public function reject(RejectOrderRequest $request, Order $order): JsonResponse
    {
        try {
            $rejected = $this->orderService->reject($order, $request->user(), $request->validated()['notes']);
        } catch (InvalidStateException $e) {
            return response()->json(['message' => $e->getMessage(), 'error' => $e->errorCode], 422);
        }

        return response()->json([
            'message' => __('Order rejected'),
            'data' => new OrderResource($rejected->load(['items', 'approver'])),
        ]);
    }

    /**
     * Correct an order marked shipped by mistake back to processing.
     *
     * Admins only. Refused (422 `invalid_state_transition`) unless the order
     * is shipped, none of its shipments has left the warehouse and it has no
     * returns. Clears `shipped_at`; stock is untouched.
     */
    public function revertShipment(Request $request, Order $order): JsonResponse
    {
        try {
            $order = $this->orderService->revertMistakenShipment($order, $request->user());
        } catch (InvalidStateException $e) {
            return response()->json(['message' => $e->getMessage(), 'error' => $e->errorCode], 422);
        }

        return response()->json([
            'message' => __('Order moved back to processing'),
            'data' => new OrderResource($order->load('items')),
        ]);
    }

    /**
     * Email the order's invoice to the customer.
     *
     * Queues an email with the invoice PDF attached to the customer (or `to`,
     * when given), assigning the invoice number on first use. Re-sending is
     * allowed. Fails with 422 `missing_recipient` when there is no valid
     * recipient.
     *
     * @param  SendDocumentEmailRequest  $request  Optional `to`, `cc` (array or comma separated) and `message`
     */
    public function emailInvoice(SendDocumentEmailRequest $request, Order $order, OrderInvoiceEmailService $emails): JsonResponse
    {
        app(WarehouseAccessService::class)->authorizeOrder($request->user(), $order->warehouse_id);

        try {
            $order = $emails->send(
                $order,
                $request->user(),
                $request->recipient(),
                $request->ccList(),
                $request->customMessage(),
            );
        } catch (DocumentEmailException $e) {
            return response()->json(['message' => $e->getMessage(), 'error' => $e->reason], $e->status());
        }

        // The address the caller typed is theirs to see again; an address
        // taken from the customer record follows OrderResource's rule.
        $data = (new OrderResource($order))->resolve($request);
        if ($request->recipient() !== null) {
            $data['invoice_sent_to'] = $order->invoice_sent_to;
        }

        return response()->json([
            'message' => __('Invoice emailed'),
            'data' => $data,
        ]);
    }

    /**
     * A Y-m-d date filter value, or null when it is missing or not a date,
     * so a malformed filter is ignored instead of reaching the database.
     */
    private function dateFilter(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year) ? $value : null;
    }
}
