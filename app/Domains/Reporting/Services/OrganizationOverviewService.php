<?php

declare(strict_types=1);

namespace App\Domains\Reporting\Services;

use App\Domains\Catalog\Models\Product;
use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\ActiveOrganization;
use App\Domains\Organizations\Services\OrganizationMembershipService;
use App\Domains\Sales\Enums\OrderStatus;
use App\Domains\Sales\Models\Order;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Models\Warehouse;
use App\Domains\Stock\Services\WarehouseAccessService;
use Illuminate\Support\Collection;
use Throwable;

final class OrganizationOverviewService
{
    public function __construct(
        private readonly ActiveOrganization $active,
        private readonly OrganizationMembershipService $memberships,
        private readonly WarehouseAccessService $warehouses,
    ) {}

    /**
     * @param  Collection<int, Organization>  $organizations  The page being shown
     * @return array<int, array<string, int|string|null>>
     */
    public function metrics(User $viewer, Collection $organizations): array
    {
        $to = now();
        $period = [$to->copy()->subDays(30), $to];
        $rows = [];
        foreach ($organizations as $organization) {
            try {
                $rows[$organization->id] = $this->active->runAs($viewer, $organization->id, [],
                    fn (User $member) => $this->metricsForMember($organization, $member, $period));
            } catch (Throwable $exception) {
                report($exception);
                $rows[$organization->id] = [];
            }
        }

        return $rows;
    }

    private function metricsForMember(Organization $organization, User $member, array $period): array
    {
        $permissions = array_flip($member->getAllPermissions());
        $metrics = [];
        if (isset($permissions[Permission::MANAGE_MEMBERS->value]) || isset($permissions[Permission::VIEW_USERS->value])) {
            $metrics['members'] = $this->memberships->members($organization)->count();
        }
        if (isset($permissions[Permission::VIEW_WAREHOUSES->value])) {
            $metrics['warehouses'] = $this->warehouses->scopeWarehouses(Warehouse::query(), $member)->count();
        }
        if (isset($permissions[Permission::VIEW_PRODUCTS->value])) {
            $metrics['active_products'] = Product::active()->count();
            $metrics['low_stock'] = Product::active()->lowStock()->count();
        }
        // Orders the member may open and shipments from their warehouses,
        // as the orders and shipments lists show them.
        if (isset($permissions[Permission::VIEW_ORDERS->value])) {
            $orders = fn () => $this->warehouses->scopeOrders(Order::query(), $member);
            $metrics['open_orders'] = $orders()->whereIn('status', [OrderStatus::PENDING, OrderStatus::PROCESSING, OrderStatus::SHIPPED])->count();
            $metrics['orders_30d'] = $orders()->whereBetween('created_at', $period)->count();
        }
        if (isset($permissions[Permission::VIEW_SHIPMENTS->value])) {
            $metrics['shipments_30d'] = $this->warehouses->scopeWarehouses(Shipment::query(), $member, 'shipments.warehouse_id')
                ->whereBetween('shipped_at', $period)->count();
        }
        if (isset($permissions[Permission::VIEW_PURCHASE_ORDERS->value])) {
            $metrics['receipts_30d'] = StockAdjustment::forOrganization($organization->id)
                ->where('type', 'purchase')->whereBetween('created_at', $period)
                ->tap(fn ($query) => $this->warehouses->scopeByLocation($query, $member, 'stock_adjustments.location_id'))->count();
        }

        return apply_filters('organization_overview_metrics', $metrics, $organization, $member);
    }
}
