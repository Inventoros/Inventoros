<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inventory;

use App\Domains\Catalog\Enums\BarcodeType;
use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Catalog\Services\BarcodeService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * Controller for managing product barcodes.
 *
 * Handles barcode generation, printing, and lookup functionality
 * for inventory products. Each product prints in its own symbology
 * (products.barcode_type, or detected from the value); print and bulk print
 * accept a `type` query parameter to choose one for that print run.
 */
class BarcodeController extends Controller
{
    /**
     * @var BarcodeService The barcode service instance
     */
    protected $barcodeService;

    /**
     * Create a new controller instance.
     *
     * @param  BarcodeService  $barcodeService  The barcode service instance
     */
    public function __construct(BarcodeService $barcodeService)
    {
        $this->barcodeService = $barcodeService;
    }

    /**
     * Generate barcode image for a product.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Product  $product  The product to generate barcode for
     * @return JsonResponse
     */
    public function generate(Request $request, Product $product)
    {
        // Verify user has access to this product's organization
        if ($product->organization_id !== $request->user()->organization_id) {
            abort(403);
        }

        $code = (string) $product->barcodeValue();
        $requested = $this->requestedType($request);

        if ($requested !== null && ! $requested->isValid($code)) {
            return response()->json(['message' => $this->unprintableMessage($code, $requested)], 422);
        }

        $type = $requested ?? $product->resolvedBarcodeType($code);

        // Generate PNG barcode
        $barcodeImage = $this->barcodeService->generatePNG($code, 2, 50, $type);

        return response()->json([
            'barcode' => 'data:image/png;base64,'.$barcodeImage,
            'code' => $code,
            'type' => $type->value,
            'type_label' => $type->label(),
        ]);
    }

    /**
     * Generate barcode for printing.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Product  $product  The product to print barcode for
     * @return Response|JsonResponse
     */
    public function print(Request $request, Product $product)
    {
        // Verify user has access to this product's organization
        if ($product->organization_id !== $request->user()->organization_id) {
            abort(403);
        }

        $code = (string) $product->barcodeValue();
        $requested = $this->requestedType($request);
        $error = null;

        if ($requested !== null && ! $requested->isValid($code)) {
            $error = $this->unprintableMessage($code, $requested);

            if ($request->expectsJson()) {
                return response()->json(['message' => $error], 422);
            }

            // The picker is a plain form, so answer it with the label page in
            // the product's own type and say why the choice was refused.
            $requested = null;
        }

        $type = $requested ?? $product->resolvedBarcodeType($code);

        // Generate SVG for better print quality
        $barcodeSVG = $this->barcodeService->generateSVG($code, 3, 80, $type);

        $html = view('barcode.print', [
            'product' => $product,
            'barcode' => $barcodeSVG,
            'code' => $code,
            'type' => $type,
            'selectedType' => $request->query('type', 'auto'),
            'types' => BarcodeType::cases(),
            'error' => $error,
        ])->render();

        return response($html, $error === null ? 200 : 422)
            ->header('Content-Type', 'text/html');
    }

    /**
     * Generate random barcode for a product.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Product  $product  The product to generate random barcode for
     * @return JsonResponse
     */
    public function generateRandom(Request $request, Product $product)
    {
        // Verify user has access to this product's organization
        if ($product->organization_id !== $request->user()->organization_id) {
            abort(403);
        }

        $barcode = $this->barcodeService->generateRandomBarcode();

        // The generated value is a valid EAN-13, so print it as one.
        $product->update(['barcode' => $barcode, 'barcode_type' => BarcodeType::EAN_13->value]);

        return response()->json([
            'barcode' => $barcode,
            'type' => BarcodeType::EAN_13->value,
            'message' => 'Barcode generated successfully',
        ]);
    }

