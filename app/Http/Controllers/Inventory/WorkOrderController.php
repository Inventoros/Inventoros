<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inventory;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Manufacturing\Models\WorkOrder;
use App\Domains\Manufacturing\Models\WorkOrderItem;
use App\Domains\Manufacturing\Services\WorkOrderService;
use App\Domains\Platform\Exceptions\BusinessRuleException;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Stock\Enums\TrackingType;
use App\Domains\Stock\Models\ProductBatch;
use App\Domains\Stock\Models\ProductSerial;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Controllers\Controller;
use App\Http\Requests\WorkOrder\StoreWorkOrderRequest;
use App\Support\Search;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller for managing assembly work orders.
 *
 * Handles CRUD operations and workflow transitions for work orders
 * including creating, starting, completing, and cancelling. Every stock
 * movement goes through WorkOrderService, shared with the REST API and MCP.
 */
class WorkOrderController extends Controller
{
    /**
     * How many available serials / batches the completion form lists per
     * component line.
     */
    private const PICKER_LIMIT = 500;

    /**
     * Display a listing of work orders.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function index(Request $request): Response
    {
        $organizationId = $request->user()->organization_id;
        $activeWarehouseId = session('active_warehouse_id');

        $query = WorkOrder::with(['product:id,name,sku,thumbnail', 'creator:id,name'])
            ->forOrganization($organizationId)
            // A restricted user sees their warehouses' work orders (and
            // those bound to no warehouse).
            ->accessibleTo($request->user())
            ->when($activeWarehouseId, function ($query, $warehouseId) {
                $query->where('warehouse_id', $warehouseId);
            })
            ->when($request->input('search'), function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    Search::apply($q, ['work_order_number'], $search)
                        ->orWhereHas('product', function ($q2) use ($search) {
                            Search::apply($q2, ['name', 'sku'], $search);
                        });
                });
            })
            ->when($request->input('status'), function ($query, $status) {
                $query->where('status', $status);
            })
            ->latest();

        $workOrders = $query->paginate(20)->withQueryString();

        return Inertia::render('WorkOrders/Index', [
            'pluginComponents' => plugin_slots('work-orders.index', ['header', 'footer']),
            'workOrders' => $workOrders,
            'filters' => $request->only(['search', 'status']),
        ]);
    }

    /**
     * Show the form for creating a new work order.
     *
     * Each assembly carries its component lines per unit (virtual kits
     * exploded the way create() explodes them) and the variants the user can
     * pick for the output and for components stocked by variant.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function create(Request $request, WorkOrderService $workOrders): Response
    {
        $organizationId = $request->user()->organization_id;

        $assemblies = Product::forOrganization($organizationId)
            ->where('type', 'assembly')
            ->active()
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'stock', 'has_variants', 'tracking_type']);

        // Every BOM, kit name and variant list is read up front: a query per
        // assembly made the form slower with each assembly added.
        $workOrders->loadComponentTrees($assemblies);
        $linesByAssembly = $assemblies->mapWithKeys(function (Product $assembly) use ($workOrders) {
            try {
                return [$assembly->id => $workOrders->componentLines($assembly)];
            } catch (InvalidStateException) {
                return [$assembly->id => []];
            }
        });
        $lines = $linesByAssembly->flatten(1);
        $kits = Product::whereKey($lines->pluck('kit_id')->filter()->unique()->values())->get(['id', 'name'])->keyBy('id');
        $variants = ProductVariant::whereIn('product_id', $assemblies->concat($lines->pluck('product'))
            ->filter(fn (Product $product) => (bool) $product->has_variants)
            ->pluck('id')
            ->unique()
            ->values())
            ->orderBy('position')
            ->orderBy('id')
            ->get(['id', 'product_id', 'title', 'sku', 'stock'])
            ->groupBy('product_id');
        $variantOptions = fn (Product $product): array => $product->has_variants
            ? ($variants->get($product->id) ?? collect())->map(fn (ProductVariant $variant) => $variant->only(['id', 'title', 'sku', 'stock']))->values()->all()
            : [];

        $assemblyProducts = $assemblies->map(function (Product $assembly) use ($linesByAssembly, $kits, $variantOptions) {
            return [
                'id' => $assembly->id,
                'name' => $assembly->name,
                'sku' => $assembly->sku,
                'tracking_type' => $this->trackingValue($assembly),
                'variants' => $variantOptions($assembly),
                'components' => collect($linesByAssembly->get($assembly->id, []))->values()->map(fn (array $line, int $index) => [
                    'key' => $index,
                    'product_id' => $line['product']->id,
                    'name' => $line['product']->name,
                    'sku' => $line['product']->sku,
                    'stock' => (int) $line['product']->stock,
                    'tracking_type' => $this->trackingValue($line['product']),
                    'quantity' => round($line['quantity'], 2),
                    'kit' => $line['kit_id'] === null ? null : $kits->get($line['kit_id'])?->only(['id', 'name']),
                    'variants' => $variantOptions($line['product']),
                ])->all(),
            ];
        });

        return Inertia::render('WorkOrders/Create', [
            'assemblyProducts' => $assemblyProducts,
            'warehouses' => app(WarehouseAccessService::class)->accessibleWarehousesQuery($request->user())->orderBy('name')->get(['id', 'name']),
            'preselectedProductId' => $request->integer('product_id') ?: null,
        ]);
    }

    /**
     * Store a newly created work order.
     *
     * Auto-generates WO number and populates items from the assembly's BOM,
     * exploding virtual kits into their components.
     *
     * @param  Request  $request  The incoming HTTP request
     * @return RedirectResponse
     */
    public function store(StoreWorkOrderRequest $request, WorkOrderService $workOrders)
    {
        try {
            $workOrder = $workOrders->create($request->user(), $request->validated());
        } catch (InvalidStateException $e) {
            if (in_array($e->errorCode, ['invalid_product_type', 'no_components'], true)) {
                return redirect()->back()->withErrors(['product_id' => $e->getMessage()])->withInput();
            }

            if ($e->errorCode === 'quantity_too_large') {
                return redirect()->back()->withErrors(['quantity' => $e->getMessage()])->withInput();
            }

            return redirect()->back()->with('error', $e->getMessage())->withInput();
        }

        return redirect()->route('work-orders.show', $workOrder)
            ->with('success', __('Work order created successfully.'));
    }

