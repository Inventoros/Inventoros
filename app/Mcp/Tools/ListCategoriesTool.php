<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Catalog\Models\ProductCategory;
use App\Support\PageSize;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListCategoriesTool extends McpTool
{
    protected string $name = 'list_categories';

    protected string $description = 'List product categories for the authenticated organization. Used by the agent before creating products or filtering lists.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()->min(1)->max(500)->description('Max results (default 100, max 500).'),
        ];
    }

    public function handle(Request $request): Response
    {
        // view_products is accepted on purpose: product pages already give
        // every catalog reader the category id and name to filter and pick by.
        $this->authorize(['manage_categories', 'view_products']);

        $limit = PageSize::resolve($request->get('limit'), 100, 500);

        $categories = ProductCategory::query()
            ->where('organization_id', $this->organizationId())
            ->orderBy('name')
            ->limit($limit)
            ->get(['id', 'name', 'description', 'parent_id']);

        return $this->json([
            'count' => $categories->count(),
            'categories' => $categories->map(fn (ProductCategory $c) => [
                'id' => $c->id,
                'name' => $this->untrusted($c->name),
                'description' => $this->untrusted($c->description),
                'parent_id' => $c->parent_id,
            ])->all(),
        ]);
    }
}
