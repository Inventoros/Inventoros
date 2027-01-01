<?php

declare(strict_types=1);

namespace App\Domains\Purchasing\Services;

use App\Domains\Catalog\Models\Product;
use App\Domains\Currency\Support\Money;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Support\OrganizationCalendar;
use App\Domains\Platform\Models\ActivityLog;
use App\Domains\Purchasing\Models\ProductSupplier;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Purchasing\Models\PurchaseOrderItem;
use App\Domains\Purchasing\Models\Supplier;
use App\Domains\Stock\Services\WarehouseStockLevelService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Reorder quantities and draft purchase orders built from a product's primary
 * supplier.
 *
 * Shared by the scheduled `inventory:check-reorder-points` command and the
 * "Create PO" quick action on the dashboard reorder suggestions and the
 * low-stock report, so both suggest the same quantity at the same cost.
 *
 * Per-warehouse reorder points (warehouse_reorder_points) take part here:
 * when a product is short in one or more warehouses that track it on their
 * own, the suggestion is what those warehouses need.
 */
final class ReorderService
{
    public function __construct(private readonly WarehouseStockLevelService $warehouseLevels) {}

    /** Aggregate product demand cannot choose which variant SKU to buy. */
    public function requiresVariantSelection(Product $product): bool
    {
        return $product->has_variants && (bool) ($product->getAttribute('variants_exists') ?? $product->variants()->exists());
    }

    /**
     * Eager-load constraint that loads only a product's primary supplier link.
     *
     * @return array<string, \Closure(BelongsToMany<Supplier, Product>): void>
     */
    public static function primarySupplierEagerLoad(): array
    {
        return [
            'suppliers' => function ($query): void {
                $query->wherePivot('is_primary', true);
            },
            // Per-warehouse thresholds, read by suggestedQuantity().
            'warehouseReorderPoints.warehouse:id,name,priority',
        ];
    }

    /**
     * Warehouses where the product is at or below its per-warehouse reorder
     * point, each with the quantity it needs. Empty when the product has no
     * per-warehouse thresholds or none is due.
     *
     * @return array<int, array{warehouse_id: int, warehouse_name: string, on_hand: int, reorder_point: int, suggested_quantity: int}>
     */
    public function warehouseShortfalls(Product $product, ?array $warehouseOnHand = null): array
    {
        return $this->warehouseLevels->shortfalls($product, $warehouseOnHand);
    }

    /**
     * The product's primary supplier (with its pivot), when one is linked.
     * Uses the loaded relation when present.
     *
     * @api
     */
    public function primarySupplier(Product $product): ?Supplier
    {
        $suppliers = $product->relationLoaded('suppliers')
            ? $product->suppliers
            : $product->suppliers()->wherePivot('is_primary', true)->get();

        return $suppliers->first(fn (Supplier $supplier) => (bool) $supplier->pivot?->is_primary);
    }

    /**
     * How many units to order.
     *
     * When the product is short in warehouses that have their own reorder
     * points, the sum of what those warehouses need. Otherwise the product's
     * configured reorder quantity when it has one, else the gap up to
     * max_stock (falling back to reorder_point, then min_stock). At least one
     * unit, and never below the primary supplier's minimum order.
     *
     * @api
     */
    public function suggestedQuantity(Product $product, ?Supplier $primary = null, ?array $warehouseOnHand = null): int
    {
        $shortfalls = $this->warehouseShortfalls($product, $warehouseOnHand);

        if ($shortfalls !== []) {
            $quantity = array_sum(array_column($shortfalls, 'suggested_quantity'));
        } elseif ($product->reorder_quantity !== null && $product->reorder_quantity > 0) {
            $quantity = (int) $product->reorder_quantity;
        } else {
            $target = $product->max_stock ?? $product->reorder_point ?? $product->min_stock ?? 0;
            $quantity = (int) $target - $product->total_stock;
        }

        $quantity = max(1, $quantity);

        $minimum = $primary?->pivot?->minimum_order_quantity;
        if ($minimum !== null && $minimum > $quantity) {
            $quantity = (int) $minimum;
        }

        return $quantity;
    }

    /**
     * Unit cost for a line: the supplier's link cost, else the product's
     * purchase price, else its price.
     *
     * With $currency (the purchase order's), only an amount already in that
     * currency is used: the link cost when the link is in it, the product's
     * prices when the product is priced in it. Nothing else is converted
     * here, so a line with no cost in the order's currency starts at zero
     * for the buyer to fill in rather than at a figure in another currency.
     */
    public function unitCost(Product $product, ?Supplier $primary = null, ?string $currency = null): string
    {
        if ($currency === null) {
            return Money::of($primary?->pivot?->cost_price ?? $product->purchase_price ?? $product->price ?? 0);
        }

        $currency = strtoupper(trim($currency));

        if ($primary?->pivot?->cost_price !== null && ProductSupplier::costCurrencyOf($primary) === $currency) {
            return Money::of($primary->pivot->cost_price);
        }

        $productCurrency = ProductSupplier::normalizeCurrency($product->currency)
            ?? Organization::currencyFor($product->organization_id === null ? null : (int) $product->organization_id);

        if ($productCurrency === $currency) {
            return Money::of($product->purchase_price ?? $product->price ?? 0);
        }

        return Money::of(0);
    }

