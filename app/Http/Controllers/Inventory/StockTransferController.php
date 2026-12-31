<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inventory;

use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Support\ProductVisibility;
use App\Domains\Platform\Exceptions\BusinessRuleException;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\StockTransfer;
use App\Domains\Stock\Services\StockBalanceService;
use App\Domains\Stock\Services\StockTransferService;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Controllers\Controller;
use App\Http\Requests\StockTransfer\StoreStockTransferRequest;
use App\Http\Requests\StockTransfer\UpdateStockTransferRequest;
use App\Support\Search;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller for managing stock transfers between locations.
 *
 * Handles listing, creating, viewing, completing, and cancelling
 * stock transfers for inventory management.
 */
class StockTransferController extends Controller
{
    public function __construct(private readonly WarehouseAccessService $warehouseAccess) {}

    /**
     * Display a listing of stock transfers.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function index(Request $request): Response
    {
        // Each filter is a single value: a list is a field error.
        $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', 'max:50'],
        ]);

        $organizationId = $request->user()->organization_id;
        $activeWarehouseId = session('active_warehouse_id');

        $query = StockTransfer::with(['fromLocation', 'toLocation', 'fromWarehouse', 'toWarehouse', 'transferredBy:id,name', 'items'])
            ->forOrganization($organizationId)
            ->tap(fn ($q) => $this->warehouseAccess->scopeByAnyLocation($q, $request->user(), ['from_location_id', 'to_location_id']))
            ->when($activeWarehouseId, function ($query, $warehouseId) {
                $query->where(function ($q) use ($warehouseId) {
                    $q->where('from_warehouse_id', $warehouseId)
                        ->orWhere('to_warehouse_id', $warehouseId)
                        ->orWhereHas('fromLocation', function ($q2) use ($warehouseId) {
                            $q2->where('warehouse_id', $warehouseId);
                        })
                        ->orWhereHas('toLocation', function ($q2) use ($warehouseId) {
                            $q2->where('warehouse_id', $warehouseId);
                        });
                });
            })
            ->when($request->input('search'), function ($query, $search) {
                Search::apply($query, ['transfer_number'], $search);
            })
            ->when($request->input('status'), function ($query, $status) {
                $query->where('status', $status);
            })
            ->latest();

        $transfers = $query->paginate(20)->withQueryString();

        return Inertia::render('StockTransfers/Index', [
            'pluginComponents' => plugin_slots('stock-transfers.index', ['header', 'footer']),
            'transfers' => $transfers,
            'filters' => $request->only(['search', 'status']),
        ]);
    }

    /**
     * Show the form for creating a new stock transfer.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function create(Request $request): Response
    {
        $organizationId = $request->user()->organization_id;

        // Any location can be a destination (sending stock to another
        // warehouse is allowed); the source must be one the user can access.
        $locations = ProductLocation::forOrganization($organizationId)
            ->active()
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'warehouse_id']);

        $sourceLocationIds = $this->warehouseAccess->isRestricted($request->user())
            ? $locations->filter(fn ($location) => $this->warehouseAccess->canAccessLocation($request->user(), $location))->pluck('id')->values()
            : null;

        $products = Product::forOrganization($organizationId)
            ->active()
            ->orderBy('name')
            ->with('activeVariants:id,product_id,title,sku,barcode,stock')
            ->select(['id', 'name', 'sku', 'barcode', 'stock', 'has_variants'])
            ->withExists('variants')
            ->get();

        // has_variants here means "sold by variant": flagged and with at
        // least one variant that is not deleted (Product::stocksOnVariants()).
        // A flagged product with no variant moves on its own stock.
        $products->each(fn (Product $product) => $product
            ->setAttribute('has_variants', (bool) $product->has_variants && (bool) $product->variants_exists)
            ->makeHidden('variants_exists'));

        // A suggested transfer (from the order fulfillment plan) opens the
        // form filled in; the source must still be one the user can send from.
        $prefill = null;
        if ($request->hasAny(['from_location_id', 'to_location_id', 'product_id'])) {
            $data = $request->validate([
                'from_location_id' => ['required', 'integer'], 'to_location_id' => ['required', 'integer', 'different:from_location_id'],
                'product_id' => ['required', 'integer'], 'product_variant_id' => ['nullable', 'integer'],
                'quantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
            ]);
            $source = $locations->firstWhere('id', (int) $data['from_location_id']);
            $destination = $locations->firstWhere('id', (int) $data['to_location_id']);
            $product = $products->firstWhere('id', (int) $data['product_id']);
            abort_unless($source && $destination && $product, 404);
            $this->warehouseAccess->authorizeLocation($request->user(), $source);
            $variantId = ! empty($data['product_variant_id']) ? (int) $data['product_variant_id'] : null;
            abort_if(($variantId !== null && ! $product->activeVariants->contains('id', $variantId)) || ($product->has_variants && $variantId === null), 422);
            $prefill = [
                'from_location_id' => (int) $source->id, 'to_location_id' => (int) $destination->id,
                'product_id' => (int) $product->id, 'product_variant_id' => $variantId, 'quantity' => (int) $data['quantity'],
            ];
        }

        return Inertia::render('StockTransfers/Create', [
            'prefill' => $prefill,
            'locations' => $locations,
            'sourceLocationIds' => $sourceLocationIds,
            'products' => $products,
        ]);
    }

    /** Availability for the selected source, under the transfer capability. */
    public function sourceStock(Request $request, StockBalanceService $stock): JsonResponse
    {
        $validated = $request->validate(['location_id' => ['required', 'integer', 'min:1']]);
        // StockBalanceService checks both organization ownership and warehouse
        // access before reading balances. No organization-wide fallback.
        $rows = $stock->query($request->user(), ['location_id' => $validated['location_id'], 'include_zero' => true])
            ->get()->map(fn ($row) => [
                'product_id' => (int) $row->product_id,
                'product_variant_id' => $row->product_variant_id === null ? null : (int) $row->product_variant_id,
                'available' => (int) $row->available,
            ]);

        return response()->json(['data' => $rows]);
    }

