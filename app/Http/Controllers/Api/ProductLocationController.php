<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Services\ProductLocationDeletionService;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Controllers\Api\Concerns\HandlesApiResponses;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ProductLocation\StoreProductLocationRequest;
use App\Http\Requests\Api\ProductLocation\UpdateProductLocationRequest;
use App\Http\Resources\ProductLocationResource;
use App\Support\Search;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @tags Locations
 */
class ProductLocationController extends Controller
{
    use HandlesApiResponses;

    /**
     * List locations.
     */
    #[QueryParameter('search', description: 'Search by name or code', type: 'string')]
    #[QueryParameter('is_active', description: 'Filter by active status', type: 'boolean')]
    #[QueryParameter('sort_by', description: 'Sort field (default: name)', type: 'string')]
    #[QueryParameter('sort_dir', description: 'Sort direction: asc or desc (default: asc)', type: 'string', enum: ['asc', 'desc'])]
    #[QueryParameter('per_page', description: 'Items per page (default: 15, max: 100)', type: 'integer')]
    public function index(Request $request): AnonymousResourceCollection
    {
        $organizationId = $request->user()->organization_id;

        $query = ProductLocation::withCount('products')
            ->forOrganization($organizationId)
            ->tap(fn ($q) => app(WarehouseAccessService::class)->scopeLocations($q, $request->user()))
            ->when($this->filter($request, 'search'), function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    Search::apply($q, ['name', 'code'], $search);
                });
            })
            ->when($request->input('is_active') !== null, function ($query) use ($request) {
                $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
            });

        // Sorting (allowlist to prevent SQL injection)
        $allowedSortColumns = ['created_at', 'updated_at', 'name'];
        $sortBy = in_array($request->input('sort_by'), $allowedSortColumns) ? $request->input('sort_by') : 'name';
        $sortDir = ($this->filter($request, 'sort_dir') === 'desc') ? 'desc' : 'asc';
        $query->orderBy($sortBy, $sortDir);

        $perPage = $this->perPage($request);
        $locations = $query->paginate($perPage);

        return ProductLocationResource::collection($locations);
    }

    /**
     * Store a newly created location.
     *
     * @param  Request  $request  The incoming HTTP request containing location data
     */
    public function store(StoreProductLocationRequest $request): JsonResponse
    {
        $validated = $request->validated();

        app(WarehouseAccessService::class)->authorizeWarehouse($request->user(), isset($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : null);

        $validated['organization_id'] = $request->user()->organization_id;
        $validated['is_active'] = $validated['is_active'] ?? true;

        $location = ProductLocation::create($validated);

        return response()->json([
            'message' => __('Location created successfully'),
            'data' => new ProductLocationResource($location),
        ], 201);
    }

    /**
     * Display the specified location.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  ProductLocation  $location  The location to display
     */
    public function show(Request $request, ProductLocation $location): JsonResponse
    {
        if ($location->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Location not found'),
                'error' => 'not_found',
            ], 404);
        }

        app(WarehouseAccessService::class)->authorizeLocation($request->user(), $location);

        $location->loadCount('products');

        return response()->json([
            'data' => new ProductLocationResource($location),
        ]);
    }

    /**
     * Update the specified location.
     *
     * @param  Request  $request  The incoming HTTP request containing updated location data
     * @param  ProductLocation  $location  The location to update
     */
    public function update(UpdateProductLocationRequest $request, ProductLocation $location): JsonResponse
    {
        if ($location->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Location not found'),
                'error' => 'not_found',
            ], 404);
        }

        $access = app(WarehouseAccessService::class);
        $access->authorizeLocation($request->user(), $location);

        $validated = $request->validated();

        if (array_key_exists('warehouse_id', $validated)) {
            $access->authorizeWarehouse($request->user(), $validated['warehouse_id'] !== null ? (int) $validated['warehouse_id'] : null);
        }

        $location->update($validated);

        return response()->json([
            'message' => __('Location updated successfully'),
            'data' => new ProductLocationResource($location),
        ]);
    }

    /**
     * Remove the specified location.
     *
     * Refused while products, stock or an open stock transfer still use it.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  ProductLocation  $location  The location to delete
     */
    public function destroy(Request $request, ProductLocation $location, ProductLocationDeletionService $deletion): JsonResponse
    {
        if ($location->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Location not found'),
                'error' => 'not_found',
            ], 404);
        }

        app(WarehouseAccessService::class)->authorizeLocation($request->user(), $location);

        try {
            $deletion->delete($location);
        } catch (InvalidStateException $e) {
            return response()->json([
                'message' => $e->errorCode === 'has_products' ? __('Cannot delete location with associated products') : $e->getMessage(),
                'error' => $e->errorCode,
            ], 422);
        }

        return response()->json([
            'message' => __('Location deleted successfully'),
        ]);
    }
}
