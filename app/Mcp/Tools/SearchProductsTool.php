<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Catalog\Models\Product;
use App\Mcp\Support\UntrustedText;
use App\Support\PageSize;
use App\Support\Search;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class SearchProductsTool extends McpTool
{
    protected string $name = 'search_products';

    protected string $description = 'Find a small set of products by free-text query. Optimized for the AI to look up "what is this thing" without paginating. Returns up to 10 matches with id, sku, name, stock and price.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->required()->min(1)->description('Substring to match against name, SKU, or barcode.'),
            'limit' => $schema->integer()->min(1)->max(25)->description('Max results (default 10, max 25).'),
        ];
    }

    public function handle(Request $request): Response
    {
        // Agents copy labelled names into searches.
        UntrustedText::stripArguments($request);

        $this->authorize(['view_products']);

        $request->validate([
            'query' => ['required', 'string', 'min:1', 'max:255'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:25'],
        ]);

        $query = (string) $request->get('query');
        $limit = PageSize::resolve($request->get('limit'), 10, 25);

        $products = Product::query()
            ->forOrganization($this->organizationId())
            ->where(function ($q) use ($query) {
                Search::apply($q, ['name', 'sku', 'barcode'], $query);
            })
            ->orderBy('name')
            ->limit($limit)
            ->select(['id', 'sku', 'name', 'barcode', 'stock', 'price', 'selling_price', 'tax_rate', 'min_stock'])
            // total_stock: products sold by variant keep their stock there.
            ->withEffectiveStock()
            ->get()
            ->each(fn (Product $product) => $product->append('total_stock')->makeHidden('effective_stock'));

        return $this->json([
            'count' => $products->count(),
            'matches' => $products->map(fn (Product $p) => ['name' => $this->untrusted($p->name)] + $p->toArray())->all(),
        ]);
    }
}
