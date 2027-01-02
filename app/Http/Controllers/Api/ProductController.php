<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Services\ProductService;
use App\Domains\Catalog\Support\ProductSearch;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Stock\Services\StockReservationService;
use App\Http\Controllers\Api\Concerns\HandlesApiResponses;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Product\StoreProductRequest;
use App\Http\Requests\Api\Product\UpdateProductRequest;
use App\Http\Resources\ProductResource;
use App\Support\ListSortColumns;
use App\Support\Search;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

/**
 * @tags Products
 */
class ProductController extends Controller
{
    use HandlesApiResponses;

    public function __construct(protected ProductService $productService) {}

    /**
     * List products.
     */
    #[QueryParameter('search', description: 'Search by name, SKU, or barcode', type: 'string')]
    #[QueryParameter('category_id', description: 'Filter by category ID', type: 'integer')]
    #[QueryParameter('location_id', description: 'Filter by location ID', type: 'integer')]
    #[QueryParameter('warehouse_id', description: 'Filter by warehouse ID (products in locations belonging to this warehouse)', type: 'integer')]
    #[QueryParameter('is_active', description: 'Filter by active status', type: 'boolean')]
    #[QueryParameter('low_stock', description: 'Show only products below minimum stock', type: 'boolean')]
    #[QueryParameter('sort_by', description: 'Sort field (default: created_at)', type: 'string', example: 'name')]
    #[QueryParameter('sort_dir', description: 'Sort direction: asc or desc (default: desc)', type: 'string', enum: ['asc', 'desc'])]
    #[QueryParameter('per_page', description: 'Items per page (default: 15, max: 100)', type: 'integer')]
    public function index(Request $request): AnonymousResourceCollection
    {
        $organizationId = $request->user()->organization_id;

        $query = Product::with(['category', 'location', 'suppliers'])
            ->forOrganization($organizationId)
            ->when($request->input('warehouse_id'), function ($query, $warehouseId) {
                $query->whereHas('location', function ($q) use ($warehouseId) {
                    $q->where('warehouse_id', $warehouseId);
                });
            })
            ->when($this->filter($request, 'search'), function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    Search::apply($q, ['name', 'sku', 'barcode'], $search);

                    ProductSearch::applyPluginFilter($q, (string) $search);
                });
            })
            ->when($request->input('category_id'), function ($query, $categoryId) {
                $query->where('category_id', $categoryId);
            })
            ->when($request->input('location_id'), function ($query, $locationId) {
                $query->where('location_id', $locationId);
            })
            ->when($request->input('is_active') !== null, function ($query) use ($request) {
                $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
            })
            ->when($request->input('low_stock'), function ($query) {
                $query->lowStock();
            });

        // Sorting (allowlist to prevent SQL injection)
        $allowedSortColumns = ListSortColumns::PRODUCTS;
        $sortBy = in_array($request->input('sort_by'), $allowedSortColumns) ? $request->input('sort_by') : 'created_at';
        $sortDir = strtolower((string) $this->filter($request, 'sort_dir')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortBy, $sortDir);

        $perPage = $this->perPage($request);
        $products = $query->paginate($perPage);

        // reserved_stock / available_stock for the page in one query.
        app(StockReservationService::class)->preloadReserved($products->getCollection());

        return ProductResource::collection($products);
    }

    /**
     * Store a newly created product.
     *
     * @param  Request  $request  The incoming HTTP request containing product data
     */
    public function store(StoreProductRequest $request): JsonResponse
    {
        $organizationId = $request->user()->organization_id;

        $validated = $request->validated();

        $validated['organization_id'] = $organizationId;
        $validated['is_active'] = $validated['is_active'] ?? true;
        $validated['stock'] = $validated['stock'] ?? 0;
        $validated['tracking_type'] = $validated['tracking_type'] ?? 'none';

        // Route through the shared ProductService so the REST surface handles
        // variants, options, and base64 images identically to the web surface
        // instead of silently dropping them.
        $product = $this->productService->create($validated);
        $product->load(['category', 'location', 'suppliers']);

        return response()->json([
            'message' => __('Product created successfully'),
            'data' => new ProductResource($product),
        ], 201);
    }

    /**
     * Display the specified product.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Product  $product  The product to display
     */
    public function show(Request $request, Product $product): JsonResponse
    {
        // Ensure the product belongs to the user's organization
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Product not found'),
                'error' => 'not_found',
            ], 404);
        }

        $product->load(['category', 'location', 'suppliers']);

        return response()->json([
            'data' => new ProductResource($product),
        ]);
    }

    /**
     * Update the specified product.
     *
     * @param  Request  $request  The incoming HTTP request containing updated product data
     * @param  Product  $product  The product to update
     */
    public function update(UpdateProductRequest $request, Product $product): JsonResponse
    {
        // Ensure the product belongs to the user's organization
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Product not found'),
                'error' => 'not_found',
            ], 404);
        }

        $validated = $request->validated();
        $wasFlagged = (bool) $product->has_variants;

        try {
            $product = $this->productService->update($product, $validated);
        } catch (InvalidStateException $e) {
            // The change would hide stock (variants on or off, or a stocked
            // variant removed) or change the tracking type of a product
            // holding units, reported on the field that changed.
            $field = ProductService::variantModeErrorField($e, $wasFlagged, $validated);

            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }
        $product->load(['category', 'location', 'suppliers']);

        return response()->json([
            'message' => __('Product updated successfully'),
            'data' => new ProductResource($product),
        ]);
    }

    /**
     * Remove the specified product.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Product  $product  The product to delete
     */
    public function destroy(Request $request, Product $product): JsonResponse
    {
        // Ensure the product belongs to the user's organization
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Product not found'),
                'error' => 'not_found',
            ], 404);
        }

        $product->delete();

        return response()->json([
            'message' => __('Product deleted successfully'),
        ]);
    }
}
