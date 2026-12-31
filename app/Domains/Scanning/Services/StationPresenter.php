<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Services;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Organizations\Models\User;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Sales\Models\Order;
use App\Domains\Scanning\Support\Commands;
use App\Domains\Scanning\Support\ScanSummaries;
use App\Domains\Scanning\Support\StationPermissions;
use App\Domains\Scanning\Support\VariantBins;
use App\Domains\Stock\Models\ProductBatch;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\ProductLocationStock;
use App\Domains\Stock\Models\StockAudit;
use App\Domains\Stock\Models\VariantLocationStock;
use App\Domains\Stock\Services\ProductLocationStockService;
use App\Domains\Stock\Services\WarehouseAccessService;
use Illuminate\Database\Eloquent\Model;

/**
 * What the scan station shows about a scanned code.
 *
 * Lookup goes through ScanResolver, so a code means the same thing here as on
 * every other scan surface. Command barcodes (CMD:*) are the station's own and
 * are parsed here, before any lookup. Every query is scoped to the scanning
 * user's organization.
 *
 * A lookup matches only the document types the user may see, and only
 * documents in warehouses the user can access. A location in a warehouse the
 * user can't access answers like an unknown code, as the REST and MCP lookups
 * do, except as a move destination: core lets anyone who may transfer stock
 * send it to any location.
 */
final class StationPresenter
{
    public function __construct(
        private readonly ScanResolver $resolver,
        private readonly ProductLocationStockService $locationStock,
        private readonly WarehouseAccessService $warehouseAccess,
    ) {}

    /**
     * @param  array<int, int>|null  $productIds  products batch numbers are matched among first (an order's, when picking or verifying)
     * @param  string|null  $workflow  the open session's workflow, if any
     * @return array<string, mixed>|null
     */
    public function lookup(User $user, string $code, ?string $expect = null, ?array $productIds = null, ?string $workflow = null): ?array
    {
        if (Commands::isCommand($code)) {
            $command = Commands::parse($code);

            return $command === null ? null : ['type' => 'command', 'command' => $command];
        }

        $documentTypes = StationPermissions::documentTypesFor($user);

        $match = $this->resolver->resolve((int) $user->organization_id, $code, $expect, $productIds, $documentTypes, $user);
        if ($match === null && $productIds !== null) {
            // Not among the order's products: look everywhere, so the
            // operator hears what the code is (and that it is not on the order).
            $match = $this->resolver->resolve((int) $user->organization_id, $code, $expect, null, $documentTypes, $user);
        }

        if ($match !== null && $match['type'] === 'location' && ! $this->locationVisible($user, $match['location'], $workflow)) {
            return null;
        }

        return $match === null ? null : $this->result($match);
    }

    /**
     * A location is visible when its warehouse is accessible. In the move
     * workflow any location is, for a user who may transfer stock, because a
     * transfer may send stock to any location (the source is still checked
     * when the move is committed).
     */
    private function locationVisible(User $user, ProductLocation $location, ?string $workflow): bool
    {
        if ($workflow === 'move' && StationPermissions::allows($user, 'move')) {
            return true;
        }

        return $this->warehouseAccess->canAccessLocation($user, $location);
    }

    /**
     * Serialise a ScanResolver match.
     *
     * @param  array<string, mixed>  $match
     * @return array<string, mixed>
     */
    public function result(array $match): array
    {
        if ($match['type'] === 'location') {
            return ['type' => 'location', 'location' => $this->location($match['location'])];
        }

        if ($match['type'] === 'document') {
            return $this->document($match['document_type'], $match['document']);
        }

        $result = [
            'type' => 'product',
            'product' => $this->productSummary($match['product']),
            // binned: whether a blind receipt of it needs a location.
            'variant' => $match['variant']
                ? $this->variantSummary($match['variant']) + ['binned' => VariantBins::binned($match['product'], $match['variant'])]
                : null,
        ];

        if (($match['batch'] ?? null) !== null) {
            $result['batch'] = ScanSummaries::batch($match['batch']);
        }

        if (($match['serial'] ?? null) !== null) {
            $result['serial'] = ScanSummaries::serial($match['serial']);
        }

        if (($match['parsed'] ?? null) !== null) {
            $result['parsed'] = $match['parsed'];
        }

        return $result;
    }

