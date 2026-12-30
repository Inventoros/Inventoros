<?php

declare(strict_types=1);

namespace App\Domains\Stock\Services;

use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Models\Setting;
use App\Domains\Platform\Services\SettingsService;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Purchasing\Models\PurchaseOrderItem;
use App\Domains\Sales\Models\Order;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\StockAudit;
use App\Domains\Stock\Models\Warehouse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The single place that decides which warehouses a user may see and act on.
 *
 * Every surface that touches warehouse-bound stock (web, REST, GraphQL, MCP)
 * asks this service instead of re-deriving the rule, so the rule lives here:
 *
 *  - Admins and users holding `access_all_warehouses` are never restricted.
 *  - A user assigned to one or more warehouses (warehouse_user) is restricted
 *    to those warehouses.
 *  - A user with no assignments keeps the historic behaviour (every warehouse
 *    in the organization) unless the organization turned on
 *    "restrict users to assigned warehouses", in which case they see none.
 *
 * Locations that belong to no warehouse are only visible to unrestricted
 * users: a restricted user's world is the set of warehouses they were given.
 */
final class WarehouseAccessService
{
    /**
     * Organization setting key. Off by default so upgrading never locks
     * anyone out: only explicit assignments narrow what a user sees.
     */
    public const RESTRICT_SETTING = 'warehouses.restrict_to_assigned';

    /**
     * Whether the organization restricts unassigned users to no warehouses.
     */
    public function organizationRestrictsToAssigned(int $organizationId): bool
    {
        return (bool) SettingsService::get(self::RESTRICT_SETTING, false, $organizationId);
    }

    public function setOrganizationRestrictsToAssigned(int $organizationId, bool $restrict): void
    {
        Setting::updateOrCreate(
            ['organization_id' => $organizationId, 'key' => self::RESTRICT_SETTING],
            ['value' => $restrict ? '1' : '0', 'encrypted' => false],
        );

        Cache::forget("settings.{$organizationId}.".self::RESTRICT_SETTING);
    }

    /**
     * Whether the user's warehouse access is narrowed at all.
     */
    public function isRestricted(User $user): bool
    {
        return $this->accessibleWarehouseIds($user) !== null;
    }

    /**
     * The warehouse ids the user may access, or null when unrestricted.
     *
     * @return array<int, int>|null
     */
    public function accessibleWarehouseIds(User $user): ?array
    {
        if ($user->isAdmin() || $user->hasPermission(Permission::ACCESS_ALL_WAREHOUSES)) {
            return null;
        }

        $assigned = DB::table('warehouse_user')
            ->join('warehouses', 'warehouses.id', '=', 'warehouse_user.warehouse_id')
            ->where('warehouse_user.user_id', $user->id)
            ->where('warehouses.organization_id', $user->organization_id)
            ->whereNull('warehouses.deleted_at')
            ->pluck('warehouses.id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($assigned !== []) {
            return $assigned;
        }

        if ($user->organization_id !== null && $this->organizationRestrictsToAssigned((int) $user->organization_id)) {
            return [];
        }

        return null;
    }

    /**
     * Whether a new member given these warehouses would see every warehouse
     * although the person adding them sees only some.
     *
     * @param  int[]|null  $warehouseIds
     */
    public function grantsMoreThan(User $actor, ?array $warehouseIds): bool
    {
        return ! $warehouseIds
            && $this->isRestricted($actor)
            && ! $this->organizationRestrictsToAssigned((int) $actor->organization_id);
    }

    /**
     * Give a new account the warehouses of the person creating it, when
     * leaving it without any would let it see more than they do.
     */
    public function limitNewUser(User $actor, User $newUser): void
    {
        if ($this->grantsMoreThan($actor, null)) {
            $newUser->warehouses()->sync($this->accessibleWarehouseIds($actor));
        }
    }

    /**
     * Whether $user sees a warehouse $actor does not.
     */
    public function seesMoreThan(User $user, User $actor): bool
    {
        $allowed = $this->accessibleWarehouseIds($actor);
        if ($allowed === null) {
            return false;
        }

        $ids = $this->accessibleWarehouseIds($user);

        return $ids === null || array_diff($ids, $allowed) !== [];
    }

    public function canAccessWarehouse(User $user, ?int $warehouseId): bool
    {
        $ids = $this->accessibleWarehouseIds($user);

        if ($ids === null) {
            return true;
        }

        return $warehouseId !== null && in_array($warehouseId, $ids, true);
    }

