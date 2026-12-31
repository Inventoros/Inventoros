<?php

declare(strict_types=1);

namespace App\Http\Controllers\Order;

use App\Domains\Approvals\Support\ApprovalSettings;
use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Catalog\Services\KitSaleService;
use App\Domains\Fulfillment\Services\FulfillmentDocumentService;
use App\Domains\Fulfillment\Services\OrderShippingPanel;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Platform\Exceptions\BusinessRuleException;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Sales\Enums\OrderApprovalStatus;
use App\Domains\Sales\Enums\OrderStatus;
use App\Domains\Sales\Enums\PaymentMethod;
use App\Domains\Sales\Enums\PaymentStatus;
use App\Domains\Sales\Models\Customer;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Services\BackorderService;
use App\Domains\Sales\Services\OrderService;
use App\Domains\Sales\Support\PaymentVisibility;
use App\Domains\Stock\Models\Warehouse;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Order\StoreOrderRequest;
use App\Http\Requests\Order\UpdateOrderRequest;
use App\Http\Resources\OrderResource;
use App\Support\Search;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller for managing orders.
 *
 * Handles CRUD operations for orders including listing,
 * creating, updating, deleting, and order approval workflow.
 */
class OrderController extends Controller
{
    public function __construct(
        protected OrderService $orderService,
    ) {}

