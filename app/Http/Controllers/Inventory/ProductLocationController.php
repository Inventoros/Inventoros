<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inventory;

use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\Warehouse;
use App\Domains\Stock\Services\ProductLocationDeletionService;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Controllers\Controller;
use App\Http\Requests\ProductLocation\StoreProductLocationRequest;
use App\Http\Requests\ProductLocation\UpdateProductLocationRequest;
use App\Support\Search;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller for managing product locations.
 *
 * Handles CRUD operations for product storage locations
 * with plugin integration support.
 */
class ProductLocationController extends Controller
{
    public function __construct(private readonly WarehouseAccessService $warehouseAccess) {}

    /**
     * Display a listing of locations.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function index(Request $request): Response
    {
        // Each filter is a single value: a list is a field error.
        $request->validate(['search' => ['nullable', 'string', 'max:255']]);

        $organizationId = $request->user()->organization_id;
        $activeWarehouseId = session('active_warehouse_id');

        $locations = ProductLocation::forOrganization($organizationId)
            ->with('warehouse:id,name,code')
            ->withCount('products')
            ->tap(fn ($q) => $this->warehouseAccess->scopeLocations($q, $request->user()))
            ->when($activeWarehouseId, function ($query, $warehouseId) {
                $query->where('warehouse_id', $warehouseId);
            })
            ->when($request->input('search'), function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    Search::apply($q, ['name', 'code'], $search);
                });
            })
            ->latest()
            ->paginate(15)
            ->withQueryString()
            ->through(fn ($location) => $location);

        $warehouses = Warehouse::forOrganization($organizationId)
            ->active()
            ->tap(fn ($q) => $this->warehouseAccess->scopeWarehouses($q, $request->user()))
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        return Inertia::render('Locations/Index', [
            'locations' => $locations,
            'warehouses' => $warehouses,
            'activeWarehouseId' => $activeWarehouseId,
            'filters' => [
                'search' => $request->input('search', ''),
            ],
            'pluginComponents' => [
                'header' => get_page_components('locations.index', 'header'),
                'footer' => get_page_components('locations.index', 'footer'),
            ],
        ]);
    }

    /**
     * Store a newly created location.
     *
     * @param  Request  $request  The incoming HTTP request containing location data
     * @return RedirectResponse|JsonResponse
     */
    public function store(StoreProductLocationRequest $request)
    {
        $validated = $request->validated();

        // A restricted user can only add locations to their own warehouses.
        $this->warehouseAccess->authorizeWarehouse($request->user(), isset($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : null);

        $validated['organization_id'] = $request->user()->organization_id;
        $validated['is_active'] = $validated['is_active'] ?? true;

        $location = ProductLocation::create($validated);

        // If this is an AJAX request (from inline form), return JSON
        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'location' => $location,
                'message' => 'Location created successfully.',
            ]);
        }

        return redirect()->route('locations.index')
            ->with('success', __('Location created successfully.'));
    }

    /**
     * Update the specified location.
     *
     * @param  Request  $request  The incoming HTTP request containing updated location data
     * @param  ProductLocation  $location  The location to update
     * @return RedirectResponse
     */
    public function update(UpdateProductLocationRequest $request, ProductLocation $location)
    {
        // Ensure user can only update locations from their organization
        if ($location->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }

        $this->warehouseAccess->authorizeLocation($request->user(), $location);

        $validated = $request->validated();

        // ...and cannot move a location into a warehouse they cannot access.
        if (array_key_exists('warehouse_id', $validated)) {
            $this->warehouseAccess->authorizeWarehouse($request->user(), $validated['warehouse_id'] !== null ? (int) $validated['warehouse_id'] : null);
        }

        $location->update($validated);

        return redirect()->route('locations.index')
            ->with('success', __('Location updated successfully.'));
    }

    /**
     * Remove the specified location.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  ProductLocation  $location  The location to delete
     * @return RedirectResponse
     */
    public function destroy(Request $request, ProductLocation $location, ProductLocationDeletionService $deletion)
    {
        // Ensure user can only delete locations from their organization
        if ($location->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }

        $this->warehouseAccess->authorizeLocation($request->user(), $location);

        try {
            $deletion->delete($location);
        } catch (InvalidStateException $e) {
            return redirect()->back()
                ->withErrors(['location' => __($e->getMessage())]);
        }

        return redirect()->route('locations.index')
            ->with('success', __('Location deleted successfully.'));
    }
}