    /**
     * Everything the identify screen shows about a product: totals, stock
     * per location the user may see, batches and variants.
     *
     * @return array<string, mixed>
     */
    public function productDetails(User $user, int $productId, ?int $variantId = null): array
    {
        $product = Product::withoutGlobalScopes()
            ->where('organization_id', $user->organization_id)
            ->with(['location.warehouse', 'activeVariants'])
            ->findOrFail($productId);

        // A scanned variant has its own bins and stock, apart from the product's.
        $target = $variantId === null ? $product : ProductVariant::withoutGlobalScopes()
            ->where('organization_id', $user->organization_id)
            ->where('product_id', $product->id)
            ->findOrFail($variantId);

        // Every bin, so stock in warehouses the user cannot see is not taken
        // for stock that is in no bin at all.
        $bins = $this->locationStock->breakdown($target)
            ->filter(fn (ProductLocationStock|VariantLocationStock $row) => $row->location !== null);
        $binned = (int) $bins->sum('quantity');

        $locations = $this->locationStock->breakdown($target, $user)
            ->filter(fn (ProductLocationStock|VariantLocationStock $row) => $row->location !== null)
            ->map(fn (ProductLocationStock|VariantLocationStock $row) => [
                'location_id' => $row->location_id,
                'name' => $row->location->name,
                'code' => $row->location->code,
                'warehouse' => $row->location->warehouse?->name,
                'quantity' => (int) $row->quantity,
            ])
            ->values()
            ->all();

        $batches = ProductBatch::withoutGlobalScopes()
            ->where('organization_id', $user->organization_id)
            ->where('product_id', $product->id)
            ->where('quantity', '>', 0)
            ->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expiry_date')
            ->limit(20)
            ->get()
            ->map(fn (ProductBatch $batch) => ScanSummaries::batch($batch))
            ->all();

        return [
            'product' => $this->productSummary($product),
            'variant_id' => $variantId,
            'variants' => $product->activeVariants->map(fn (ProductVariant $v) => $this->variantSummary($v))->values()->all(),
            'locations' => $locations,
            'unassigned' => max(0, (int) $target->stock - $binned),
            'other_warehouses' => max(0, $binned - array_sum(array_column($locations, 'quantity'))),
            'batches' => $batches,
        ];
    }

    /**
     * What is in a location (bin contents), when the user may see it.
     *
     * @return array<string, mixed>
     */
    public function locationContents(User $user, int $locationId): array
    {
        $location = ProductLocation::withoutGlobalScopes()
            ->where('organization_id', $user->organization_id)
            ->with('warehouse')
            ->findOrFail($locationId);

        $this->warehouseAccess->authorizeLocation($user, $location);

        $products = ProductLocationStock::query()
            ->where('product_location_stocks.location_id', $location->id)
            ->where('product_location_stocks.quantity', '!=', 0)
            ->join('products', 'products.id', '=', 'product_location_stocks.product_id')
            ->where('products.organization_id', $user->organization_id)
            ->whereNull('products.deleted_at')
            ->orderBy('products.name')
            ->limit(200)
            ->get(['products.id as product_id', 'products.name', 'products.sku', 'products.barcode', 'product_location_stocks.quantity'])
            ->map(fn ($row) => [
                'product_id' => (int) $row->product_id,
                'variant_id' => null,
                'name' => $row->name,
                'sku' => $row->sku,
                'barcode' => $row->barcode,
                'quantity' => (int) $row->quantity,
            ]);

        // Variants keep their own stock in each bin.
        $variants = VariantLocationStock::query()
            ->where('variant_location_stocks.location_id', $location->id)
            ->where('variant_location_stocks.quantity', '!=', 0)
            ->join('product_variants', 'product_variants.id', '=', 'variant_location_stocks.product_variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('products.organization_id', $user->organization_id)
            ->whereNull('products.deleted_at')
            ->whereNull('product_variants.deleted_at')
            ->orderBy('products.name')
            ->orderBy('product_variants.id')
            ->limit(200)
            ->get([
                'products.id as product_id', 'product_variants.id as variant_id', 'products.name', 'product_variants.title',
                'product_variants.sku', 'products.sku as product_sku', 'product_variants.barcode', 'variant_location_stocks.quantity',
            ])
            ->map(fn ($row) => [
                'product_id' => (int) $row->product_id,
                'variant_id' => (int) $row->variant_id,
                'name' => trim($row->name.' '.$row->title),
                'sku' => $row->sku ?: $row->product_sku,
                'barcode' => $row->barcode,
                'quantity' => (int) $row->quantity,
            ]);

        $items = $products->concat($variants)
            ->sortBy(fn (array $item) => mb_strtolower((string) $item['name']))
            ->take(200)
            ->values();

        return [
            'location' => $this->location($location),
            'items' => $items->all(),
            'total' => (int) $items->sum('quantity'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function productSummary(Product $product): array
    {
        return [
            'id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'stock' => (int) $product->stock,
            'has_variants' => (bool) $product->has_variants,
            'location_id' => $product->location_id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function variantSummary(ProductVariant $variant): array
    {
        return [
            'id' => $variant->id,
            'product_id' => $variant->product_id,
            'title' => $variant->title,
            'sku' => $variant->sku,
            'barcode' => $variant->barcode,
            'stock' => (int) $variant->stock,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function location(ProductLocation $location): array
    {
        return [
            'id' => $location->id,
            'name' => $location->name,
            'code' => $location->code,
            'aisle' => $location->aisle,
            'shelf' => $location->shelf,
            'bin' => $location->bin,
            'warehouse_id' => $location->warehouse_id,
            'warehouse' => $location->warehouse?->name,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function document(string $type, Model $model): array
    {
        $label = match (true) {
            $model instanceof PurchaseOrder => $model->po_number,
            $model instanceof Order => $model->order_number,
            $model instanceof StockAudit => $model->audit_number,
            $model instanceof Shipment => ScanResolver::SHIPMENT_PREFIX.$model->id,
            default => null,
        };

        $status = $model->getAttribute('status');

        return [
            'type' => $type,
            'document' => [
                'id' => $model->getKey(),
                'label' => $label,
                'status' => $status instanceof \BackedEnum ? $status->value : $status,
            ],
        ];
    }
}