    /**
     * Check members in the active organization who are losing assignments.
     * An empty assignment list can widen access to every warehouse.
     *
     * @param  iterable<User>  $members
     * @param  int[]  $removedWarehouseIds
     */
    public function guardLastAssignments(User $actor, iterable $members, array $removedWarehouseIds, string $field): void
    {
        if ($actor->hasPermission(Permission::ACCESS_ALL_WAREHOUSES)) {
            return;
        }

        $widened = [];
        foreach ($members as $member) {
            $ids = $this->accessibleWarehouseIds($member);
            if (! $ids || array_diff($ids, $removedWarehouseIds) !== []) {
                continue;
            }

            if ($member->is($actor)) {
                throw ValidationException::withMessages([$field => __('You cannot remove your own last warehouse assignment.')]);
            }
            $widened[] = $member->name;
        }

        if ($widened !== [] && ! $this->organizationRestrictsToAssigned((int) $actor->organization_id)) {
            throw ValidationException::withMessages([
                $field => __('This change would leave :names with no warehouse assignment, which would give them access to every warehouse. Assign them to another warehouse first, or ask an administrator.', [
                    'names' => implode(', ', $widened),
                ]),
            ]);
        }
    }

    /**
     * Whether the user may see or act on stock at a location. A null location
     * (stock not bound to any place) is only reachable when unrestricted.
     */
    public function canAccessLocation(User $user, ProductLocation|int|null $location): bool
    {
        $ids = $this->accessibleWarehouseIds($user);

        if ($ids === null) {
            return true;
        }

        if ($location === null) {
            return false;
        }

        $warehouseId = $location instanceof ProductLocation
            ? $location->warehouse_id
            : ProductLocation::withoutGlobalScopes()->whereKey($location)->value('warehouse_id');

        return $warehouseId !== null && in_array((int) $warehouseId, $ids, true);
    }

    /**
     * @throws AuthorizationException
     */
    public function authorizeWarehouse(User $user, ?int $warehouseId): void
    {
        if (! $this->canAccessWarehouse($user, $warehouseId)) {
            throw new AuthorizationException('You do not have access to this warehouse.');
        }
    }

    /**
     * @throws AuthorizationException
     */
    public function authorizeLocation(User $user, ProductLocation|int|null $location): void
    {
        if (! $this->canAccessLocation($user, $location)) {
            throw new AuthorizationException('You do not have access to this location\'s warehouse.');
        }
    }

    /**
     * Passes when ANY of the locations is accessible: a transfer is visible
     * to, and actionable by, either end of the move.
     *
     * @param  array<int, ProductLocation|int|null>  $locations
     *
     * @throws AuthorizationException
     */
    public function authorizeAnyLocation(User $user, array $locations): void
    {
        foreach ($locations as $location) {
            if ($this->canAccessLocation($user, $location)) {
                return;
            }
        }

        throw new AuthorizationException('You do not have access to this location\'s warehouse.');
    }

    /**
     * Preflight the effective receipt destinations. PurchaseOrderService also
     * resolves and authorizes each location while holding its receipt locks.
     *
     * @param  array<int, array{id: int|string, quantity_to_receive: int|string, receiving_location_id?: int|string|null}>  $items
     *
     * @throws AuthorizationException
     */
    public function authorizeReceiving(User $user, PurchaseOrder $purchaseOrder, array $items): void
    {
        $requested = collect($items)
            ->filter(fn ($item) => (int) ($item['quantity_to_receive'] ?? 0) > 0)
            ->keyBy('id');

        $lines = PurchaseOrderItem::query()
            ->with('product:id,location_id')
            ->where('purchase_order_id', $purchaseOrder->id)
            ->whereIn('id', $requested->keys())
            ->get();

        foreach ($lines as $line) {
            $override = $requested[$line->id]['receiving_location_id'] ?? null;
            $this->authorizeLocation($user, $line->receivingLocationId($override !== null ? (int) $override : null));
        }
    }

    /**
     * Whether the user may see an order bound to this warehouse (the order's
     * warehouse_id). The same rule the order changes in OrderService apply
     * (approve, reject, cancel and restock, item edits): an order bound to a
     * warehouse needs that warehouse, and an order with no warehouse is open
     * to everyone who may see orders.
     */
    public function canAccessOrder(User $user, int|string|null $orderWarehouseId): bool
    {
        return $orderWarehouseId === null || $orderWarehouseId === ''
            || $this->canAccessWarehouse($user, (int) $orderWarehouseId);
    }

    /**
     * @throws AuthorizationException
     */
    public function authorizeOrder(User $user, int|string|null $orderWarehouseId): void
    {
        if (! $this->canAccessOrder($user, $orderWarehouseId)) {
            throw new AuthorizationException('You do not have access to this order\'s warehouse.');
        }
    }

