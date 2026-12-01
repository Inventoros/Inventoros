<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Stock\Models\ProductLocation;
use App\Support\PageSize;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListLocationsTool extends McpTool
{
    protected string $name = 'list_locations';

    protected string $description = 'List storage locations (bins, shelves, zones) for the authenticated organization. Filterable by warehouse.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'warehouse_id' => $schema->integer()->description('Restrict to one warehouse.'),
            'limit' => $schema->integer()->min(1)->max(500)->description('Max results (default 100, max 500).'),
        ];
    }

    public function handle(Request $request): Response
    {
        // view_products is accepted on purpose: product pages already give
        // every catalog reader the location id and name to pick by.
        $this->authorize(['manage_locations', 'view_products']);

        $request->validate(['warehouse_id' => ['nullable', 'integer']]);

        $limit = PageSize::resolve($request->get('limit'), 100, 500);

        $locations = ProductLocation::query()
            ->where('organization_id', $this->organizationId())
            ->when($request->get('warehouse_id'), fn ($q, $id) => $q->where('warehouse_id', $id))
            ->tap(fn ($q) => $this->warehouseAccess()->scopeLocations($q, $this->user()))
            ->orderBy('name')
            ->limit($limit)
            ->get(['id', 'name', 'description', 'warehouse_id']);

        return $this->json([
            'count' => $locations->count(),
            'locations' => $locations->map(fn (ProductLocation $l) => [
                'id' => $l->id,
                'name' => $this->untrusted($l->name),
                'description' => $this->untrusted($l->description),
                'warehouse_id' => $l->warehouse_id,
            ])->all(),
        ]);
    }
}