    /**
     * Store a newly created stock transfer.
     *
     * @return RedirectResponse
     */
    public function store(StoreStockTransferRequest $request, StockTransferService $transfers)
    {
        // Stock can only leave a warehouse the user works in.
        $this->warehouseAccess->authorizeLocation($request->user(), (int) $request->validated()['from_location_id']);

        $transfer = $transfers->create($request->user()->organization_id, $request->user(), $request->validated());

        return redirect()->route('stock-transfers.show', $transfer)
            ->with('success', $transfer->approval_status === StockTransfer::APPROVAL_PENDING
                ? 'Stock transfer created. It needs approval before it can ship or be completed.'
                : 'Stock transfer created successfully.');
    }

    /**
     * Display the specified stock transfer.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  StockTransfer  $stockTransfer  The stock transfer to display
     */
    public function show(Request $request, StockTransfer $stockTransfer): Response
    {
        if ($stockTransfer->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }

        $this->warehouseAccess->authorizeAnyLocation($request->user(), [$stockTransfer->from_location_id, $stockTransfer->to_location_id]);

        $stockTransfer->load(['fromLocation', 'toLocation', 'transferredBy:id,name', 'completer:id,name', 'items.product', 'items.variant', 'approver:id,name', 'reversalTransfer:id,transfer_number', 'reversedTransfer:id,transfer_number,reversal_transfer_id']);
        // Without view_products, each line's product and variant are named only.
        ProductVisibility::narrowModels($request->user(), $stockTransfer->items->pluck('product'));
        ProductVisibility::narrowModels($request->user(), $stockTransfer->items->pluck('variant'));

        return Inertia::render('StockTransfers/Show', [
            'pluginComponents' => plugin_slots('stock-transfers.show', ['header', 'actions', 'footer']),
            'transfer' => $stockTransfer,
            'canDispatch' => $this->warehouseAccess->canAccessLocation($request->user(), $stockTransfer->from_location_id),
            'canReceive' => $this->warehouseAccess->canAccessLocation($request->user(), $stockTransfer->to_location_id),
            'approval' => [
                // A transfer cancelled while it waited has nothing left to decide.
                'can_decide' => $stockTransfer->approval_status === StockTransfer::APPROVAL_PENDING
                    && $stockTransfer->status !== 'cancelled'
                    && app(ApprovalService::class)->canDecide($request->user(), ApprovalService::STOCK_TRANSFER, $stockTransfer),
            ],
        ]);
    }