    /**
     * Display a listing of orders.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function index(Request $request): Response
    {
        $organizationId = $request->user()->organization_id;
        $canViewPayments = $request->user()->hasPermission(Permission::VIEW_PAYMENTS);

        $activeWarehouseId = session('active_warehouse_id');

        // Orders of the user's warehouses and orders with none, the rule the
        // order changes apply (WarehouseAccessService::canAccessOrder).
        $orders = Order::with(['items', 'warehouse'])
            ->forOrganization($organizationId)
            ->tap(fn ($query) => app(WarehouseAccessService::class)->scopeOrders($query, $request->user()))
            ->when($activeWarehouseId, function ($query, $warehouseId) {
                $query->where('warehouse_id', $warehouseId);
            })
            ->when($request->input('search'), function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    Search::apply($q, ['order_number', 'customer_name', 'customer_email', 'external_id', 'external_reference', 'metadata->channel_order_number', 'metadata->shopify->name'], $search);
                });
            })
            ->when($request->input('status'), function ($query, $status) {
                $query->byStatus($status);
            })
            ->when($request->input('source'), function ($query, $source) {
                $query->bySource($source);
            })
            ->when($request->boolean('backordered'), function ($query) {
                $query->whereNotNull('backordered_at');
            })
            // Filtering by payment status would reveal which orders are paid,
            // so it only applies for users who may see payments.
            ->when($canViewPayments && in_array($request->input('payment_status'), PaymentStatus::values(), true), function ($query) use ($request) {
                $query->where('payment_status', $request->input('payment_status'));
            })
            ->latest('order_date')
            // order_date is a day: the newest order of the day first.
            ->latest('id')
            ->paginate(config('limits.pagination.default'))
            ->withQueryString();

        // Serialize through the canonical API resource so the Inertia list and
        // the REST list expose an identical item shape (P2-15). through()
        // transforms each item while preserving the pagination envelope the
        // frontend pager depends on.
        $orders->through(fn (Order $order) => (new OrderResource($order))->resolve($request));

        // Orders from before payment tracking, offered a bulk "mark paid":
        // how many (cancelled ones and those of other warehouses are skipped
        // by the action, so not counted) and the day after the latest, the
        // default "placed before" date that includes every one of them.
        $untracked = $canViewPayments
            ? Order::where('organization_id', $request->user()->organization_id)
                ->where('payment_status', PaymentStatus::UNTRACKED->value)
                ->where('status', '!=', OrderStatus::CANCELLED->value)
                ->tap(fn ($query) => app(WarehouseAccessService::class)->scopeOrders($query, $request->user()))
                ->toBase()
                ->selectRaw('COUNT(*) as count, MAX(order_date) as latest')
                ->first()
            : null;

        $activeWarehouse = $activeWarehouseId
            ? Warehouse::find($activeWarehouseId)
            : null;

        return Inertia::render('Orders/Index', [
            'orders' => $orders,
            'filters' => $request->only($canViewPayments ? ['search', 'status', 'source', 'payment_status', 'backordered'] : ['search', 'status', 'source', 'backordered']),
            'statuses' => ['pending', 'processing', 'shipped', 'delivered', 'cancelled'],
            'canViewPayments' => $canViewPayments,
            'paymentStatuses' => $canViewPayments ? PaymentStatus::values() : [],
            'canRecordPayments' => $request->user()->hasPermission(Permission::RECORD_PAYMENTS),
            'untrackedOrderCount' => (int) ($untracked->count ?? 0),
            'markPaidBefore' => filled($untracked->latest ?? null)
                ? Carbon::parse($untracked->latest)->addDay()->toDateString()
                : null,
            'sources' => ['manual', 'ebay', 'shopify', 'amazon'],
            'activeWarehouse' => $activeWarehouse,
            'pluginComponents' => [
                'header' => get_page_components('orders.index', 'header'),
                'beforeTable' => get_page_components('orders.index', 'before-table'),
                'footer' => get_page_components('orders.index', 'footer'),
            ],
        ]);
    }

    /**
     * Show the form for creating a new order.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function create(Request $request): Response
    {
        $organizationId = $request->user()->organization_id;

        $products = $this->formProducts($organizationId);

        // Only the warehouses this user works in; a session warehouse they
        // cannot use is never the default.
        $warehouses = Warehouse::forOrganization($organizationId)
            ->tap(fn ($query) => app(WarehouseAccessService::class)->scopeWarehouses($query, $request->user()))
            ->active()
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'is_default']);

        $defaultWarehouseId = $warehouses->firstWhere('id', (int) session('active_warehouse_id'))?->id
            ?? $warehouses->firstWhere('is_default', true)?->id
            ?? $warehouses->first()?->id;

        return Inertia::render('Orders/Create', [
            'products' => $products,
            'warehouses' => $warehouses,
            'defaultWarehouseId' => $defaultWarehouseId,
            // The order's currency: the organization's unless the user picks
            // another (the form switches to a chosen customer's currency).
            'defaultCurrency' => Organization::currencyFor((int) $organizationId),
            'currencies' => collect(StoreOrderRequest::currencyCodes((int) $organizationId))
                ->map(fn (string $code) => ['code' => $code, 'name' => config("currencies.supported.{$code}.name") ?? $code])
                ->values()
                ->all(),
            // New orders wait for approval (and cannot start out shipped)
            // when the organization requires order approval.
            'ordersNeedApproval' => ApprovalSettings::forOrganization((int) $request->user()->organization_id)->ordersEnabled,
        ]);
    }

    /**
     * Store a newly created order.
     *
     * @param  Request  $request  The incoming HTTP request containing order data
     * @return RedirectResponse
     */
    public function store(StoreOrderRequest $request)
    {
        $organizationId = $request->user()->organization_id;

        $validated = $request->validated();

        // Resolve warehouse: explicit > session > org default
        if (empty($validated['warehouse_id'])) {
            $validated['warehouse_id'] = session('active_warehouse_id')
                ?? Warehouse::forOrganization($organizationId)->where('is_default', true)->value('id');
        }

        // Order creation (lock → validate → decrement, wrapped in
        // SequenceNumberRetry) lives in OrderService so every surface — web,
        // REST, GraphQL, MCP — creates orders with identical invariants.
        try {
            $this->orderService->create($validated, $request->user());

            return redirect()->route('orders.index')
                ->with('success', __('Order created successfully.'));
        } catch (ValidationException $e) {
            // Discount problems found while pricing the order are field
            // errors; let Laravel send them back to the form.
            throw $e;
        } catch (QueryException $e) {
            // Database errors carry SQL/table/column details in the
            // message that we don't want to render in an end-user flash
            // banner ("violates unique constraint
            // orders_organization_id_order_number_unique"). Log the full
            // detail for operators, surface a generic message to the user.
            Log::error('Order create failed with database error', [
                'organization_id' => $request->user()->organization_id,
                'user_id' => $request->user()->id,
                'sql_state' => $e->errorInfo[0] ?? null,
                'error' => $e->getMessage(),
            ]);

            return redirect()->back()
                ->withInput()
                ->with('error', __('Could not save the order due to a database error. Please try again, or contact support if the problem persists.'));
        } catch (BusinessRuleException $e) {
            // Business-rule exceptions thrown inside the transaction
            // (insufficient stock, unknown product, etc.) carry safe
            // messages we intentionally surface to the user.
            return redirect()->back()
                ->withInput()
                ->with('error', $e->getMessage());
        }
    }

