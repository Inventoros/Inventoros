<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Services\KitSaleService;
use App\Domains\Purchasing\Models\ProductSupplier;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetProductTool extends McpTool
{
    protected string $name = 'get_product';

    protected string $description = 'Fetch a single product by id with category, location, suppliers, options, and active variants; for a kit, how many can be sold and which component holds it back. Returns 404-style error if the product is not in the caller\'s organization.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->required()->description('Product id.'),
        ];
    }

    public function handle(Request $request): Response
    {
        $this->authorize(['view_products']);

        $request->validate(['id' => ['required', 'integer']]);

        $product = $this->findInOrganization(
            Product::query()->with(['category', 'location', 'suppliers', 'options', 'activeVariants']),
            $request->get('id'),
            'Product',
        );

        return $this->json([
            'id' => $product->id,
            'sku' => $product->sku,
            'name' => $this->untrusted($product->name),
            'description' => $this->untrusted($product->description),
            'barcode' => $product->barcode,
            'price' => $product->price,
            'selling_price' => $product->selling_price,
            'purchase_price' => $product->purchase_price,
            'tax_rate' => $product->tax_rate,
            'currency' => $product->currency,
            'stock' => $product->stock,
            'total_stock' => $product->total_stock,
            'reserved_stock' => $product->reserved_stock,
            'available_stock' => $product->available_stock,
            'min_stock' => $product->min_stock,
            'max_stock' => $product->max_stock,
            'reorder_point' => $product->reorder_point,
            'reorder_quantity' => $product->reorder_quantity,
            'is_active' => (bool) $product->is_active,
            'has_variants' => (bool) $product->has_variants,
            'tracking_type' => $product->tracking_type?->value ?? 'none',
            'verify_serial_scan' => $product->verify_serial_scan,
            // Kits: how many can be sold and which component holds them back.
            'kit' => $product->isKit() ? $this->kit($product) : null,
            'category' => $product->category ? ['id' => $product->category->id, 'name' => $this->untrusted($product->category->name)] : null,
            'location' => $product->location ? ['id' => $product->location->id, 'name' => $this->untrusted($product->location->name), 'warehouse_id' => $product->location->warehouse_id] : null,
            'suppliers' => $product->suppliers->map(fn ($s) => [
                'id' => $s->id,
                'name' => $this->untrusted($s->name),
                'supplier_sku' => $s->pivot?->supplier_sku,
                'cost_price' => $s->pivot?->cost_price,
                'cost_currency' => ProductSupplier::costCurrencyOf($s),
                'lead_time_days' => $s->pivot?->lead_time_days,
                'is_primary' => (bool) $s->pivot?->is_primary,
            ])->all(),
            'options' => $product->options->map(fn ($o) => [
                'id' => $o->id,
                'name' => $this->untrusted($o->name),
                'values' => array_map(fn ($value) => is_string($value) ? $this->untrusted($value) : $value, (array) $o->values),
            ])->all(),
            'active_variants' => $product->activeVariants->map(fn ($v) => $v->only(['id', 'sku', 'stock', 'price']) + [
                'reserved_stock' => $v->reserved_stock,
                'available_stock' => $v->available_stock,
            ])->all(),
            'created_at' => $product->created_at?->toIso8601String(),
            'updated_at' => $product->updated_at?->toIso8601String(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function kit(Product $product): array
    {
        $kit = app(KitSaleService::class)->breakdown($product);
        // The reason a kit cannot be sold quotes product names.
        $kit['problem'] = $this->untrusted($kit['problem']);
        $kit['components'] = array_map(
            fn (array $component) => ['name' => $this->untrusted($component['name'])] + $component,
            $kit['components'],
        );

        return $kit;
    }
}
