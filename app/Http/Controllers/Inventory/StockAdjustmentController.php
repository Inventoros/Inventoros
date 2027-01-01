<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inventory;

use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Catalog\Support\ProductVisibility;
use App\Domains\Manufacturing\Models\WorkOrder;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Support\OrganizationCalendar;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Models\ReturnOrder;
use App\Domains\Stock\Exceptions\InsufficientStockException;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Models\StockAdjustmentRequest;
use App\Domains\Stock\Models\StockAudit;
use App\Domains\Stock\Models\StockTransfer;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Controllers\Controller;
use App\Http\Requests\StockAdjustment\StoreStockAdjustmentRequest;
use App\Support\Search;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller for managing stock adjustments.
 *
 * Handles listing, creating, and viewing stock adjustment records
 * for inventory management.
 */
class StockAdjustmentController extends Controller
{
    public function __construct(private readonly WarehouseAccessService $warehouseAccess) {}

    /**
     * Display a listing of stock adjustments.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function index(Request $request): Response
    {
        // Each filter is a single value: a list is a field error.
        $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'type' => ['nullable', 'string', 'max:50'],
            'product_id' => ['nullable', 'integer'],
            'user_id' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'string', 'max:50'],
            'date_to' => ['nullable', 'string', 'max:50'],
        ]);

        $organizationId = $request->user()->organization_id;

        // Colleagues by name only: their account details need view_users.
        $query = StockAdjustment::with(['product', 'user:id,name'])
            ->forOrganization($organizationId)
            ->tap(fn ($q) => $this->warehouseAccess->scopeByLocation($q, $request->user(), 'stock_adjustments.location_id'))
            ->when($request->input('search'), function ($query, $search) {
                $query->whereHas('product', function ($q) use ($search) {
                    Search::apply($q, ['name', 'sku'], $search);
                });
            })
            ->when($request->input('type'), function ($query, $type) {
                $query->where('type', $type);
            })
            ->when($request->input('product_id'), function ($query, $productId) {
                $query->where('product_id', $productId);
            })
            ->when($request->input('user_id'), function ($query, $userId) {
                $query->where('user_id', $userId);
            })
            // The organization's days, midnight to midnight in its time zone.
            ->when(OrganizationCalendar::startOfDay($request->user()->organization, $request->input('date_from')), function ($query, $from) {
                $query->where('created_at', '>=', $from);
            })
            ->when(OrganizationCalendar::endOfDay($request->user()->organization, $request->input('date_to')), function ($query, $to) {
                $query->where('created_at', '<=', $to);
            })
            ->latest();

        $adjustments = $query->paginate(20)->withQueryString();
        // Without view_products, each adjustment's product is named only.
        ProductVisibility::narrowModels($request->user(), $adjustments->getCollection()->pluck('product'));

        // Get filter options
        $products = Product::withTrashed()->forOrganization($organizationId)
            ->orderBy('name')
            ->get(['id', 'name', 'sku']);

        $users = User::query()->memberOf($organizationId)
            ->orderBy('name')
            ->get(['id', 'name']);

        $types = [
            'manual' => 'Manual Adjustment',
            'order' => 'Order',
            'return' => 'Return',
            'damage' => 'Damage',
            'loss' => 'Loss',
            'recount' => 'Recount',
            'correction' => 'Correction',
            'opening_stock' => 'Opening Stock',
        ];

        return Inertia::render('StockAdjustments/Index', [
            'adjustments' => $adjustments,
            'filters' => $request->only(['search', 'type', 'product_id', 'user_id', 'date_from', 'date_to']),
            'products' => $products,
            'users' => $users,
            'types' => $types,
        ]);
    }

    /**
     * Show the form for creating a new stock adjustment.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function create(Request $request): Response
    {
        $organizationId = $request->user()->organization_id;

        // Each product carries its active variants so the page can adjust a
        // variant, picked by hand or resolved from a scanned variant barcode.
        // Barcodes are included so the product picker can search them.
        // has_variants here means "sold by variant": flagged and with at
        // least one variant that is not deleted. A flagged product with no
        // variant yet is adjusted on its own stock.
        $products = Product::forOrganization($organizationId)
            ->active()
            ->with('activeVariants')
            ->select(['id', 'name', 'sku', 'barcode', 'stock', 'has_variants'])
            ->withExists('variants')
            ->orderBy('name')
            ->get()
            ->map(function (Product $product) {
                $sellsByVariant = (bool) $product->has_variants && (bool) $product->variants_exists;

                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'barcode' => $product->barcode,
                    'stock' => (int) $product->stock,
                    'has_variants' => $sellsByVariant,
                    'variants' => $sellsByVariant
                        ? $product->activeVariants->map(fn (ProductVariant $variant) => [
                            'id' => $variant->id,
                            'title' => $variant->title,
                            'sku' => $variant->sku,
                            'barcode' => $variant->barcode,
                            'stock' => (int) $variant->stock,
                        ])->values()->all()
                        : [],
                ];
            })
            ->values();

        $locations = ProductLocation::forOrganization($organizationId)
            ->active()
            ->tap(fn ($q) => $this->warehouseAccess->scopeLocations($q, $request->user()))
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        $types = [
            'manual' => 'Manual Adjustment',
            'recount' => 'Stock Recount',
            'damage' => 'Damage',
            'loss' => 'Loss',
            'return' => 'Return',
            'correction' => 'Correction',
        ];

        return Inertia::render('StockAdjustments/Create', [
            'products' => $products,
            'types' => $types,
            'locations' => $locations,
            // The product edit page links here to change a product's stock.
            'preselectedProductId' => $request->integer('product_id') ?: null,
        ]);
    }

    /**
     * Store a newly created stock adjustment.
     *
     * @param  Request  $request  The incoming HTTP request containing adjustment data
     * @return RedirectResponse
     */
    public function store(StoreStockAdjustmentRequest $request, ApprovalService $approvals)
    {
        $validated = $request->validated();

        // Get the product and ensure it belongs to the user's organization
        $product = Product::where('id', $validated['product_id'])
            ->forOrganization($request->user()->organization_id)
            ->firstOrFail();

        // A restricted user may only move stock in a bin of one of their
        // warehouses; an adjustment without a bin changes the org-wide total.
        $this->warehouseAccess->authorizeLocation($request->user(), $validated['location_id'] ?? null);

        // The request confirmed the variant belongs to this product; variant
        // stock moves through the variant ledger path.
        $variant = ! empty($validated['product_variant_id'])
            ? ProductVariant::where('product_id', $product->id)->findOrFail($validated['product_variant_id'])
            : null;

        // Applied now, or held for approval when the organization's approval
        // rules cover it. Either way through the one shared service.
        try {
            $result = $approvals->submitStockAdjustment(
                user: $request->user(),
                product: $product,
                variant: $variant,
                quantity: (int) $validated['adjustment_quantity'],
                type: $validated['type'],
                reason: $validated['reason'],
                notes: $validated['notes'] ?? null,
                locationId: $validated['location_id'] ?? null,
            );
        } catch (InsufficientStockException $e) {
            return redirect()->back()
                ->withErrors(['adjustment_quantity' => $e->getMessage()])
                ->withInput();
        } catch (InvalidStateException $e) {
            // The product started selling by variant after validation ran.
            return redirect()->back()
                ->withErrors(['product_variant_id' => $e->getMessage()])
                ->withInput();
        }

        if ($result instanceof StockAdjustmentRequest) {
            return redirect()->route('stock-adjustments.index')
                ->with('success', __('This adjustment needs approval. It was sent to an approver and stock will change once it is approved.'));
        }

        return redirect()->route('stock-adjustments.index')
            ->with('success', __('Stock adjustment created successfully.'));
    }

