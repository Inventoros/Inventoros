<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Domains\Catalog\Models\Product;
use App\Mcp\Concerns\AuthenticatesMcpRequest;
use App\Mcp\Support\UntrustedText;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Resource;

class LowStockResource extends Resource
{
    use AuthenticatesMcpRequest;

    protected string $description = 'Snapshot of every product currently at or below its min_stock for the authenticated organization. Browse this resource for an at-a-glance reorder list.';

    protected string $uri = 'inventoros://low-stock';

    protected string $mimeType = 'application/json';

    public function handle(Request $request): Response
    {
        // resources/read turns any exception into a logged internal error,
        // so a refusal is answered here, with its reason.
        try {
            $this->authorize(['view_products']);
        } catch (AuthorizationException $e) {
            return Response::error($e->getMessage());
        }

        $rows = Product::query()
            ->forOrganization($this->organizationId())
            ->lowStock()
            // Products sold by variant keep their stock on the variants, so
            // sort by the same effective stock lowStock() checks.
            ->orderByRaw('(min_stock - '.Product::effectiveStockSql('products').') DESC')
            ->limit(200)
            ->select(['id', 'sku', 'name', 'stock', 'min_stock', 'reorder_point', 'reorder_quantity'])
            ->withEffectiveStock()
            ->get()
            ->each(fn (Product $product) => $product->append('total_stock')->makeHidden('effective_stock'));

        return Response::json(UntrustedText::withNotice([
            'count' => $rows->count(),
            'generated_at' => now()->toIso8601String(),
            'products' => $rows->map(fn (Product $p) => UntrustedText::wrapKeys($p->toArray(), ['name']))->all(),
        ]));
    }
}