    /**
     * Display the specified work order.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  WorkOrder  $workOrder  The work order to display
     */
    public function show(Request $request, WorkOrder $workOrder): Response
    {
        $this->authorizeWorkOrder($request, $workOrder);

        $workOrder->load([
            'product:id,name,sku,thumbnail,type,stock,tracking_type,has_variants',
            'variant:id,product_id,title,sku,stock',
            'creator:id,name',
            'warehouse:id,name',
            'items.product:id,name,sku,stock,thumbnail,tracking_type,type',
            'items.variant:id,product_id,title,sku,stock',
            'items.kit:id,name',
            'items.allocations.serial:id,serial_number',
            'items.allocations.batch:id,batch_number,expiry_date',
            'outputs.serial:id,serial_number',
            'outputs.batch:id,batch_number,expiry_date',
            'outputs.variant:id,title,sku',
        ]);

        $picking = $workOrder->status === 'in_progress';

        // Calculate component availability for each item, and for an order
        // in progress list the serials / batches the user can allocate.
        $items = $workOrder->items->map(function (WorkOrderItem $item) use ($picking) {
            $target = $item->variant ?? $item->product;
            $tracking = $item->variant === null && $item->product ? $this->trackingValue($item->product) : TrackingType::NONE->value;

            $item->setAttribute('tracking_type', $tracking);
            $available = $item->product ? app(\App\Domains\Stock\Services\StockReservationService::class)->available($item->product, $item->variant) : 0;
            $item->setAttribute('available_stock', $available);
            $item->setAttribute('is_sufficient', $available >= ((float) $item->quantity_required - (float) $item->quantity_consumed));
            $item->setAttribute('available_serials', $picking && $tracking === TrackingType::SERIAL->value ? $this->availableSerials($item->product) : []);
            $item->setAttribute('available_batches', $picking && $tracking === TrackingType::BATCH->value ? $this->availableBatches($item->product) : []);

            return $item;
        });

        return Inertia::render('WorkOrders/Show', [
            'pluginComponents' => plugin_slots('work-orders.show', ['header', 'actions', 'footer']),
            'workOrder' => $workOrder,
            'items' => $items,
            'outputTrackingType' => $workOrder->product_variant_id === null && $workOrder->product
                ? $this->trackingValue($workOrder->product)
                : TrackingType::NONE->value,
            'allComponentsSufficient' => $items->every(fn ($item) => $item->is_sufficient),
        ]);
    }

    /**
     * Start a work order.
     *
     * Changes status from draft/pending to in_progress after verifying
     * all components have sufficient stock (and tracked units).
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  WorkOrder  $workOrder  The work order to start
     * @return RedirectResponse
     */
    public function start(Request $request, WorkOrder $workOrder)
    {
        $this->authorizeWorkOrder($request, $workOrder);

        try {
            app(WorkOrderService::class)->start($workOrder, $request->user());
        } catch (BusinessRuleException|AuthorizationException $e) {
            return redirect()->route('work-orders.show', $workOrder)->with('error', $e->getMessage());
        }

        return redirect()->route('work-orders.show', $workOrder)
            ->with('success', __('Work order started successfully.'));
    }

