<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Rules\OrganizationMember;
use App\Domains\Organizations\Services\ActiveOrganization;
use App\Domains\Organizations\Services\SecurityEventLogger;
use App\Domains\Organizations\Support\UserVisibility;
use App\Domains\Stock\Models\ProductLocationStock;
use App\Domains\Stock\Models\VariantLocationStock;
use App\Domains\Stock\Models\Warehouse;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Domains\Stock\Services\WarehouseDeletionService;
use App\Domains\Stock\Services\WarehouseService;
use App\Http\Requests\Warehouse\StoreWarehouseRequest;
use App\Http\Requests\Warehouse\UpdateWarehouseRequest;
use App\Support\Search;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller for managing warehouses.
 *
 * Handles CRUD operations for warehouses including user assignment,
 * default warehouse management, and active warehouse switching.
 */
class WarehouseController extends Controller
{
    public function __construct(private readonly WarehouseAccessService $warehouseAccess) {}

    /**
     * Display a listing of warehouses.
     */
    public function index(Request $request): Response
    {
        // Each filter is a single value: a list is a field error.
        $request->validate(['search' => ['nullable', 'string', 'max:255']]);

        $organizationId = $request->user()->organization_id;

        $warehouses = Warehouse::forOrganization($organizationId)
            ->withCount(['locations', 'users'])
            ->tap(fn ($q) => $this->warehouseAccess->scopeWarehouses($q, $request->user()))
            ->when($request->input('search'), function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    Search::apply($q, ['name', 'code', 'city'], $search);
                });
            })
            ->orderByDesc('is_default')
            ->orderByDesc('priority') // higher priority is used first for fulfilment
            ->latest()
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('Warehouses/Index', [
            'pluginComponents' => plugin_slots('warehouses.index', ['header', 'footer']),
            'warehouses' => $warehouses,
            'filters' => [
                'search' => $request->input('search', ''),
            ],
            'restrictToAssigned' => $this->warehouseAccess->organizationRestrictsToAssigned((int) $organizationId),
            'canChangeAccessPolicy' => $this->canChangeAccessPolicy($request->user()),
        ]);
    }

    /**
     * Whether $user may turn the "restrict to assigned warehouses" policy on
     * or off: they manage warehouse users and see every warehouse whichever
     * way the policy is set, which means an admin or a holder of
     * access_all_warehouses. A member with no assignments sees every
     * warehouse only while the policy is off, so they may not change it in
     * either direction.
     */
    private function canChangeAccessPolicy(User $user): bool
    {
        return $user->hasPermission(Permission::MANAGE_WAREHOUSE_USERS)
            && ($user->isAdmin() || $user->hasPermission(Permission::ACCESS_ALL_WAREHOUSES));
    }

    /**
     * Turn the organization's "restrict users to assigned warehouses" policy
     * on or off. When on, users with no warehouse assignment (and without
     * access_all_warehouses) see no warehouse-bound stock at all.
     *
     * Only an admin or a holder of access_all_warehouses may change it: the
     * switch changes what "no assignments" means for every member at once,
     * so a restricted user could otherwise give unassigned accounts access
     * to warehouses they cannot see themselves, and an unassigned member
     * could lock every unassigned colleague out of all stock.
     */
    public function updateAccessPolicy(Request $request)
    {
        $actor = $request->user();
        abort_unless($this->canChangeAccessPolicy($actor), 403);

        $validated = $request->validate([
            'restrict_to_assigned' => ['required', 'boolean'],
        ]);

        $organizationId = (int) $actor->organization_id;
        $from = $this->warehouseAccess->organizationRestrictsToAssigned($organizationId);
        $to = (bool) $validated['restrict_to_assigned'];

        if ($from !== $to) {
            $this->warehouseAccess->setOrganizationRestrictsToAssigned($organizationId, $to);

            $organization = Organization::find($organizationId);
            if ($organization) {
                app(SecurityEventLogger::class)->record(
                    SecurityEvent::WAREHOUSE_ACCESS_POLICY_CHANGED,
                    $organization,
                    $actor,
                    ['from' => $from, 'to' => $to],
                    organizationId: $organizationId,
                );
            }
        }

        return redirect()->back()->with('success', __('Warehouse access policy updated.'));
    }

    /**
     * Show the form for creating a new warehouse.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('Warehouses/Create', [
            // A new warehouse starts in the organization's regional settings.
            'defaults' => $this->regionalDefaults($request),
        ]);
    }

    /**
     * The organization's currency, timezone and country, used to prefill and
     * to fill in a new warehouse that was created without them.
     *
     * @return array{currency: string, timezone: string, country: string|null}
     */
    private function regionalDefaults(Request $request): array
    {
        $organization = $request->user()->organization;

        return [
            'currency' => $organization?->currency ?: 'CAD',
            'timezone' => $organization?->timezone ?: 'America/Toronto',
            'country' => $organization?->country ?: null,
        ];
    }

    /**
     * Store a newly created warehouse.
     */
    public function store(StoreWarehouseRequest $request, WarehouseService $warehouses)
    {
        $warehouse = $warehouses->create($request->user(), $request->validated());

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'warehouse' => $warehouse,
                'message' => 'Warehouse created successfully.',
            ]);
        }

        return redirect()->route('warehouses.show', $warehouse)
            ->with('success', __('Warehouse created successfully.'));
    }

    /**
     * Display the specified warehouse with its locations and assigned users.
     */
    public function show(Request $request, Warehouse $warehouse): Response
    {
        if ($warehouse->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }

        $this->warehouseAccess->authorizeWarehouse($request->user(), $warehouse->id);

        // On-hand per location = the sum of the product and variant bins held
        // there (a product sold by variant keeps its units in variant bins).
        $locationIds = $warehouse->locations()->pluck('id');
        $bins = DB::query()->fromSub(
            ProductLocationStock::query()->whereIn('location_id', $locationIds)
                ->select(['location_id', 'product_id', 'quantity'])->toBase()
                ->unionAll(VariantLocationStock::query()
                    ->join('product_variants', 'product_variants.id', '=', 'variant_location_stocks.product_variant_id')
                    ->whereIn('variant_location_stocks.location_id', $locationIds)
                    ->select(['variant_location_stocks.location_id', 'product_variants.product_id', 'variant_location_stocks.quantity'])->toBase()),
            'bins',
        );
        $onHandByLocation = (clone $bins)
            ->groupBy('location_id')
            ->selectRaw('location_id, SUM(quantity) as on_hand')
            ->pluck('on_hand', 'location_id');

        $locations = $warehouse->locations()
            ->withCount('products')
            ->orderBy('name')
            ->get()
            ->map(function ($location) use ($onHandByLocation) {
                $location->on_hand = (int) ($onHandByLocation[$location->id] ?? 0);
                $location->utilisation = $this->utilisation($location->on_hand, $location->capacity);

                return $location;
            });

        // The warehouse's own capacity, else the sum of its locations'
        // capacities when any are set. Null means utilisation is unknown.
        $onHand = (int) $onHandByLocation->sum();
        $capacity = $warehouse->capacity
            ?? ($locations->contains(fn ($location) => $location->capacity !== null)
                ? (int) $locations->sum(fn ($location) => (int) $location->capacity)
                : null);

        // Assigned users by name; their email needs view_users.
        $assignedUsers = $warehouse->users()
            ->select(UserVisibility::columns($request->user()))
            ->orderBy('users.name')
            ->get();

        return Inertia::render('Warehouses/Show', [
            'pluginComponents' => plugin_slots('warehouses.show', ['header', 'actions', 'footer']),
            'warehouse' => $warehouse,
            'locations' => $locations,
            'assignedUsers' => $assignedUsers,
            'stats' => [
                'locations_count' => $locations->count(),
                'products_count' => (clone $bins)
                    ->where('quantity', '>', 0)
                    ->distinct()
                    ->count('product_id'),
                'on_hand' => $onHand,
                'capacity' => $capacity,
                'utilisation' => $this->utilisation($onHand, $capacity),
            ],
        ]);
    }

    /**
     * Percentage of capacity in use, rounded; null when there is no capacity.
     */
    private function utilisation(int $onHand, ?int $capacity): ?int
    {
        if ($capacity === null || $capacity <= 0) {
            return null;
        }

        return (int) round($onHand / $capacity * 100);
    }

    /**
     * Show the form for editing the specified warehouse.
     */
    public function edit(Request $request, Warehouse $warehouse): Response
    {
        if ($warehouse->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }

        $this->warehouseAccess->authorizeWarehouse($request->user(), $warehouse->id);

        // Every member of the organization (added members included), flagged
        // when an assignment would not restrict them: admins and
        // access_all_warehouses holders, in THIS organization, see every
        // warehouse. Only for users who manage warehouse access: the list
        // feeds that form, and a details-only editor has no use for it.
        $users = $request->user()->hasPermission(Permission::MANAGE_WAREHOUSE_USERS)
            ? app(ActiveOrganization::class)->membersIn((int) $request->user()->organization_id)
                ->map(fn (User $user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'has_all_warehouse_access' => $user->isAdmin() || $user->hasPermission(Permission::ACCESS_ALL_WAREHOUSES),
                ])
                ->values()
            : collect();

        return Inertia::render('Warehouses/Edit', [
            'warehouse' => $warehouse,
            'users' => $users,
            'assignedUserIds' => $warehouse->users()->pluck('users.id')->map(fn ($id) => (int) $id)->values(),
        ]);
    }

    /**
     * Update the specified warehouse.
     */
    public function update(UpdateWarehouseRequest $request, Warehouse $warehouse)
    {
        if ($warehouse->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }

        $this->warehouseAccess->authorizeWarehouse($request->user(), $warehouse->id);

        $validated = $request->validated();

        // Orders and imports without a warehouse go to the default one.
        if ($warehouse->is_default && array_key_exists('is_active', $validated) && ! $validated['is_active']) {
            $message = __('The default warehouse must stay active. Make another warehouse the default first.');

            return redirect()->back()->withErrors(['is_active' => $message])->with('error', $message);
        }

        $warehouse->update($validated);

        return redirect()->route('warehouses.show', $warehouse)
            ->with('success', __('Warehouse updated successfully.'));
    }

    /**
     * Remove the specified warehouse.
     */
    public function destroy(Request $request, Warehouse $warehouse)
    {
        if ($warehouse->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }

        $this->warehouseAccess->authorizeWarehouse($request->user(), $warehouse->id);

        try {
            app(WarehouseDeletionService::class)->delete($warehouse, $request->user());
        } catch (ValidationException $e) {
            return redirect()->back()->withErrors($e->errors())->with('error', $e->errors()['warehouse'][0]);
        }

        if ((int) $request->session()->get('active_warehouse_id') === (int) $warehouse->id) {
            $request->session()->forget('active_warehouse_id');
        }

        return redirect()->route('warehouses.index')
            ->with('success', __('Warehouse deleted successfully.'));
    }

    /**
     * Sync user assignments to the warehouse.
     */
    public function updateUsers(Request $request, Warehouse $warehouse)
    {
        if ($warehouse->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }

        DB::transaction(function () use ($request, $warehouse): void {
            Organization::whereKey($warehouse->organization_id)->lockForUpdate()->firstOrFail();
            $this->warehouseAccess->authorizeWarehouse($request->user(), $warehouse->id);
            // An explicitly empty list clears every assignment.
            $validated = $request->validate([
                'user_ids' => ['present', 'array'],
                'user_ids.*' => ['integer', new OrganizationMember($request->user()->organization_id)],
            ]);
            $removed = $warehouse->users()->whereIntegerNotInRaw('users.id', $validated['user_ids'])->lazyById(200, 'users.id', 'id')
                ->map(fn (User $user) => app(ActiveOrganization::class)->userIn($user, $warehouse->organization_id))
                ->filter();
            $this->warehouseAccess->guardLastAssignments($request->user(), $removed, [$warehouse->id], 'user_ids');
            $warehouse->users()->sync($validated['user_ids']);
        });

        return redirect()->back()
            ->with('success', __('Warehouse user assignments updated successfully.'));
    }

    /**
     * Set the specified warehouse as the organization default.
     */
    public function setDefault(Request $request, Warehouse $warehouse)
    {
        if ($warehouse->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }

        $this->warehouseAccess->authorizeWarehouse($request->user(), $warehouse->id);

        if (! $warehouse->is_active) {
            return redirect()->back()
                ->with('error', __('Activate this warehouse before making it the default.'));
        }

        app(WarehouseService::class)->makeDefault($warehouse);

        return redirect()->back()
            ->with('success', __('Default warehouse updated successfully.'));
    }

    /**
     * Set the user's active warehouse in session.
     */
    public function setActiveWarehouse(Request $request)
    {
        $validated = $request->validate([
            'warehouse_id' => ['nullable', 'integer'],
        ]);

        $warehouseId = $validated['warehouse_id'] ?? null;

        if ($warehouseId !== null) {
            // Verify user has access to this warehouse
            if (! $request->user()->hasWarehouseAccess($warehouseId)) {
                abort(403, 'You do not have access to this warehouse.');
            }

            // Verify warehouse belongs to user's org
            $exists = Warehouse::forOrganization($request->user()->organization_id)
                ->where('id', $warehouseId)
                ->active()
                ->exists();

            if (! $exists) {
                abort(404, 'Warehouse not found.');
            }
        }

        session(['active_warehouse_id' => $warehouseId]);

        return redirect()->back()
            ->with('success', $warehouseId ? 'Active warehouse changed.' : 'Viewing all warehouses.');
    }
}
