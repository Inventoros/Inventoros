<?php

declare(strict_types=1);

namespace App\Domains\Reporting\Services;

use App\Domains\Catalog\Models\Product;
use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Organizations\Services\OrganizationMembershipService;
use App\Domains\Organizations\Support\OrganizationContext;
use App\Domains\Sales\Models\Order;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Models\Warehouse;
use Carbon\CarbonInterface;

/**
 * Organization activity within an inclusive period, plus current membership,
 * warehouse and active product counts. A purchase receipt counts one purchase
 * stock adjustment, including each line of a partial delivery.
 *
 * @api
 */
final class OrganizationActivitySummary
{
    public function __construct(
        private readonly OrganizationContext $context,
        private readonly OrganizationMembershipService $memberships,
    ) {}

    /** @return array<string, int> */
    public function for(int $organizationId, CarbonInterface $from, CarbonInterface $to): array
    {
        return $this->context->run($organizationId, function () use ($organizationId, $from, $to): array {
            // The caller may supply billing boundaries in the organization's local time.
            $period = [$from->toImmutable()->utc(), $to->toImmutable()->utc()];
            $stock = StockAdjustment::forOrganization($organizationId)->whereBetween('created_at', $period)
                ->selectRaw('COUNT(*) AS adjustments')
                ->selectRaw('COUNT(CASE WHEN type = ? THEN 1 END) AS receipts', ['purchase'])
                ->selectRaw('SUM(CASE WHEN type = ? THEN adjustment_quantity ELSE 0 END) AS units', ['purchase'])
                ->first();

            return [
                'orders_created' => Order::whereBetween('created_at', $period)->count(),
                'shipments_shipped' => Shipment::whereBetween('shipped_at', $period)->count(),
                'purchase_receipts' => (int) $stock->receipts,
                'units_received' => (int) $stock->units,
                'stock_adjustments' => (int) $stock->adjustments,
                'members' => $this->memberships->members($organizationId)->count(),
                'warehouses' => Warehouse::count(),
                'active_products' => Product::active()->count(),
            ];
        });
    }
}
