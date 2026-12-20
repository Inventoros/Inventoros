<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Catalog\Services\ScanLookupService;
use App\Domains\Scanning\Services\ScanResolver;
use App\Mcp\Support\UntrustedText;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class LookupBarcodeTool extends McpTool
{
    protected string $name = 'lookup_barcode';

    protected string $description = 'Look up a scanned code: a product or variant by exact barcode/SKU/UPC, a product QR deep link, a batch number or serial number (returned with its product), or a storage location by its QR code (LOC:<code>) or location code. Same resolution as the in-app scanner.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'code' => $schema->string()->required()->min(1)->description('Exact barcode, SKU, UPC, product link, or location code (LOC:<code>).'),
        ];
    }

    public function handle(Request $request): Response
    {
        // Agents copy labelled names into searches.
        UntrustedText::stripArguments($request);

        $this->authorize(['view_products']);

        $request->validate(['code' => ['required', 'string', 'min:1', 'max:2048']]);

        $code = (string) $request->get('code');
        $scans = app(ScanLookupService::class);
        $match = app(ScanResolver::class)->resolve((int) $this->organizationId(), $code);

        // Document numbers belong to the scan station, not this lookup.
        if ($match !== null && $match['type'] === 'document') {
            $match = null;
        }

        // A location in a warehouse the user may not access answers like an
        // unknown code, as list_locations and the REST location endpoints do.
        if ($match !== null && $match['type'] === 'location') {
            if (! $this->warehouseAccess()->canAccessLocation($this->user(), $match['location'])) {
                return Response::error("No product or variant found for code [{$code}] in this organization, and no storage location matches it.");
            }

            $summary = $scans->locationSummary($match['location']);

            return $this->json(['match' => 'location'] + UntrustedText::wrapKeys($summary, ['name', 'description', 'warehouse']));
        }

        if ($match !== null && $match['variant'] !== null) {
            $variant = $match['variant'];

            return $this->json([
                'match' => 'variant',
                'id' => $variant->id,
                'sku' => $variant->sku,
                'barcode' => $variant->barcode,
                'stock' => $variant->stock,
                'available_stock' => $variant->available_stock,
                'price' => $variant->price,
                'product' => ['id' => $match['product']->id, 'name' => $this->untrusted($match['product']->name)],
                'batch' => $match['batch'] === null ? null : [
                    'id' => $match['batch']->id,
                    'batch_number' => $match['batch']->batch_number,
                    'quantity' => $match['batch']->quantity,
                    'expiry_date' => $match['batch']->expiry_date?->toDateString(),
                ],
                'serial' => $match['serial'] === null ? null : [
                    'id' => $match['serial']->id,
                    'serial_number' => $match['serial']->serial_number,
                    'status' => $match['serial']->status,
                ],
            ]);
        }

        if ($match !== null) {
            $product = $match['product'];

            return $this->json([
                'match' => 'product',
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => $this->untrusted($product->name),
                'barcode' => $product->barcode,
                'stock' => $product->stock,
                'total_stock' => $product->total_stock,
                'available_stock' => $product->available_stock,
                'price' => $product->price,
                'selling_price' => $product->selling_price,
                'batch' => $match['batch'] === null ? null : [
                    'id' => $match['batch']->id,
                    'batch_number' => $match['batch']->batch_number,
                    'quantity' => $match['batch']->quantity,
                    'expiry_date' => $match['batch']->expiry_date?->toDateString(),
                ],
                'serial' => $match['serial'] === null ? null : [
                    'id' => $match['serial']->id,
                    'serial_number' => $match['serial']->serial_number,
                    'status' => $match['serial']->status,
                ],
            ]);
        }

        return Response::error("No product or variant found for code [{$code}] in this organization, and no storage location matches it.");
    }
}