    /**
     * Update a stock transfer (e.g., status change to in_transit for inter-warehouse).
     *
     * @return RedirectResponse
     */
    public function update(UpdateStockTransferRequest $request, StockTransfer $stockTransfer, StockTransferService $transfers)
    {
        $this->authorizeTransfer($request, $stockTransfer);

        $validated = $request->validated();

        // Handle status change to in_transit
        if (isset($validated['status']) && $validated['status'] === 'in_transit') {
            return $this->transition(
                $stockTransfer,
                fn () => $transfers->ship($stockTransfer, $request->user(), $validated),
                'Stock transfer marked as in transit.',
            );
        }

        return redirect()->route('stock-transfers.show', $stockTransfer);
    }

    public function prepare(Request $request, StockTransfer $stockTransfer, StockTransferService $transfers)
    {
        $this->authorizeTransfer($request, $stockTransfer);

        return $this->transition($stockTransfer, fn () => $transfers->prepare($stockTransfer, $request->user()), 'Stock reserved for transfer.');
    }

    public function ship(Request $request, StockTransfer $stockTransfer, StockTransferService $transfers)
    {
        $this->authorizeTransfer($request, $stockTransfer);
        $data = $request->validate(['shipping_method' => 'nullable|string|max:255', 'tracking_number' => 'nullable|string|max:255', 'estimated_arrival' => 'nullable|date']);

        return $this->transition($stockTransfer, fn () => $transfers->ship($stockTransfer, $request->user(), $data), 'Stock transfer shipped.');
    }

    /**
     * Complete a stock transfer, adjusting stock levels.
     *
     * @return RedirectResponse
     */
    public function complete(Request $request, StockTransfer $stockTransfer, StockTransferService $transfers)
    {
        $this->authorizeTransfer($request, $stockTransfer);

        return $this->transition(
            $stockTransfer,
            fn () => $transfers->complete($stockTransfer, $request->user()),
            'Stock transfer completed.',
        );
    }

    /**
     * Cancel a stock transfer.
     *
     * @return RedirectResponse
     */
    public function cancel(Request $request, StockTransfer $stockTransfer, StockTransferService $transfers)
    {
        $this->authorizeTransfer($request, $stockTransfer);

        return $this->transition(
            $stockTransfer,
            fn () => $transfers->cancel($stockTransfer, $request->user()),
            'Stock transfer has been cancelled.',
        );
    }

    private function authorizeTransfer(Request $request, StockTransfer $stockTransfer): void
    {
        if ($stockTransfer->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }

        $this->warehouseAccess->authorizeAnyLocation($request->user(), [$stockTransfer->from_location_id, $stockTransfer->to_location_id]);
    }

    /**
     * Run a lifecycle transition, flashing the service's refusal as an error.
     */
    private function transition(StockTransfer $stockTransfer, callable $action, string $success): RedirectResponse
    {
        try {
            $action();
        } catch (BusinessRuleException $e) {
            return redirect()->route('stock-transfers.show', $stockTransfer)
                ->with('error', $e->getMessage());
        }

        return redirect()->route('stock-transfers.show', $stockTransfer)
            ->with('success', $success);
    }
}