    /**
     * Narrow an orders query to the orders the user may see (see
     * canAccessOrder): orders with no warehouse, and orders bound to one of
     * the user's warehouses.
     *
     * @template TBuilder of Builder|QueryBuilderContract
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public function scopeOrders($query, User $user, string $column = 'orders.warehouse_id')
    {
        $ids = $this->accessibleWarehouseIds($user);

        if ($ids !== null) {
            $query->where(fn ($inner) => $inner->whereNull($column)->orWhereIn($column, $ids));
        }

        return $query;
    }

    /**
     * Narrow a warehouses query to the user's warehouses.
     *
     * @template TBuilder of Builder|QueryBuilderContract
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public function scopeWarehouses($query, User $user, string $column = 'warehouses.id')
    {
        $ids = $this->accessibleWarehouseIds($user);

        if ($ids !== null) {
            $query->whereIn($column, $ids);
        }

        return $query;
    }

    /**
     * Narrow a product_locations query (or anything carrying a warehouse_id
     * column) to the user's warehouses.
     *
     * @template TBuilder of Builder|QueryBuilderContract
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public function scopeLocations($query, User $user, string $warehouseColumn = 'warehouse_id')
    {
        $ids = $this->accessibleWarehouseIds($user);

        if ($ids !== null) {
            $query->whereIn($warehouseColumn, $ids);
        }

        return $query;
    }

    /**
     * Narrow a query to rows whose location column points at a location in
     * one of the user's warehouses (stock bins, audits, adjustments).
     *
     * @template TBuilder of Builder|QueryBuilderContract
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public function scopeByLocation($query, User $user, string $locationColumn)
    {
        $ids = $this->accessibleWarehouseIds($user);

        if ($ids !== null) {
            $query->whereIn($locationColumn, $this->accessibleLocationIdsSubquery($ids));
        }

        return $query;
    }

    /**
     * Narrow a query to rows where ANY of the given location columns is
     * accessible (a transfer is visible from either end).
     *
     * @template TBuilder of Builder|QueryBuilderContract
     *
     * @param  TBuilder  $query
     * @param  array<int, string>  $locationColumns
     * @return TBuilder
     */
    public function scopeByAnyLocation($query, User $user, array $locationColumns)
    {
        $ids = $this->accessibleWarehouseIds($user);

        if ($ids !== null) {
            $query->where(function ($q) use ($locationColumns, $ids) {
                foreach ($locationColumns as $column) {
                    $q->orWhereIn($column, $this->accessibleLocationIdsSubquery($ids));
                }
            });
        }

        return $query;
    }

    /**
     * @param  array<int, int>  $warehouseIds
     */
    private function accessibleLocationIdsSubquery(array $warehouseIds): \Illuminate\Database\Query\Builder
    {
        return DB::table('product_locations')
            ->select('id')
            ->whereIn('warehouse_id', $warehouseIds);
    }

    /**
     * Warehouses the user can pick from in the switcher and in forms.
     *
     * @return Builder<Warehouse>
     */
    public function accessibleWarehousesQuery(User $user): Builder
    {
        return $this->scopeWarehouses(
            Warehouse::query()->where('warehouses.organization_id', $user->organization_id),
            $user,
        );
    }

    public function authorizeStockAudit(User $user, StockAudit $audit): void
    {
        if ($audit->warehouse_id !== null) {
            $this->authorizeWarehouse($user, (int) $audit->warehouse_id);
        } else {
            $this->authorizeLocation($user, $audit->warehouse_location_id);
        }
    }

    /**
     * authorizeStockAudit() as a yes or no: a whole-warehouse audit needs
     * that warehouse, any other audit its location (an audit of no warehouse
     * or location only for users not restricted to warehouses).
     */
    public function canAccessStockAudit(User $user, StockAudit $audit): bool
    {
        return $audit->warehouse_id !== null
            ? $this->canAccessWarehouse($user, (int) $audit->warehouse_id)
            : $this->canAccessLocation($user, $audit->warehouse_location_id);
    }

    /**
     * The scan station's rule for the document a session works on, the same
     * when the station looks a code up and when it opens or uses a session:
     * - an order or shipment must be in a warehouse the user can access, and
     *   one with no warehouse is only for users not restricted to warehouses
     *   (stricter than canAccessOrder(), which leaves such orders open);
     * - a stock audit follows canAccessStockAudit().
     * A missing document counts as one with no warehouse.
     */
    public function canAccessDocument(User $user, Order|Shipment|StockAudit|null $document): bool
    {
        if ($document instanceof StockAudit) {
            return $this->canAccessStockAudit($user, $document);
        }

        return $this->canAccessWarehouse($user, $document?->warehouse_id === null ? null : (int) $document->warehouse_id);
    }

    /**
     * canAccessDocument(), refusing with the same exception (and message) as
     * the rule behind it.
     *
     * @throws AuthorizationException
     */
    public function authorizeDocument(User $user, Order|Shipment|StockAudit|null $document): void
    {
        if ($document instanceof StockAudit) {
            $this->authorizeStockAudit($user, $document);

            return;
        }

        $this->authorizeWarehouse($user, $document?->warehouse_id === null ? null : (int) $document->warehouse_id);
    }

    public function scopeStockAudits($query, User $user): void
    {
        $ids = $this->accessibleWarehouseIds($user);
        if ($ids !== null) {
            $query->where(fn ($q) => $q->whereIn('warehouse_id', $ids)
                ->orWhereHas('warehouseLocation', fn ($locations) => $locations->whereIn('warehouse_id', $ids)));
        }
    }
}