    /**
     * Display the specified order.
     *
     * @param  Order  $order  The order to display
     */
    public function show(Order $order): Response
    {
        $order->load(['items.product', 'items.variant', 'items.kitComponents.componentProduct' => fn ($query) => $query->withTrashed(), 'organization', 'creator', 'approver']);

        // Ensure user can only view orders from their organization
        if ($order->organization_id !== auth()->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }
        app(WarehouseAccessService::class)->authorizeOrder(auth()->user(), $order->warehouse_id);

        $canViewPayments = auth()->user()->hasPermission(Permission::VIEW_PAYMENTS);
        if ($canViewPayments) {
            $order->load(['payments' => fn ($query) => $query->with(['user', 'voider'])->orderBy('paid_at')->orderBy('id')]);
        }

        // Check if user can approve orders
        $canApprove = auth()->user()->hasPermission('approve_orders');

        return Inertia::render('Orders/Show', [
            // Canonical API resource shape, so the detail page and the REST
            // endpoint expose the same order shape (P2-15).
            'order' => $this->withKitComponents($order, (new OrderResource($order))->resolve(request())),
            'canApprove' => $canApprove,
            // False when the order never needed approval (the organization
            // does not require it): the page hides the approval card.
            'approvalRequired' => $order->approval_status !== OrderApprovalStatus::NOT_REQUIRED,
            'awaitingApproval' => $order->isPendingApproval(),
            'canPrintPickList' => app(FulfillmentDocumentService::class)->canPrintPickList($order)
                && app(WarehouseAccessService::class)->canAccessWarehouse(auth()->user(), $order->warehouse_id),
            'canRecordPayments' => $canViewPayments && auth()->user()->hasPermission(Permission::RECORD_PAYMENTS),
            'paymentMethods' => $canViewPayments
                ? array_map(fn (PaymentMethod $method) => ['value' => $method->value, 'label' => $method->label()], PaymentMethod::cases())
                : [],
            // Shipments and the "Ship" modal data (null without view_shipments).
            ...app(OrderShippingPanel::class)->forOrder($order, auth()->user()),
            'pluginComponents' => [
                'header' => get_page_components('orders.show', 'header'),
                'actions' => get_page_components('orders.show', 'actions'),
                'sidebar' => get_page_components('orders.show', 'sidebar'),
                'tabs' => get_page_components('orders.show', 'tabs'),
                'footer' => get_page_components('orders.show', 'footer'),
            ],
        ]);
    }

    /**
     * Show the form for editing the specified order.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Order  $order  The order to edit
     */
    public function edit(Request $request, Order $order): Response
    {
        // Ensure user can only edit orders from their organization
        if ($order->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }
        app(WarehouseAccessService::class)->authorizeOrder($request->user(), $order->warehouse_id);

        $organizationId = $request->user()->organization_id;

        // Load each line's variant (so the form can show and round-trip it)
        // and the linked customer (so the customer picker starts on it).
        $order->load(['items.variant', 'customer']);
        PaymentVisibility::hideOnOrders($request->user(), $order);

        // The picker needs only what the customer lookup returns. Editing an
        // order does not need view_customers, so the rest of the customer
        // record (tax ID, credit limit, terms, notes) stays server side.
        $customer = $order->customer;
        $order->unsetRelation('customer');

        // Keep the variants the order already uses selectable even if they
        // have since been deactivated, so editing the order doesn't force a
        // switch away from them.
        $products = $this->formProducts(
            $organizationId,
            $order->items->pluck('product_variant_id')->filter()->all(),
        );

        return Inertia::render('Orders/Edit', [
            'order' => [...$order->toArray(), 'customer' => $customer ? $this->customerPickerFields($customer) : null],
            // The tax entered for the whole order, without the line taxes
            // order.tax already includes, so saving the form unchanged does
            // not add the line taxes a second time.
            'orderLevelTax' => $this->orderService->orderLevelTax($order),
            'products' => $products,
            'awaitingApproval' => $order->isPendingApproval(),
            // Y-m-d while preorder items hold the order from shipping.
            'awaitingRelease' => $order->awaitingReleaseUntil()?->toDateString(),
        ]);
    }

