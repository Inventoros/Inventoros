<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Catalog\Services\ProductService;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Stock\Exceptions\InsufficientStockException;
use App\Domains\Stock\Models\StockAdjustmentRequest;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ProductVariant\StoreProductVariantRequest;
use App\Http\Requests\Api\ProductVariant\UpdateProductVariantRequest;
use App\Http\Resources\ProductVariantResource;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * @tags Product Variants
 */
class ProductVariantController extends Controller
{
    /**
     * List variants for a product.
     */
    #[QueryParameter('is_active', description: 'Filter by active status', type: 'boolean')]
    #[QueryParameter('low_stock', description: 'Show only variants below minimum stock', type: 'boolean')]
    public function index(Request $request, Product $product): AnonymousResourceCollection|JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => __('Product not found'), 'error' => 'not_found'], 404);
        }

        $variants = $product->variants()
            ->when($request->input('is_active') !== null, function ($query) use ($request) {
                $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
            })
            ->when($request->input('low_stock'), function ($query) {
                $query->lowStock();
            })
            ->ordered()
            ->get();

        return ProductVariantResource::collection($variants);
    }

    /**
     * Store a newly created variant.
     *
     * @param  Request  $request  The incoming HTTP request containing variant data
     * @param  Product  $product  The product to create variant for
     */
    public function store(StoreProductVariantRequest $request, Product $product): JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => __('Product not found'), 'error' => 'not_found'], 404);
        }

        $validated = $request->validated();

        $validated['product_id'] = $product->id;
        $validated['organization_id'] = $product->organization_id;
        $validated['stock'] = $validated['stock'] ?? 0;
        $validated['is_active'] = $validated['is_active'] ?? true;
        $validated['position'] = $validated['position'] ?? $product->variants()->count();

        try {
            $variant = DB::transaction(function () use ($product, $validated, $request) {
                $sellsByVariant = $product->stocksOnVariants();

                $variant = ProductVariant::create($validated);
                app(ProductService::class)->authorizeNewVariantStock($product, $variant, 'stock', $request->user());
                app(ProductService::class)->recordOpeningVariantStock($variant);

                // The first variant moves the product's stock onto variants;
                // its own stock would stop counting.
                if (! $sellsByVariant) {
                    app(ProductService::class)->assertProductHoldsNoStock($product);
                }

                // Mark product as having variants
                if (! $product->has_variants) {
                    $product->update(['has_variants' => true]);
                }

                return $variant;
            });
        } catch (InvalidStateException $e) {
            return response()->json(['message' => $e->getMessage(), 'error' => $e->errorCode], 422);
        }

        return response()->json([
            'message' => __('Variant created successfully'),
            'data' => new ProductVariantResource($variant),
        ], 201);
    }

    /**
     * Display the specified variant.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Product  $product  The parent product
     * @param  ProductVariant  $variant  The variant to display
     */
    public function show(Request $request, Product $product, ProductVariant $variant): JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => __('Product not found'), 'error' => 'not_found'], 404);
        }

        if ($variant->product_id !== $product->id) {
            return response()->json(['message' => __('Variant not found'), 'error' => 'not_found'], 404);
        }

        return response()->json([
            'data' => new ProductVariantResource($variant),
        ]);
    }

    /**
     * Update the specified variant.
     *
     * @param  Request  $request  The incoming HTTP request containing updated variant data
     * @param  Product  $product  The parent product
     * @param  ProductVariant  $variant  The variant to update
     */
    public function update(UpdateProductVariantRequest $request, Product $product, ProductVariant $variant): JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => __('Product not found'), 'error' => 'not_found'], 404);
        }

        if ($variant->product_id !== $product->id) {
            return response()->json(['message' => __('Variant not found'), 'error' => 'not_found'], 404);
        }

        $validated = $request->validated();

        try {
            DB::transaction(function () use ($variant, $validated) {
                // Deactivating a stocked variant would take its units out
                // of the product's count with no ledger row.
                $variant->newQuery()->whereKey($variant->id)->lockForUpdate()->first();
                app(ProductService::class)->assertDeactivationHidesNoStock($variant->refresh(), $validated);

                $variant->update($validated);
            });
        } catch (InvalidStateException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => $e->errorCode,
                'errors' => ['is_active' => [$e->getMessage()]],
            ], 422);
        }

        return response()->json([
            'message' => __('Variant updated successfully'),
            'data' => new ProductVariantResource($variant),
        ]);
    }

    /**
     * Remove the specified variant.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Product  $product  The parent product
     * @param  ProductVariant  $variant  The variant to delete
     */
    public function destroy(Request $request, Product $product, ProductVariant $variant): JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => __('Product not found'), 'error' => 'not_found'], 404);
        }

        if ($variant->product_id !== $product->id) {
            return response()->json(['message' => __('Variant not found'), 'error' => 'not_found'], 404);
        }

        // A variant with stock or history keeps its row: deleting it would
        // strand the stock and orphan the lines that point at it.
        if (app(ProductService::class)->variantIdsInUse([$variant->id]) !== []) {
            // A stocked variant cannot be deactivated either, so only a
            // variant kept for its history is pointed to is_active.
            return response()->json([
                'message' => (int) $variant->stock !== 0
                    ? __(ProductService::VARIANT_HOLDS_STOCK_DELETE_MESSAGE)
                    : ProductService::VARIANT_IN_USE_MESSAGE,
                'error' => 'variant_in_use',
            ], 422);
        }

        DB::transaction(function () use ($product, $variant) {
            $variant->delete();

            // If no more variants, mark product as not having variants
            if ($product->variants()->count() === 0) {
                $product->update(['has_variants' => false]);
            }
        });

        return response()->json([
            'message' => __('Variant deleted successfully'),
        ]);
    }

    /**
     * Adjust stock for a variant.
     *
     * @param  Request  $request  The incoming HTTP request containing adjustment data
     * @param  Product  $product  The parent product
     * @param  ProductVariant  $variant  The variant to adjust stock for
     */
    public function adjustStock(Request $request, Product $product, ProductVariant $variant, ApprovalService $approvals): JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => __('Product not found'), 'error' => 'not_found'], 404);
        }

        if ($variant->product_id !== $product->id) {
            return response()->json(['message' => __('Variant not found'), 'error' => 'not_found'], 404);
        }

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'not_in:0', 'between:-2147483648,2147483647'],
            'location_id' => ['nullable', 'integer', Rule::exists('product_locations', 'id')->where('organization_id', $product->organization_id)->whereNull('deleted_at')],
            'type' => ['required', 'string', 'in:increase,decrease,recount,damage,return,received'],
            'reason' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $locationId = isset($validated['location_id']) ? (int) $validated['location_id'] : $product->location_id;
        app(WarehouseAccessService::class)->authorizeLocation($request->user(), $locationId);

        // Applied now, or held for approval (202) when the organization's
        // approval rules cover it: the same path every other manual
        // adjustment surface takes.
        try {
            $adjustment = $approvals->submitStockAdjustment(
                user: $request->user(),
                product: $product,
                variant: $variant,
                quantity: (int) $validated['quantity'],
                type: $validated['type'],
                reason: $validated['reason'] ?? null,
                notes: $validated['notes'] ?? null,
                locationId: $locationId,
            );
        } catch (InsufficientStockException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => ['quantity' => [$e->getMessage()]],
            ], 422);
        }

        if ($adjustment instanceof StockAdjustmentRequest) {
            return response()->json([
                'message' => __('Stock adjustment submitted for approval; stock changes once it is approved'),
                'status' => 'pending_approval',
                'data' => new ProductVariantResource($variant->refresh()),
                'request' => $approvals->describe(ApprovalService::STOCK_ADJUSTMENT, $adjustment->load(['product', 'variant', 'requester'])),
            ], 202);
        }

        $variant->refresh();

        return response()->json([
            'message' => __('Stock adjusted successfully'),
            'data' => new ProductVariantResource($variant),
            'adjustment' => [
                'id' => $adjustment->id,
                'quantity_before' => $adjustment->quantity_before,
                'quantity_after' => $adjustment->quantity_after,
                'adjustment_quantity' => $adjustment->adjustment_quantity,
            ],
        ]);
    }

    /**
     * Bulk create variants from option combinations.
     *
     * @param  Request  $request  The incoming HTTP request containing multiple variant data
     * @param  Product  $product  The product to create variants for
     */
    public function bulkCreate(Request $request, Product $product): JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => __('Product not found'), 'error' => 'not_found'], 404);
        }

        $validated = $request->validate([
            'variants' => ['required', 'array', 'min:1'],
            'variants.*.sku' => ['nullable', 'string', 'max:255'],
            'variants.*.barcode' => ['nullable', 'string', 'max:255'],
            'variants.*.option_values' => ['required', 'array'],
            'variants.*.price' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'variants.*.purchase_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'variants.*.stock' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'variants.*.is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $variants = DB::transaction(function () use ($product, $validated, $request) {
                $sellsByVariant = $product->stocksOnVariants();
                $created = [];
                $position = $product->variants()->count();

                foreach ($validated['variants'] as $index => $variantData) {
                    $variantData['product_id'] = $product->id;
                    $variantData['organization_id'] = $product->organization_id;
                    $variantData['stock'] = $variantData['stock'] ?? 0;
                    $variantData['is_active'] = $variantData['is_active'] ?? true;
                    $variantData['position'] = $position++;

                    $variant = ProductVariant::create($variantData);
                    app(ProductService::class)->authorizeNewVariantStock($product, $variant, "variants.{$index}.stock", $request->user());
                    app(ProductService::class)->recordOpeningVariantStock($variant);
                    $created[] = $variant;
                }

                // The first variants move the product's stock onto variants;
                // its own stock would stop counting.
                if (! $sellsByVariant) {
                    app(ProductService::class)->assertProductHoldsNoStock($product);
                }

                if (! $product->has_variants) {
                    $product->update(['has_variants' => true]);
                }

                return $created;
            });
        } catch (InvalidStateException $e) {
            return response()->json(['message' => $e->getMessage(), 'error' => $e->errorCode], 422);
        }

        return response()->json([
            'message' => count($variants).' variants created successfully',
            'data' => ProductVariantResource::collection($variants),
        ], 201);
    }
}
