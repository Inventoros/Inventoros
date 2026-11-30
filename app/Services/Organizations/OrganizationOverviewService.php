<?php

declare(strict_types=1);

namespace App\Services\Organizations;

use App\Enums\OrderStatus;
use App\Enums\Permission;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\StockAdjustment;
use App\Models\Order\Order;
use App\Models\Shipping\Shipment;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\WarehouseAccessService;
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
        if (isset($permissions[Permission::VIEW_ORDERS->value])) {
            $metrics['open_orders'] = Order::whereIn('status', [OrderStatus::PENDING, OrderStatus::PROCESSING, OrderStatus::SHIPPED])->count();
            $metrics['orders_30d'] = Order::whereBetween('created_at', $period)->count();
        }
        if (isset($permissions[Permission::VIEW_SHIPMENTS->value])) {
            $metrics['shipments_30d'] = Shipment::whereBetween('shipped_at', $period)->count();
        }
        if (isset($permissions[Permission::VIEW_PURCHASE_ORDERS->value])) {
            $metrics['receipts_30d'] = StockAdjustment::forOrganization($organization->id)
                ->where('type', 'purchase')->whereBetween('created_at', $period)
                ->tap(fn ($query) => $this->warehouses->scopeByLocation($query, $member, 'stock_adjustments.location_id'))->count();
        }

        return apply_filters('organization_overview_metrics', $metrics, $organization, $member);
    }
}
