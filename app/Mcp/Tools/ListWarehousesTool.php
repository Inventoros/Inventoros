<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Stock\Models\Warehouse;
use App\Support\PageSize;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListWarehousesTool extends McpTool
{
    protected string $name = 'list_warehouses';

    protected string $description = 'List warehouses for the authenticated organization. Addresses are included for users who may view warehouses.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()->min(1)->max(500)->description('Max results (default 100, max 500).'),
        ];
    }

    public function handle(Request $request): Response
    {
        $this->authorize(['view_warehouses', 'view_products']);

        $limit = PageSize::resolve($request->get('limit'), 100, 500);

        // view_products alone is enough to pick a warehouse (as every product
        // page does), not to read its street address: REST gates warehouses
        // on view_warehouses.
        $withAddress = $this->allows('view_warehouses');
        $columns = ['id', 'name', 'code', 'is_default', 'is_active', ...($withAddress ? ['address_line_1', 'city', 'province', 'country'] : [])];

        $warehouses = Warehouse::query()
            ->where('organization_id', $this->organizationId())
            ->tap(fn ($q) => $this->warehouseAccess()->scopeWarehouses($q, $this->user()))
            ->orderBy('name')
            ->limit($limit)
            ->get($columns);

        return $this->json([
            'count' => $warehouses->count(),
            'warehouses' => $warehouses->map(fn (Warehouse $w) => [
                ...$w->only($columns),
                'name' => $this->untrusted($w->name),
                ...($withAddress ? ['address_line_1' => $this->untrusted($w->address_line_1), 'city' => $this->untrusted($w->city)] : []),
            ])->all(),
        ]);
    }
}
