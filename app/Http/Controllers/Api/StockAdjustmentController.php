<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Organizations\Support\OrganizationCalendar;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Stock\Exceptions\InsufficientStockException;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Models\StockAdjustmentRequest;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Controllers\Api\Concerns\HandlesApiResponses;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StockAdjustment\StoreStockAdjustmentRequest;
use App\Http\Resources\StockAdjustmentResource;
use App\Support\ListSortColumns;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @tags Stock Adjustments
 */
class StockAdjustmentController extends Controller
{
    use HandlesApiResponses;

    /**
     * List stock adjustments.
     */
    #[QueryParameter('product_id', description: 'Filter by product ID', type: 'integer')]
    #[QueryParameter('type', description: 'Filter by adjustment type', type: 'string', enum: ['manual', 'count', 'damage', 'return', 'transfer'])]
    #[QueryParameter('date_from', description: 'Filter adjustments from this date', type: 'string', example: '2025-01-01')]
    #[QueryParameter('date_to', description: 'Filter adjustments until this date', type: 'string', example: '2025-12-31')]
    #[QueryParameter('sort_by', description: 'Sort field (default: created_at)', type: 'string')]
    #[QueryParameter('sort_dir', description: 'Sort direction: asc or desc (default: desc)', type: 'string', enum: ['asc', 'desc'])]
    #[QueryParameter('per_page', description: 'Items per page (default: 15, max: 100)', type: 'integer')]
    public function index(Request $request): AnonymousResourceCollection
    {
        $organizationId = $request->user()->organization_id;

        $query = StockAdjustment::with(['product', 'user'])
            ->forOrganization($organizationId)
            ->tap(fn ($q) => app(WarehouseAccessService::class)->scopeByLocation($q, $request->user(), 'stock_adjustments.location_id'))
            ->when($request->input('product_id'), function ($query, $productId) {
                $query->forProduct($productId);
            })
            ->when($request->input('type'), function ($query, $type) {
                $query->ofType($type);
            })
            // A date is the organization's day, midnight to midnight in its
            // time zone; a date and time is compared as given.
            ->when($request->input('date_from'), function ($query, $dateFrom) use ($request) {
                $query->where('created_at', '>=', OrganizationCalendar::startOfDay($request->user()->organization, $dateFrom) ?? $dateFrom);
            })
            ->when($request->input('date_to'), function ($query, $dateTo) use ($request) {
                $query->where('created_at', '<=', OrganizationCalendar::endOfDay($request->user()->organization, $dateTo) ?? $dateTo);
            });

        // Sorting (allowlist to prevent SQL injection)
        $allowedSortColumns = ListSortColumns::STOCK_ADJUSTMENTS;
        $sortBy = in_array($request->input('sort_by'), $allowedSortColumns) ? $request->input('sort_by') : 'created_at';
        $sortDir = strtolower((string) $this->filter($request, 'sort_dir')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortBy, $sortDir);

        $perPage = $this->perPage($request);
        $adjustments = $query->paginate($perPage);

        return StockAdjustmentResource::collection($adjustments);
    }

    /**
     * Store a newly created stock adjustment.
     *
     * @param  Request  $request  The incoming HTTP request containing adjustment data
     */
    public function store(StoreStockAdjustmentRequest $request, ApprovalService $approvals): JsonResponse
    {
        $organizationId = $request->user()->organization_id;

        $validated = $request->validated();

        // Verify the product belongs to the organization
        $product = Product::where('id', $validated['product_id'])
            ->where('organization_id', $organizationId)
            ->first();

        if (! $product) {
            return response()->json([
                'message' => __('Product not found'),
                'error' => 'not_found',
            ], 404);
        }

        // A restricted user may only adjust a bin in one of their warehouses.
        app(WarehouseAccessService::class)->authorizeLocation($request->user(), $validated['location_id'] ?? null);

        // The request confirmed the variant belongs to this product; variant
        // stock moves through the variant ledger (adjustVariant).
        $variant = ! empty($validated['product_variant_id'])
            ? ProductVariant::where('product_id', $product->id)->find($validated['product_variant_id'])
            : null;

        // Applied now, or held for approval (202) when the organization's
        // approval rules cover it.
        try {
            $adjustment = $approvals->submitStockAdjustment(
                user: $request->user(),
                product: $product,
                variant: $variant,
                quantity: (int) $validated['quantity'],
                type: $validated['type'],
                reason: $validated['reason'] ?? null,
                notes: $validated['notes'] ?? null,
                locationId: $validated['location_id'] ?? null,
            );
        } catch (InsufficientStockException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => ['quantity' => [$e->getMessage()]],
            ], 422);
        } catch (InvalidStateException $e) {
            // The product started selling by variant after validation ran.
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => ['product_variant_id' => [$e->getMessage()]],
            ], 422);
        }

        if ($adjustment instanceof StockAdjustmentRequest) {
            return response()->json([
                'message' => __('Stock adjustment submitted for approval; stock changes once it is approved'),
                'status' => 'pending_approval',
                'data' => $approvals->describe(ApprovalService::STOCK_ADJUSTMENT, $adjustment->load(['product', 'variant', 'requester'])),
            ], 202);
        }

        $adjustment->load(['product', 'user']);

        return response()->json([
            'message' => __('Stock adjustment created successfully'),
            'data' => new StockAdjustmentResource($adjustment),
        ], 201);
    }

    /**
     * Display the specified stock adjustment.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  StockAdjustment  $stockAdjustment  The stock adjustment to display
     */
    public function show(Request $request, StockAdjustment $stockAdjustment): JsonResponse
    {
        if ($stockAdjustment->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Stock adjustment not found'),
                'error' => 'not_found',
            ], 404);
        }

        app(WarehouseAccessService::class)->authorizeLocation($request->user(), $stockAdjustment->location_id);

        $stockAdjustment->load(['product', 'user']);

        return response()->json([
            'data' => new StockAdjustmentResource($stockAdjustment),
        ]);
    }
}
