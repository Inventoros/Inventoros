<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Catalog\Services\ScanLookupService;
use App\Domains\Scanning\Services\ScanResolver;
use App\Domains\Stock\Models\ProductBatch;
use App\Domains\Stock\Models\ProductSerial;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @tags Barcode Lookup
 */
class BarcodeLookupController extends Controller
{
    public function __construct(
        private readonly ScanLookupService $scans,
        private readonly ScanResolver $resolver,
    ) {}

    /**
     * Lookup a product or storage location by a scanned code.
     *
     * Resolves, in order: a product's own barcode or SKU; a variant's barcode
     * or SKU (the response names that variant so a scanner can pick it
     * directly; `variant` is null for a product match); a product deep link
     * printed in a QR code; then a location QR code (`LOC:<code>` or
     * `LOC:#<id>`) or a plain location code. A code that matches none of
     * those is tried as a batch number and then a serial number, which
     * return the product with `batch` or `serial` filled in (both are null
     * otherwise). The response carries `type` = `product` or `location`.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  string  $code  The scanned code
     */
    public function lookup(Request $request, string $code): JsonResponse
    {
        return $this->find($request, $code);
    }

    /**
     * Lookup a product or location by the `code` query parameter.
     *
     * Used by the in-app scanner over the web session. A query parameter
     * carries any code, including ones containing `/`, which an encoded path
     * segment cannot on servers that reject %2F (Apache's default).
     */
    public function lookupByQuery(Request $request): JsonResponse
    {
        $validated = $request->validate([
            // Product deep links from QR codes can be longer than a barcode.
            'code' => ['required', 'string', 'max:2048'],
        ]);

        return $this->find($request, $validated['code']);
    }

    private function find(Request $request, string $code): JsonResponse
    {
        $match = $this->resolver->resolve((int) $request->user()->organization_id, $code);

        // Document numbers (orders, purchase orders, shipments, audits) are
        // for the scan station; here they answer like an unknown code.
        if ($match !== null && $match['type'] === 'document') {
            $match = null;
        }

        // A storage location in a warehouse the user may not access answers
        // like an unknown code, as the location list and REST location
        // endpoints do (and the lookup_barcode MCP tool).
        if ($match !== null && $match['type'] === 'location'
            && ! app(WarehouseAccessService::class)->canAccessLocation($request->user(), $match['location'])) {
            $match = null;
        }

        if ($match === null) {
            return response()->json([
                'found' => false,
                'product' => null,
                'message' => 'No product found with this barcode or SKU.',
            ], 404);
        }

        if ($match['type'] === 'location') {
            return response()->json([
                'found' => true,
                'type' => 'location',
                'product' => null,
                'variant' => null,
                'location' => $this->scans->locationSummary($match['location']),
                'batch' => null,
                'serial' => null,
            ]);
        }

        return response()->json([
            'found' => true,
            'type' => 'product',
            'product' => new ProductResource($match['product']),
            'variant' => $this->variantSummary($match['variant']),
            'batch' => $this->batchSummary($match['batch']),
            'serial' => $this->serialSummary($match['serial']),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function batchSummary(?ProductBatch $batch): ?array
    {
        if ($batch === null) {
            return null;
        }

        return [
            'id' => $batch->id,
            'batch_number' => $batch->batch_number,
            'quantity' => $batch->quantity,
            'expiry_date' => $batch->expiry_date?->toDateString(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function serialSummary(?ProductSerial $serial): ?array
    {
        if ($serial === null) {
            return null;
        }

        return [
            'id' => $serial->id,
            'serial_number' => $serial->serial_number,
            'status' => $serial->status,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function variantSummary(?ProductVariant $variant): ?array
    {
        if ($variant === null) {
            return null;
        }

        return [
            'id' => $variant->id,
            'product_id' => $variant->product_id,
            'title' => $variant->title,
            'sku' => $variant->sku,
            'barcode' => $variant->barcode,
            'option_values' => $variant->option_values,
            'price' => $variant->price,
            'purchase_price' => $variant->purchase_price,
            'stock' => (int) $variant->stock,
            'is_active' => (bool) $variant->is_active,
        ];
    }
}
