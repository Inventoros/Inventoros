<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Catalog\Services\ProductService;
use App\Mcp\Support\UntrustedText;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class CreateProductTool extends McpTool
{
    protected string $name = 'create_product';

    protected string $description = 'Create a new product in the catalog. Always confirm SKU, name, and starting stock with the user before invoking.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'sku' => $schema->string()->required()->description('Stock keeping unit, must be unique within the organization.'),
            'name' => $schema->string()->required()->description('Product display name.'),
            'description' => $schema->string()->description('Long description.'),
            'price' => $schema->number()->description('Display/list price.'),
            'selling_price' => $schema->number()->description('Sell price (defaults to price).'),
            'purchase_price' => $schema->number()->description('Default purchase cost.'),
            'tax_rate' => $schema->number()->description('Tax rate in percent the product is sold at (0-100), e.g. 27 for 27% VAT. Prices stay net (tax exclusive).'),
            'currency' => $schema->string()->description('ISO 4217 currency; defaults to the organization currency.'),
            'stock' => $schema->integer()->description('Starting on-hand units (default 0).'),
            'min_stock' => $schema->integer()->description('Reorder warning threshold.'),
            'max_stock' => $schema->integer()->description('Maximum desired stock.'),
            'barcode' => $schema->string()->description('UPC/EAN/SKU barcode.'),
            'category_id' => $schema->integer()->description('Optional category id.'),
            'location_id' => $schema->integer()->description('Optional default location id.'),
            'is_active' => $schema->boolean()->description('Default true.'),
            'tracking_type' => $schema->string()->enum(['none', 'batch', 'serial'])->description('How units are tracked.'),
            'verify_serial_scan' => $schema->string()->enum(['required', 'optional'])->description('For a serial-tracked product: whether Verify at the scan station asks for the serial (required, the default) or also accepts the plain barcode (optional).'),
        ];
    }

    public function handle(Request $request): Response
    {
        // Agents copy tool output into write calls; never store the envelope.
        UntrustedText::stripArguments($request);

        $this->authorize(['create_products']);

        $orgId = $this->organizationId();

        $validated = $request->validate([
            'sku' => ['required', 'string', 'max:255', Rule::unique('products', 'sku')->where('organization_id', $orgId)],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'selling_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'purchase_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'tax_rate' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:100'],
            'currency' => ['nullable', 'string', 'max:3'],
            'stock' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'min_stock' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'max_stock' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'barcode' => ['nullable', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', Rule::exists('product_categories', 'id')->where('organization_id', $orgId)],
            'location_id' => ['nullable', 'integer', Rule::exists('product_locations', 'id')->where('organization_id', $orgId)],
            'is_active' => ['nullable', 'boolean'],
            'tracking_type' => ['nullable', 'string', 'in:none,batch,serial'],
            'verify_serial_scan' => ['nullable', 'string', 'in:required,optional'],
        ]);

        $validated['organization_id'] = $orgId;
        $validated['is_active'] = $validated['is_active'] ?? true;
        $validated['stock'] = $validated['stock'] ?? 0;
        $validated['tracking_type'] = $validated['tracking_type'] ?? 'none';

        // Through the shared ProductService so the starting stock is booked as
        // an opening ledger row with its bin, like every other surface.
        $product = app(ProductService::class)->create($validated);

        return $this->json([
            'message' => 'Product created.',
            'product' => [
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => $product->name,
                'stock' => $product->stock,
                'price' => $product->price,
                'tax_rate' => $product->tax_rate,
                'is_active' => (bool) $product->is_active,
                'tracking_type' => $product->tracking_type?->value,
                'verify_serial_scan' => $product->verify_serial_scan,
            ],
        ]);
    }
}
