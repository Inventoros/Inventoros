<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Catalog\Models\Product;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Stock\Actions\ChangeSerialStatus;
use App\Domains\Stock\Enums\TrackingType;
use App\Domains\Stock\Models\ProductSerial;
use App\Http\Controllers\Api\Concerns\HandlesApiResponses;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductSerialResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * @tags Serial Tracking
 */
class SerialTrackingController extends Controller
{
    use HandlesApiResponses;

    /**
     * List serial numbers for a product.
     */
    public function index(Request $request, Product $product): AnonymousResourceCollection|JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => __('Product not found')], 404);
        }

        $query = $product->serials();

        if (($statuses = $this->filterValues($request, 'status')) !== null) {
            $query->whereIn('product_serials.status', $statuses);
        }

        $serials = $query->latest()->paginate($this->perPage($request));

        return ProductSerialResource::collection($serials);
    }

    /**
     * Create a new serial number for a product.
     */
    public function store(Request $request, Product $product): JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => __('Product not found')], 404);
        }

        if ($product->tracking_type !== TrackingType::SERIAL) {
            return response()->json([
                'message' => __('This product does not use serial tracking.'),
                'errors' => ['tracking_type' => [__('This product does not use serial tracking.')]],
            ], 422);
        }

        $organizationId = $request->user()->organization_id;

        $validated = $request->validate([
            'serial_number' => [
                'required',
                'string',
                'max:255',
                Rule::unique('product_serials')->where(function ($query) use ($organizationId) {
                    return $query->where('organization_id', $organizationId);
                }),
            ],
            'status' => ['nullable', 'string', Rule::in(ProductSerial::VALID_STATUSES)],
            'notes' => ['nullable', 'string'],
        ]);

        $validated['organization_id'] = $organizationId;
        $validated['product_id'] = $product->id;
        $validated['status'] = $validated['status'] ?? ProductSerial::STATUS_AVAILABLE;

        $serial = ProductSerial::create($validated);

        return response()->json([
            'message' => __('Serial number created successfully'),
            'data' => new ProductSerialResource($serial),
        ], 201);
    }

    /**
     * Display a specific serial number.
     */
    public function show(Request $request, Product $product, ProductSerial $serial): JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => __('Product not found')], 404);
        }

        if ($serial->product_id !== $product->id) {
            return response()->json(['message' => __('Serial not found')], 404);
        }

        return response()->json([
            'data' => new ProductSerialResource($serial),
        ]);
    }

    /**
     * Update a serial number (primarily status changes).
     */
    public function update(Request $request, Product $product, ProductSerial $serial, ChangeSerialStatus $changeStatus): JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => __('Product not found')], 404);
        }

        if ($serial->product_id !== $product->id) {
            return response()->json(['message' => __('Serial not found')], 404);
        }

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(ProductSerial::VALID_STATUSES)],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $serial = $changeStatus->handle($serial, $validated);
        } catch (InvalidStateException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                /** @var 'transferred'|'written_off'|'consumed'|'serial_reserved'|'already_allocated' */
                'error' => $e->errorCode,
            ], 409);
        }

        return response()->json([
            'message' => __('Serial number updated successfully'),
            'data' => new ProductSerialResource($serial),
        ]);
    }
}