    /**
     * Generate barcode from SKU.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  Product  $product  The product to generate barcode from SKU for
     * @return JsonResponse
     */
    public function generateFromSKU(Request $request, Product $product)
    {
        // Verify user has access to this product's organization
        if ($product->organization_id !== $request->user()->organization_id) {
            abort(403);
        }

        $barcode = $this->barcodeService->generateFromSKU($product->sku);

        // Only the SKU's digits are used, so different SKUs can give the same
        // barcode. A scan finds one product per barcode: refuse a taken one.
        $holder = $this->barcodeHolder((int) $product->organization_id, $barcode, $product);
        if ($holder !== null) {
            return response()->json([
                'message' => __('Barcode :barcode from this SKU is already used by :name. Enter a barcode by hand instead.', ['barcode' => $barcode, 'name' => $holder]),
            ], 422);
        }

        // The generated value is a valid EAN-13, so print it as one.
        $product->update(['barcode' => $barcode, 'barcode_type' => BarcodeType::EAN_13->value]);

        return response()->json([
            'barcode' => $barcode,
            'type' => BarcodeType::EAN_13->value,
            'message' => 'Barcode generated from SKU successfully',
        ]);
    }

    /**
     * Bulk print barcodes for multiple products.
     *
     * With `type`, every product whose value is valid for that symbology
     * prints in it; the rest keep their own symbology and are flagged.
     *
     * @param  Request  $request  The incoming HTTP request containing product IDs
     * @return View
     */
    public function bulkPrint(Request $request)
    {
        // Comma-separated text; a list (?ids[]=1) is not a valid request.
        $ids = $request->query('ids', '');
        $ids = is_string($ids) ? array_filter(explode(',', $ids)) : [];

        if (empty($ids)) {
            abort(400, 'No product IDs provided');
        }

        $requested = $this->requestedType($request);

        $products = Product::whereIn('id', $ids)
            ->where('organization_id', $request->user()->organization_id)
            ->get();

        $barcodes = [];
        foreach ($products as $product) {
            $code = $product->barcodeValue();
            if ($code) {
                $useRequested = $requested !== null && $requested->isValid($code);
                $type = $useRequested ? $requested : $product->resolvedBarcodeType($code);

                $barcodes[] = [
                    'product' => $product,
                    'barcode' => $this->barcodeService->generateSVG($code, 2, 60, $type),
                    'code' => $code,
                    'type' => $type,
                    'fallback' => $requested !== null && ! $useRequested,
                ];
            }
        }

        return view('barcode.bulk-print', [
            'barcodes' => $barcodes,
            'ids' => implode(',', $products->pluck('id')->all()),
            'selectedType' => $requested?->value ?? 'auto',
            'types' => BarcodeType::cases(),
        ]);
    }

    /**
     * The name of the other product, or variant, in the organization that
     * already has $barcode, or null when none does.
     */
    private function barcodeHolder(int $organizationId, string $barcode, Product $product): ?string
    {
        $other = Product::forOrganization($organizationId)
            ->where('barcode', $barcode)
            ->whereKeyNot($product->id)
            ->value('name');
        if ($other !== null) {
            return (string) $other;
        }

        $variant = ProductVariant::where('organization_id', $organizationId)
            ->where('barcode', $barcode)
            ->whereHas('product')
            ->with('product:id,name')
            ->first();

        return $variant === null ? null : trim($variant->product->name.' '.$variant->title);
    }

    /**
     * Why $code cannot be printed in the chosen symbology.
     */
    private function unprintableMessage(string $code, BarcodeType $type): string
    {
        return __("':code' cannot be printed as :type. It must be :requirement.", [
            'code' => $code,
            'type' => $type->label(),
            'requirement' => __($type->requirement()),
        ]);
    }

    /**
     * Parse the optional `type` query parameter. Empty or "auto" means the
     * product's own symbology; anything unknown is a 422.
     */
    private function requestedType(Request $request): ?BarcodeType
    {
        $value = $request->query('type');

        if ($value === null || $value === '' || $value === 'auto') {
            return null;
        }

        $type = is_string($value) ? BarcodeType::tryFrom($value) : null;

        if ($type === null) {
            abort(422, __('Unknown barcode type. Use one of: auto, :types.', ['types' => implode(', ', BarcodeType::values())]));
        }

        return $type;
    }
}