    /**
     * Display the specified stock adjustment.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  StockAdjustment  $stockAdjustment  The stock adjustment to display
     */
    public function show(Request $request, StockAdjustment $stockAdjustment): Response
    {
        // Ensure the adjustment belongs to the user's organization
        if ($stockAdjustment->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }

        $this->warehouseAccess->authorizeLocation($request->user(), $stockAdjustment->location_id);

        // Who made the adjustment: by name, and by email for users who may
        // view users. The rest of their account is not this page's.
        $stockAdjustment->load(['product', $request->user()->hasPermission('view_users') ? 'user:id,name,email' : 'user:id,name', 'location']);
        ProductVisibility::narrowModels($request->user(), $stockAdjustment->product);

        return Inertia::render('StockAdjustments/Show', [
            'adjustment' => $stockAdjustment,
            'reference' => $this->referenceSummary($stockAdjustment, $request->user()),
        ]);
    }

    /**
     * The record that caused the adjustment (an order, purchase order,
     * return, transfer, audit or work order), named by its number. The
     * record itself is not sent: a stock user may lack the permission for
     * it. The link is set only for a viewer who may open that record.
     *
     * @return array{id: int, number: string|null, url: string|null}|null
     */
    private function referenceSummary(StockAdjustment $stockAdjustment, User $user): ?array
    {
        if ($stockAdjustment->reference_type === null || $stockAdjustment->reference_id === null) {
            return null;
        }

        $reference = $stockAdjustment->reference()->first();

        [$number, $route, $permission] = match (true) {
            $reference instanceof Order => [$reference->order_number, 'orders.show', 'view_orders'],
            $reference instanceof PurchaseOrder => [$reference->po_number, 'purchase-orders.show', 'view_purchase_orders'],
            $reference instanceof ReturnOrder => [$reference->return_number, 'returns.show', 'manage_returns'],
            $reference instanceof StockTransfer => [$reference->transfer_number, 'stock-transfers.show', 'transfer_stock'],
            $reference instanceof StockAudit => [$reference->audit_number, 'stock-audits.show', 'view_stock_audits'],
            $reference instanceof WorkOrder => [$reference->work_order_number, 'work-orders.show', 'manage_stock'],
            default => [null, null, null],
        };

        return [
            'id' => (int) $stockAdjustment->reference_id,
            'number' => $number,
            'url' => $route !== null && $user->hasPermission($permission) ? route($route, $reference) : null,
        ];
    }
}
