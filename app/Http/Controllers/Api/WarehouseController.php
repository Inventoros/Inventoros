<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Organizations\Support\UserVisibility;
use App\Domains\Stock\Models\Warehouse;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Domains\Stock\Services\WarehouseDeletionService;
use App\Domains\Stock\Services\WarehouseService;
use App\Http\Controllers\Api\Concerns\HandlesApiResponses;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Warehouse\StoreWarehouseRequest;
use App\Http\Requests\Api\Warehouse\UpdateWarehouseRequest;
use App\Support\Search;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * @tags Warehouses
 */
class WarehouseController extends Controller
{
    use HandlesApiResponses;

    /**
     * List warehouses.
     */
    #[QueryParameter('search', description: 'Search by name, code, or city', type: 'string')]
    #[QueryParameter('is_active', description: 'Filter by active status', type: 'boolean')]
    #[QueryParameter('sort_by', description: 'Sort field (default: created_at)', type: 'string')]
    #[QueryParameter('sort_dir', description: 'Sort direction: asc or desc (default: desc)', type: 'string', enum: ['asc', 'desc'])]
    #[QueryParameter('per_page', description: 'Items per page (default: 15, max: 100)', type: 'integer')]
    public function index(Request $request): JsonResponse
    {
        $organizationId = $request->user()->organization_id;

        $query = Warehouse::forOrganization($organizationId)
            ->withCount(['locations', 'users'])
            ->tap(fn ($q) => app(WarehouseAccessService::class)->scopeWarehouses($q, $request->user()))
            ->when($this->filter($request, 'search'), function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    Search::apply($q, ['name', 'code', 'city'], $search);
                });
            })
            ->when($request->input('is_active') !== null, function ($query) use ($request) {
                $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
            });

        // Sorting (allowlist to prevent SQL injection)
        $allowedSortColumns = ['created_at', 'updated_at', 'name', 'code', 'city', 'is_active', 'priority'];
        $sortBy = in_array($request->input('sort_by'), $allowedSortColumns) ? $request->input('sort_by') : 'created_at';
        $sortDir = ($this->filter($request, 'sort_dir') === 'asc') ? 'asc' : 'desc';
        $query->orderBy($sortBy, $sortDir);

        $perPage = $this->perPage($request);
        $warehouses = $query->paginate($perPage);

        return response()->json($warehouses);
    }

    /**
     * Store a newly created warehouse.
     *
     * @param  Request  $request  The incoming HTTP request containing warehouse data
     */
    public function store(StoreWarehouseRequest $request, WarehouseService $warehouses): JsonResponse
    {
        $warehouse = $warehouses->create($request->user(), $request->validated());
        $warehouse->loadCount(['locations', 'users']);

        return response()->json([
            'message' => __('Warehouse created successfully'),
            'data' => $warehouse,
        ], 201);
    }

    /**
     * Display the specified warehouse.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Warehouse  $warehouse  The warehouse to display
     */
    public function show(Request $request, Warehouse $warehouse): JsonResponse
    {
        if ($warehouse->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Warehouse not found'),
                'error' => 'not_found',
            ], 404);
        }

        app(WarehouseAccessService::class)->authorizeWarehouse($request->user(), $warehouse->id);

        // Assigned users by name; their email needs view_users (user and token).
        $warehouse->load(['locations', 'users' => fn ($query) => $query->select(UserVisibility::columns($request->user()))]);
        $warehouse->loadCount(['locations', 'users']);

        return response()->json([
            'data' => $warehouse,
        ]);
    }

    /**
     * Update the specified warehouse.
     *
     * @param  Request  $request  The incoming HTTP request containing updated warehouse data
     * @param  Warehouse  $warehouse  The warehouse to update
     */
    public function update(UpdateWarehouseRequest $request, Warehouse $warehouse): JsonResponse
    {
        if ($warehouse->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Warehouse not found'),
                'error' => 'not_found',
            ], 404);
        }

        app(WarehouseAccessService::class)->authorizeWarehouse($request->user(), $warehouse->id);

        // The default warehouse stays active (a 422 otherwise).
        $warehouse = app(WarehouseService::class)->update($warehouse, $request->validated());
        $warehouse->loadCount(['locations', 'users']);

        return response()->json([
            'message' => __('Warehouse updated successfully'),
            'data' => $warehouse,
        ]);
    }

    /**
     * Remove the specified warehouse.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Warehouse  $warehouse  The warehouse to delete
     */
    public function destroy(Request $request, Warehouse $warehouse): JsonResponse
    {
        if ($warehouse->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Warehouse not found'),
                'error' => 'not_found',
            ], 404);
        }

        app(WarehouseAccessService::class)->authorizeWarehouse($request->user(), $warehouse->id);

        try {
            app(WarehouseDeletionService::class)->delete($warehouse, $request->user());
        } catch (ValidationException $e) {
            return response()->json([
                'message' => $e->errors()['warehouse'][0],
                'error' => match (true) {
                    isset($e->errors()['assignments']) => 'last_assignment',
                    $warehouse->is_default => 'cannot_delete_default',
                    default => 'has_products',
                },
            ], 422);
        }

        return response()->json([
            'message' => __('Warehouse deleted successfully'),
        ]);
    }
}