    /**
     * Complete a work order.
     *
     * Consumes the components (with the serials / batches the user chose, or
     * picked automatically) and receives the output (with its serials or
     * batch), all or nothing.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  WorkOrder  $workOrder  The work order to complete
     * @return RedirectResponse
     */
    public function complete(Request $request, WorkOrder $workOrder)
    {
        $this->authorizeWorkOrder($request, $workOrder);

        if ($workOrder->status !== 'in_progress') {
            return redirect()->route('work-orders.show', $workOrder)
                ->with('error', __('Only in-progress work orders can be completed.'));
        }

        $validated = $request->validate(WorkOrderService::completionRules($workOrder->quantity));

        try {
            $quantityProduced = app(WorkOrderService::class)->complete($workOrder, $validated, $request->user());
        } catch (BusinessRuleException|AuthorizationException $e) {
            return redirect()->route('work-orders.show', $workOrder)
                ->with('error', $e->getMessage());
        }

        return redirect()->route('work-orders.show', $workOrder)
            ->with('success', __('Work order completed. :count units produced.', ['count' => $quantityProduced]));
    }

    /**
     * Cancel a work order.
     *
     * If the work order recorded any consumption, returns exactly that.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  WorkOrder  $workOrder  The work order to cancel
     * @return RedirectResponse
     */
    public function cancel(Request $request, WorkOrder $workOrder)
    {
        $this->authorizeWorkOrder($request, $workOrder);

        if (! in_array($workOrder->status, ['draft', 'pending', 'in_progress'])) {
            return redirect()->route('work-orders.show', $workOrder)
                ->with('error', __('Only draft, pending, or in-progress work orders can be cancelled.'));
        }

        try {
            app(WorkOrderService::class)->cancel($workOrder, $request->user());
        } catch (BusinessRuleException|AuthorizationException $e) {
            return redirect()->route('work-orders.show', $workOrder)
                ->with('error', $e->getMessage());
        }

        return redirect()->route('work-orders.show', $workOrder)
            ->with('success', __('Work order has been cancelled.'));
    }

    /**
     * Delete a work order.
     *
     * Only draft and cancelled work orders can be deleted: neither has moved
     * stock (a cancelled in-progress order has already had its consumed
     * components restored). Pending, in-progress and completed orders are
     * part of the stock history and must be cancelled instead.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  WorkOrder  $workOrder  The work order to delete
     * @return RedirectResponse
     */
    public function destroy(Request $request, WorkOrder $workOrder, WorkOrderService $workOrders)
    {
        $this->authorizeWorkOrder($request, $workOrder);

        try {
            $workOrders->delete($workOrder, $request->user());
        } catch (InvalidStateException $e) {
            return redirect()->route('work-orders.show', $workOrder)
                ->with('error', $e->getMessage());
        }

        return redirect()->route('work-orders.index')
            ->with('success', __('Work order :number deleted.', ['number' => $workOrder->work_order_number]));
    }

    /**
     * Authorize that the work order belongs to the user's organization and,
     * when it is bound to a warehouse, to one they may access.
     */
    private function authorizeWorkOrder(Request $request, WorkOrder $workOrder): void
    {
        if ($workOrder->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }

        if ($workOrder->warehouse_id !== null) {
            app(WarehouseAccessService::class)->authorizeWarehouse($request->user(), (int) $workOrder->warehouse_id);
        }
    }

    private function trackingValue(Product $product): string
    {
        $type = $product->tracking_type;

        return $type instanceof TrackingType ? $type->value : ($type ?: TrackingType::NONE->value);
    }

    /**
     * @return Collection<int, ProductSerial>
     */
    private function availableSerials(?Product $product): Collection
    {
        if ($product === null) {
            return collect();
        }

        return ProductSerial::where('product_id', $product->id)
            ->where('status', ProductSerial::STATUS_AVAILABLE)
            ->whereNotIn('id', app(\App\Domains\Stock\Services\StockReservationService::class)->heldSerialIds((int) $product->id))
            ->orderBy('id')
            ->limit(self::PICKER_LIMIT)
            ->get(['id', 'serial_number']);
    }

    /**
     * Batches in the order automatic allocation would use them, with the units
     * no reservation holds.
     *
     * @return Collection<int, ProductBatch>
     */
    private function availableBatches(?Product $product): Collection
    {
        if ($product === null) {
            return collect();
        }

        $held = app(\App\Domains\Stock\Services\StockReservationService::class)->reservedByBatch((int) $product->id);

        return ProductBatch::where('product_id', $product->id)
            ->where('quantity', '>', 0)
            ->orderByRaw('expiry_date is null')
            ->orderBy('expiry_date')
            ->orderBy('id')
            ->limit(self::PICKER_LIMIT)
            ->get(['id', 'batch_number', 'quantity', 'expiry_date'])
            ->each(fn (ProductBatch $batch) => $batch->quantity -= $held[$batch->id] ?? 0)
            ->filter(fn (ProductBatch $batch) => $batch->quantity > 0)
            ->values();
    }
}
