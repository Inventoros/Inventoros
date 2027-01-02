<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductComponent;
use App\Domains\Catalog\Services\KitSaleService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ProductComponent\StoreProductComponentRequest;
use App\Http\Requests\Api\ProductComponent\UpdateProductComponentRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @tags Product Components
 */
class ProductComponentController extends Controller
{
    /**
     * List components for a product.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Product  $product  The parent product (kit or assembly)
     */
    public function index(Request $request, Product $product): JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Product not found'),
                'error' => 'not_found',
            ], 404);
        }

        if (! in_array($product->type, ['kit', 'assembly'])) {
            return response()->json([
                'message' => __('Only kit and assembly products can have components.'),
                'error' => 'invalid_product_type',
            ], 422);
        }

        $components = $product->components()
            ->with('componentProduct:id,name,sku,stock,price,thumbnail')
            ->ordered()
            ->get();

        $response = ['data' => $components];
        if ($product->isKit()) {
            // How many kits can be sold, and per component what it allows
            // and whether it holds the kit back (see KitSaleService::breakdown).
            $response['meta'] = ['kit' => app(KitSaleService::class)->breakdown($product)];
        }

        return response()->json($response);
    }

    /**
     * Add a component to a product.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Product  $product  The parent product (kit or assembly)
     */
    public function store(StoreProductComponentRequest $request, Product $product): JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Product not found'),
                'error' => 'not_found',
            ], 404);
        }

        if (! in_array($product->type, ['kit', 'assembly'])) {
            return response()->json([
                'message' => __('Only kit and assembly products can have components.'),
                'error' => 'invalid_product_type',
            ], 422);
        }

        $validated = $request->validated();

        // Check for circular reference
        if ($this->wouldCreateCircularReference($product->id, (int) $validated['component_product_id'])) {
            return response()->json([
                'message' => __('Adding this component would create a circular reference.'),
                'error' => 'circular_reference',
            ], 422);
        }

        $maxSortOrder = $product->components()->max('sort_order') ?? -1;

        $component = ProductComponent::create([
            'parent_product_id' => $product->id,
            'component_product_id' => $validated['component_product_id'],
            'quantity' => $validated['quantity'],
            'sort_order' => $maxSortOrder + 1,
            'notes' => $validated['notes'] ?? null,
        ]);

        $component->load('componentProduct:id,name,sku,stock,price,thumbnail');

        return response()->json([
            'message' => __('Component added successfully'),
            'data' => $component,
        ], 201);
    }

    /**
     * Update a component's quantity or notes.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Product  $product  The parent product (kit or assembly)
     * @param  ProductComponent  $component  The component to update
     */
    public function update(UpdateProductComponentRequest $request, Product $product, ProductComponent $component): JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Product not found'),
                'error' => 'not_found',
            ], 404);
        }

        if ($component->parent_product_id !== $product->id) {
            return response()->json([
                'message' => __('Component not found for this product'),
                'error' => 'not_found',
            ], 404);
        }

        $validated = $request->validated();

        $component->update($validated);
        $component->load('componentProduct:id,name,sku,stock,price,thumbnail');

        return response()->json([
            'message' => __('Component updated successfully'),
            'data' => $component,
        ]);
    }

    /**
     * Remove a component from a product.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Product  $product  The parent product (kit or assembly)
     * @param  ProductComponent  $component  The component to remove
     */
    public function destroy(Request $request, Product $product, ProductComponent $component): JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Product not found'),
                'error' => 'not_found',
            ], 404);
        }

        if ($component->parent_product_id !== $product->id) {
            return response()->json([
                'message' => __('Component not found for this product'),
                'error' => 'not_found',
            ], 404);
        }

        $component->delete();

        return response()->json([
            'message' => __('Component removed successfully'),
        ]);
    }

    /**
     * Check if adding a component would create a circular reference.
     *
     * @param  int  $parentId  The parent product ID
     * @param  int  $componentId  The component product ID to add
     * @param  array  $visited  Previously visited product IDs (for recursion)
     */
    private function wouldCreateCircularReference(int $parentId, int $componentId, array $visited = []): bool
    {
        $componentProduct = Product::find($componentId);

        if (! $componentProduct || ! in_array($componentProduct->type, ['kit', 'assembly'])) {
            return false;
        }

        $visited[] = $parentId;

        $subComponents = ProductComponent::where('parent_product_id', $componentId)->get();

        foreach ($subComponents as $subComponent) {
            if ($subComponent->component_product_id === $parentId) {
                return true;
            }

            if (in_array($subComponent->component_product_id, $visited)) {
                return true;
            }

            if ($this->wouldCreateCircularReference($parentId, $subComponent->component_product_id, $visited)) {
                return true;
            }
        }

        return false;
    }
}