    /**
     * Update the specified order.
     *
     * @param  Request  $request  The incoming HTTP request containing updated order data
     * @param  Order  $order  The order to update
     * @return RedirectResponse
     */
    public function update(UpdateOrderRequest $request, Order $order)
    {
        // Ensure user can only update orders from their organization
        if ($order->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }
        // Cancelling an order that gives no stock back never reaches the
        // restock checks, so the order's warehouse is checked here.
        app(WarehouseAccessService::class)->authorizeOrder($request->user(), $order->warehouse_id);

        $validated = $request->validated();

        try {
            DB::transaction(function () use ($validated, $order) {
                // Lock and re-read the order inside the transaction so a
                // double-submit or a concurrent ship/cancel can't be acted on
                // against a stale, pre-transaction model (e.g. restock twice).
                $order = Order::whereKey($order->getKey())->lockForUpdate()->firstOrFail();

                $isCancelling = $validated['status'] === 'cancelled'
                    && $order->status !== OrderStatus::CANCELLED;

                // Status only moves forward (see Order::statusTransitionError()):
                // a cancelled order's stock was already restored, and a shipped
                // or delivered order's goods have left, so neither can be moved
                // back. Cancelling is checked by OrderService::cancel().
                $transitionError = $isCancelling ? null : $order->transitionErrorTo($validated['status'] ?? null);
                if ($transitionError !== null) {
                    throw new InvalidStateException($transitionError, 'invalid_state_transition');
                }

                if ($isCancelling) {
                    // The same cancel REST and GraphQL use: refuses an order
                    // whose goods have left or that has an open return, closes
                    // its open shipments, and gives back only the stock the
                    // order still holds. The line items stay as a record.
                    // Refusals are RuntimeExceptions, flashed by the catch below.
                    $order = $this->orderService->cancel($order);
                } else {
                    // Any other edit replaces the lines wholesale through the
                    // audited fulfilment paths (bin consume + serial/batch
                    // allocation + variant-aware ledger), so quantity changes and
                    // added/removed lines cannot drift the per-location breakdown
                    // or the tracked records the way a hand-rolled per-line adjust
                    // did. InsufficientStock / InvalidOrderItem both extend
                    // RuntimeException and are flashed by the catch below.
                    $this->orderService->replaceItems(
                        $order,
                        $validated['items'],
                    );
                }

                // Recompute every total on the server from the stored lines
                // (discounts, tax, shipping). A bad discount, or a total cut
                // below what has already been paid, throws a
                // ValidationException that rolls the edit back and returns
                // the field errors to the form.
                $this->orderService->recalculateTotals(
                    $order,
                    $validated['discount_type'] ?? null,
                    $validated['discount_value'] ?? null,
                    $validated['tax'] ?? 0,
                    $validated['shipping'] ?? 0,
                );
                unset($validated['discount_type'], $validated['discount_value'], $validated['tax'], $validated['shipping']);

                // Update order timestamps based on status
                if ($validated['status'] === 'shipped' && ! $order->shipped_at) {
                    $validated['shipped_at'] = now();
                } elseif ($validated['status'] === 'delivered' && ! $order->delivered_at) {
                    $validated['delivered_at'] = now();
                }

                $order->update($validated);
            });
        } catch (BusinessRuleException $e) {
            // Guard failures (e.g. cancelling a shipped order, insufficient
            // stock on an item increase) flash an error rather than 500ing.
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->route('orders.index')
            ->with('success', __('Order updated successfully.'));
    }

    /**
     * Remove the specified order.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Order  $order  The order to delete
     * @return RedirectResponse
     */
    public function destroy(Request $request, Order $order)
    {
        // Ensure user can only delete orders from their organization
        if ($order->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }
        // A cancelled or shipped order restocks nothing, so deleting it never
        // reaches the restock checks: check the order's warehouse here.
        app(WarehouseAccessService::class)->authorizeOrder($request->user(), $order->warehouse_id);

        try {
            DB::transaction(function () use ($order) {
                // Restock only when the units are still on hand and unreturned. The
                // service re-reads the locked status so a shipped/delivered order
                // (goods gone) or an already-cancelled order (already restocked)
                // isn't restocked into phantom inventory.
                $this->orderService->restockForDeletion($order);

                $order->delete();
            });
        } catch (BusinessRuleException $e) {
            // e.g. a partially shipped order, whose shipped units cannot be restocked.
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->route('orders.index')
            ->with('success', __('Order deleted successfully.'));
    }

    /**
     * Approve an order.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Order  $order  The order to approve
     * @return RedirectResponse
     */
    public function approve(Request $request, Order $order)
    {
        // Ensure user can only approve orders from their organization
        if ($order->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }

        // Check if order is pending approval
        if (! $order->isPendingApproval()) {
            return redirect()->back()->with('error', __('Order has already been processed.'));
        }

        $validated = $request->validate([
            'notes' => 'nullable|string|max:500',
        ]);

        try {
            $this->orderService->approve($order, $request->user(), $validated['notes'] ?? null);
        } catch (BusinessRuleException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', __('Order approved successfully.'));
    }

    /**
     * Reject an order.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Order  $order  The order to reject
     * @return RedirectResponse
     */
    public function reject(Request $request, Order $order)
    {
        // Ensure user can only reject orders from their organization
        if ($order->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }

        // Check if order is pending approval
        if (! $order->isPendingApproval()) {
            return redirect()->back()->with('error', __('Order has already been processed.'));
        }

        $validated = $request->validate([
            'notes' => 'required|string|max:500',
        ]);

        try {
            $this->orderService->reject($order, $request->user(), $validated['notes']);
        } catch (BusinessRuleException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', __('Order rejected.'));
    }

    /**
     * Fulfil an order's outstanding backorders from stock that has arrived. The
     * order screen offers this once stock is available; it reconciles as far as
     * the current available stock allows and clears the backorder when done.
     */
    public function fulfillBackorder(Request $request, Order $order)
    {
        if ($order->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }
        app(WarehouseAccessService::class)->authorizeOrder($request->user(), $order->warehouse_id);

        try {
            app(BackorderService::class)->reconcileOrder($order, $request->user());
        } catch (BusinessRuleException $e) {
            // e.g. the stock sits in bins the order's warehouse cannot draw
            // from, or a reservation took it: flash rather than 500.
            return redirect()->back()->with('error', $e->getMessage());
        } catch (AuthorizationException $e) {
            // The stock is in bins this user's warehouse access does not
            // cover; someone with access to them can fulfil it.
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', __('Backorders fulfilled where stock allowed.'));
    }

    /**
     * Search the organization's active customers for the order form's
     * customer picker. Returns the fields the form copies onto the order.
     */
    public function customerLookup(Request $request): JsonResponse
    {
        $term = trim((string) $request->input('q', ''));

        $customers = Customer::forOrganization($request->user()->organization_id)
            ->active()
            ->when($term !== '', fn ($query) => Search::apply($query, ['name', 'code', 'email', 'company_name', 'contact_name'], $term))
            ->orderBy('name')
            ->limit(20)
            ->get()
            ->map(fn (Customer $customer) => $this->customerPickerFields($customer));

        return response()->json(['customers' => $customers->values()]);
    }

    /**
     * What the order form's customer picker gets for a customer, from the
     * lookup and for the customer already linked on the edit page.
     *
     * @return array<string, mixed>
     */
    private function customerPickerFields(Customer $customer): array
    {
        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'code' => $customer->code,
            'company_name' => $customer->company_name,
            'email' => $customer->email,
            'shipping_address' => $customer->full_shipping_address,
            'billing_address' => $customer->full_billing_address,
            'currency' => filled($customer->currency) ? strtoupper(trim((string) $customer->currency)) : null,
        ];
    }

    /**
     * The sellable products for the order form, each with its active
     * variants so a variant-tracked product can be sold line by line.
     *
     * @param  array<int, int>  $keepVariantIds  inactive variants to include anyway (lines already on the order)
     * @return array<int, array<string, mixed>>
     */
    private function formProducts(int $organizationId, array $keepVariantIds = []): array
    {
        $products = Product::forOrganization($organizationId)
            ->active()
            ->with(['variants' => fn ($query) => $query->where(function ($q) use ($keepVariantIds) {
                $q->where('is_active', true);
                if ($keepVariantIds !== []) {
                    $q->orWhereIn('id', $keepVariantIds);
                }
            })])
            ->orderBy('name')
            ->select(['id', 'organization_id', 'name', 'sku', 'barcode', 'type', 'price', 'currency', 'price_in_currencies', 'tax_rate', 'stock', 'has_variants', 'category_id', 'location_id'])
            ->withExists('variants')
            ->get();

        // A kit's own stock is never sold: it offers how many can be made from
        // its components (0 when it cannot be sold), worked out once for all kits.
        $kits = $products->where('type', 'kit');
        $makeable = $kits->isEmpty() ? [] : app(KitSaleService::class)->breakdownFor($kits->values());

        return $products
            ->map(fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'barcode' => $product->barcode,
                'price' => $product->price,
                // A line in another currency is prefilled from these, as
                // OrderService prices a line sent without a unit price.
                'currency' => filled($product->currency) ? strtoupper(trim((string) $product->currency)) : Organization::currencyFor($organizationId),
                'prices' => (object) array_change_key_case(array_filter((array) ($product->price_in_currencies ?? []), 'is_numeric'), CASE_UPPER),
                // Pre-fills a new line's tax rate (variants share it).
                'tax_rate' => $product->tax_rate,
                'stock' => $product->type === 'kit' ? (int) ($makeable[$product->id]['available'] ?? 0) : (int) $product->stock,
                'is_kit' => $product->type === 'kit',
                // The component that runs out first, so a short kit says why.
                'limited_by' => $product->type === 'kit'
                    ? collect($makeable[$product->id]['components'] ?? [])->firstWhere('limiting', true)['name'] ?? null
                    : null,
                // Sold by variant: flagged and with a variant that is not
                // deleted (Product::stocksOnVariants()). A flagged product
                // with no variant is sold by the product.
                'has_variants' => (bool) $product->has_variants && (bool) $product->variants_exists,
                'variants' => $product->has_variants && $product->variants_exists
                    ? $product->variants->map(fn (ProductVariant $variant) => [
                        'id' => $variant->id,
                        'title' => $variant->title,
                        'sku' => $variant->sku,
                        'barcode' => $variant->barcode,
                        'stock' => (int) $variant->stock,
                        'price' => $variant->price ?? $product->price,
                        // Whether the variant has a price of its own (only
                        // valid in the product's currency).
                        'own_price' => $variant->price !== null,
                        'is_active' => (bool) $variant->is_active,
                    ])->values()->all()
                    : [],
            ])
            ->values()
            ->all();
    }

    /**
     * Adds each kit line's snapshot components (what the sale took) to the
     * order's resolved item rows, as `kit_components`.
     *
     * @param  array<string, mixed>  $data  the resolved OrderResource
     * @return array<string, mixed>
     */
    private function withKitComponents(Order $order, array $data): array
    {
        $byItem = $order->items->mapWithKeys(fn ($item) => [
            $item->id => $item->kitComponents
                ->map(fn ($row) => [
                    'product_id' => $row->component_product_id,
                    'name' => $row->componentProduct?->name,
                    'sku' => $row->componentProduct?->sku,
                    'quantity_per_kit' => $row->quantity_per_kit,
                    'quantity_taken' => $row->quantity_taken,
                ])
                ->values()
                ->all(),
        ]);

        $data['items'] = array_map(
            fn (array $row) => $row + ['kit_components' => $byItem[$row['id']] ?? []],
            $data['items'] ?? [],
        );

        return $data;
    }
}
