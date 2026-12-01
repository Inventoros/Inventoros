<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Catalog\Models\Product;
use App\Domains\Stock\Services\StockReservationService;
use App\Mcp\Support\UntrustedText;
use App\Support\Search;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListProductsTool extends McpTool
{
    protected string $name = 'list_products';

    private const SORTS = ['created_at', 'updated_at', 'name', 'sku', 'price', 'stock'];

    protected string $description = 'List products in the authenticated organization. Supports search by name/SKU/barcode, category and warehouse filters, low-stock filter, sorting and pagination.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->description('Match against name, SKU or barcode (substring).'),
            'category_id' => $schema->integer()->description('Restrict to a single category.'),
            'warehouse_id' => $schema->integer()->description('Products in any location belonging to this warehouse.'),
            'is_active' => $schema->boolean()->description('Only active or only inactive products.'),
            'low_stock' => $schema->boolean()->description('Only products at or below their min_stock.'),
            'sort_by' => $schema->string()->enum(['created_at', 'updated_at', 'name', 'sku', 'price', 'stock'])->description('Sort column.'),
            'sort_dir' => $schema->string()->enum(['asc', 'desc'])->description('Sort direction (default: desc).'),
            ...$this->paginationSchema($schema),
        ];
    }

    public function handle(Request $request): Response
    {
        // Agents copy labelled names into searches.
        UntrustedText::stripArguments($request);

        $this->authorize(['view_products']);

        $request->validate($this->listRules(self::SORTS, [
            'category_id' => ['nullable', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
            'is_active' => ['nullable', 'boolean'],
            'low_stock' => ['nullable', 'boolean'],
        ]));

        $orgId = $this->organizationId();

        $query = Product::query()
            ->with(['category', 'location'])
            ->forOrganization($orgId)
            ->when($request->get('warehouse_id'), function ($q, $warehouseId) {
                $q->whereHas('location', fn ($l) => $l->where('warehouse_id', $warehouseId));
            })
            ->when($request->get('search'), function ($q, $search) {
                $q->where(function ($q) use ($search) {
                    Search::apply($q, ['name', 'sku', 'barcode'], $search);
                });
            })
            ->when($request->get('category_id'), fn ($q, $id) => $q->where('category_id', $id))
            ->when($request->get('is_active') !== null, fn ($q) => $q->where('is_active', filter_var($request->get('is_active'), FILTER_VALIDATE_BOOLEAN)))
            ->when(filter_var($request->get('low_stock'), FILTER_VALIDATE_BOOLEAN), fn ($q) => $q->lowStock());

        $paginator = $this->paginate($this->sort($query, $request, self::SORTS), $request);
        app(StockReservationService::class)->preloadReserved($paginator->items());

        return $this->paginated($paginator, fn (Product $p) => [
            'id' => $p->id,
            'sku' => $p->sku,
            'name' => $this->untrusted($p->name),
            'barcode' => $p->barcode,
            'price' => $p->price,
            'selling_price' => $p->selling_price,
            'tax_rate' => $p->tax_rate,
            'stock' => $p->stock,
            // Products sold by variant keep their stock on the variants.
            'total_stock' => $p->total_stock,
            'reserved_stock' => $p->reserved_stock,
            'available_stock' => $p->available_stock,
            'min_stock' => $p->min_stock,
            'is_active' => (bool) $p->is_active,
            'category' => $p->category ? ['id' => $p->category->id, 'name' => $this->untrusted($p->category->name)] : null,
            'location' => $p->location ? ['id' => $p->location->id, 'name' => $this->untrusted($p->location->name)] : null,
            'tracking_type' => $p->tracking_type?->value ?? 'none',
        ]);
    }
}