    /**
     * Group products by primary supplier.
     *
     * @param  iterable<Product>  $products  with suppliers loaded via primarySupplierEagerLoad()
     * @return array{groups: array<int, array{supplier: Supplier, products: array<int, Product>}>, withoutSupplier: array<int, Product>}
     */
    public function groupByPrimarySupplier(iterable $products): array
    {
        $groups = [];
        $withoutSupplier = [];

        foreach ($products as $product) {
            $primary = $this->primarySupplier($product);

            if (! $primary) {
                $withoutSupplier[] = $product;

                continue;
            }

            $groups[$primary->id] ??= ['supplier' => $primary, 'products' => []];
            $groups[$primary->id]['products'][] = $product;
        }

        return ['groups' => array_values($groups), 'withoutSupplier' => $withoutSupplier];
    }

    /**
     * Create one DRAFT purchase order to a supplier for the given products,
     * each line at the suggested quantity and the supplier's cost, and log it.
     *
     * @param  array<int, Product>  $products  with their primary supplier loaded
     * @param  string  $activityAction  e.g. 'auto_reorder' or 'quick_reorder'
     * @param  string  $activityDescription  prefix; the PO number and product names are appended
     *
     * @api
     */
    public function createDraftPurchaseOrder(
        int $organizationId,
        int $supplierId,
        array $products,
        ?int $userId,
        string $notes,
        string $activityAction,
        string $activityDescription,
    ): PurchaseOrder {
        foreach ($products as $product) {
            if ($this->requiresVariantSelection($product)) {
                throw ValidationException::withMessages([
                    'product_ids' => __('Choose specific variant SKUs on the purchase order form for :product.', ['product' => $product->name]),
                ]);
            }
        }

        $supplier = Supplier::forOrganization($organizationId)->findOrFail($supplierId);
        $currency = filled($supplier->currency)
            ? strtoupper(trim((string) $supplier->currency))
            : Organization::currencyFor($organizationId);

        // The order is dated on the organization's day, not the server's.
        $orderDate = OrganizationCalendar::today(Organization::find($organizationId))->toDateString();

        $purchaseOrder = PurchaseOrder::createWithNumber($organizationId, function (string $poNumber) use ($organizationId, $supplierId, $products, $userId, $notes, $activityAction, $activityDescription, $currency, $orderDate) {
            $po = PurchaseOrder::create([
                'organization_id' => $organizationId,
                'supplier_id' => $supplierId,
                'created_by' => $userId,
                'po_number' => $poNumber,
                'status' => PurchaseOrder::STATUS_DRAFT,
                'currency' => $currency,
                'order_date' => $orderDate,
                'subtotal' => 0,
                'tax' => 0,
                'shipping' => 0,
                'total' => 0,
                'notes' => $notes,
            ]);

            $subtotal = Money::of(0);

            foreach ($products as $product) {
                $primary = $this->primarySupplier($product);
                $quantity = $this->suggestedQuantity($product, $primary);
                $unitCost = $this->unitCost($product, $primary, $currency);
                $lineTotal = Money::multiply($unitCost, $quantity);

                PurchaseOrderItem::create([
                    'purchase_order_id' => $po->id,
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'sku' => $product->sku,
                    'supplier_sku' => $primary?->pivot?->supplier_sku,
                    'quantity_ordered' => $quantity,
                    'quantity_received' => 0,
                    'unit_cost' => $unitCost,
                    'subtotal' => $lineTotal,
                    'tax' => 0,
                    'total' => $lineTotal,
                ]);

                $subtotal = Money::add($subtotal, $lineTotal);
            }

            $po->update(['subtotal' => $subtotal, 'total' => $subtotal]);

            $productNames = collect($products)->pluck('name')->implode(', ');
            ActivityLog::create([
                'organization_id' => $organizationId,
                'user_id' => $userId,
                'subject_type' => (new PurchaseOrder)->getMorphClass(),
                'subject_id' => $po->id,
                'action' => $activityAction,
                'description' => "{$activityDescription} {$po->po_number} for: {$productNames}",
                'properties' => [
                    'po_number' => $po->po_number,
                    'supplier_id' => $supplierId,
                    'product_count' => count($products),
                    'total' => $subtotal,
                ],
            ]);

            return $po;
        });

        // A supplier billing in another currency: the draft takes the rate
        // for today, outside the transaction (it may ask the provider).
        return app(PurchaseOrderExchangeRates::class)->applyToDraft($purchaseOrder);
    }

    /**
     * Query of an organization's products with only their primary supplier
     * link loaded, ready for suggestedQuantity()/groupByPrimarySupplier().
     *
     * @return Builder<Product>
     */
    public function productsWithPrimarySupplier(int $organizationId): Builder
    {
        return Product::query()
            ->where('organization_id', $organizationId)
            ->withExists('variants')
            ->with(self::primarySupplierEagerLoad());
    }

    /**
     * Names of products, for messages.
     *
     * @param  array<int, Product>|Collection<int, Product>  $products
     */
    public function describe(array|Collection $products): string
    {
        return collect($products)->map(fn (Product $p) => "{$p->name} ({$p->sku})")->implode(', ');
    }
}
