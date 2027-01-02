<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Catalog\Models\ProductCategory;
use App\Http\Controllers\Api\Concerns\HandlesApiResponses;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ProductCategory\StoreProductCategoryRequest;
use App\Http\Requests\Api\ProductCategory\UpdateProductCategoryRequest;
use App\Http\Resources\ProductCategoryResource;
use App\Support\Search;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @tags Categories
 */
class ProductCategoryController extends Controller
{
    use HandlesApiResponses;

    /**
     * List categories.
     */
    #[QueryParameter('search', description: 'Search by name', type: 'string')]
    #[QueryParameter('is_active', description: 'Filter by active status', type: 'boolean')]
    #[QueryParameter('root_only', description: 'Show only root categories (no parent)', type: 'boolean')]
    #[QueryParameter('sort_by', description: 'Sort field (default: name)', type: 'string')]
    #[QueryParameter('sort_dir', description: 'Sort direction: asc or desc (default: asc)', type: 'string', enum: ['asc', 'desc'])]
    #[QueryParameter('per_page', description: 'Items per page (default: 15, max: 100)', type: 'integer')]
    public function index(Request $request): AnonymousResourceCollection
    {
        $organizationId = $request->user()->organization_id;

        $query = ProductCategory::withCount('products')
            ->forOrganization($organizationId)
            ->when($this->filter($request, 'search'), function ($query, $search) {
                Search::apply($query, ['name'], $search);
            })
            ->when($request->input('is_active') !== null, function ($query) use ($request) {
                $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
            })
            ->when($request->input('root_only'), function ($query) {
                $query->root();
            });

        // Sorting (allowlist to prevent SQL injection)
        $allowedSortColumns = ['created_at', 'updated_at', 'name'];
        $sortBy = in_array($request->input('sort_by'), $allowedSortColumns) ? $request->input('sort_by') : 'name';
        $sortDir = ($this->filter($request, 'sort_dir') === 'desc') ? 'desc' : 'asc';
        $query->orderBy($sortBy, $sortDir);

        $perPage = $this->perPage($request);
        $categories = $query->paginate($perPage);

        return ProductCategoryResource::collection($categories);
    }

    /**
     * Store a newly created category.
     *
     * @param  Request  $request  The incoming HTTP request containing category data
     */
    public function store(StoreProductCategoryRequest $request): JsonResponse
    {
        $organizationId = $request->user()->organization_id;

        $validated = $request->validated();

        $validated['organization_id'] = $organizationId;
        $validated['is_active'] = $validated['is_active'] ?? true;

        $category = ProductCategory::create($validated);

        return response()->json([
            'message' => __('Category created successfully'),
            'data' => new ProductCategoryResource($category),
        ], 201);
    }

    /**
     * Display the specified category.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  ProductCategory  $category  The category to display
     */
    public function show(Request $request, ProductCategory $category): JsonResponse
    {
        if ($category->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Category not found'),
                'error' => 'not_found',
            ], 404);
        }

        $category->loadCount('products');
        $category->load(['parent', 'children']);

        return response()->json([
            'data' => new ProductCategoryResource($category),
        ]);
    }

    /**
     * Update the specified category.
     *
     * @param  Request  $request  The incoming HTTP request containing updated category data
     * @param  ProductCategory  $category  The category to update
     */
    public function update(UpdateProductCategoryRequest $request, ProductCategory $category): JsonResponse
    {
        if ($category->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Category not found'),
                'error' => 'not_found',
            ], 404);
        }

        $validated = $request->validated();

        $category->update($validated);

        return response()->json([
            'message' => __('Category updated successfully'),
            'data' => new ProductCategoryResource($category),
        ]);
    }

    /**
     * Remove the specified category.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  ProductCategory  $category  The category to delete
     */
    public function destroy(Request $request, ProductCategory $category): JsonResponse
    {
        if ($category->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Category not found'),
                'error' => 'not_found',
            ], 404);
        }

        // Check if category has products
        if ($category->products()->count() > 0) {
            return response()->json([
                'message' => __('Cannot delete category with associated products'),
                'error' => 'has_products',
            ], 422);
        }

        $category->delete();

        return response()->json([
            'message' => __('Category deleted successfully'),
        ]);
    }
}
