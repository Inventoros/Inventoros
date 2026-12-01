<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Catalog\Models\Product;
use App\Domains\Stock\Enums\TrackingType;
use App\Domains\Stock\Models\ProductSerial;
use App\Domains\Stock\Services\StockReservationService;
use App\Http\Controllers\Api\Concerns\HandlesApiResponses;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductSerialResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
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
            return response()->json(['message' => 'Product not found'], 404);
        }

        $query = $product->serials();

        if ($request->has('status')) {
            $query->withStatus($request->input('status'));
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
            return response()->json(['message' => 'Product not found'], 404);
        }

        if ($product->tracking_type !== TrackingType::SERIAL) {
            return response()->json([
                'message' => 'This product does not use serial tracking.',
                'errors' => ['tracking_type' => ['This product does not use serial tracking.']],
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
            'message' => 'Serial number created successfully',
            'data' => new ProductSerialResource($serial),
        ], 201);
    }

    /**
     * Display a specific serial number.
     */
    public function show(Request $request, Product $product, ProductSerial $serial): JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => 'Product not found'], 404);
        }

        if ($serial->product_id !== $product->id) {
            return response()->json(['message' => 'Serial not found'], 404);
        }

        return response()->json([
            'data' => new ProductSerialResource($serial),
        ]);
    }

    /**
     * Update a serial number (primarily status changes).
     */
    public function update(Request $request, Product $product, ProductSerial $serial): JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => 'Product not found'], 404);
        }

        if ($serial->product_id !== $product->id) {
            return response()->json(['message' => 'Serial not found'], 404);
        }

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(ProductSerial::VALID_STATUSES)],
            'notes' => ['nullable', 'string'],
        ]);

        return DB::transaction(function () use ($serial, $validated) {
            // Lock and re-read so two concurrent requests can't both allocate
            // the same physical serial to different orders.
            $locked = ProductSerial::whereKey($serial->getKey())->lockForUpdate()->firstOrFail();

            // The unit now belongs to another organization: changing this row
            // back would count it in both.
            if ($locked->status === ProductSerial::STATUS_TRANSFERRED) {
                return response()->json([
                    'message' => 'This serial number was transferred to another organization.',
                    'error' => 'transferred',
                ], 409);
            }

            // A serial built into a product by a work order is part of that
            // work order's record; freeing it here would leave the unit
            // counted both inside the assembly and on the shelf.
            if ($locked->status === ProductSerial::STATUS_WRITTEN_OFF) {
                return response()->json(['message' => 'This serial was written off by an administrator stock reset.', 'error' => 'written_off'], 409);
            }
            if ($locked->status === ProductSerial::STATUS_CONSUMED) {
                return response()->json([
                    'message' => 'This serial was consumed by a work order and cannot change status.',
                    'error' => 'consumed',
                ], 409);
            }

            $target = $validated['status'];

            // A serial held by a stock reservation stays available until its
            // owner consumes or releases the hold.
            if ($locked->status === ProductSerial::STATUS_AVAILABLE
                && $target !== ProductSerial::STATUS_AVAILABLE
                && app(StockReservationService::class)->isSerialHeld((int) $locked->id)) {
                return response()->json([
                    'message' => 'This serial number is reserved. Release its reservation first.',
                    'error' => 'serial_reserved',
                ], 409);
            }

            $allocating = in_array($target, [ProductSerial::STATUS_SOLD, ProductSerial::STATUS_RESERVED], true);
            $alreadyAllocated = in_array($locked->status, [ProductSerial::STATUS_SOLD, ProductSerial::STATUS_RESERVED], true);
            // reserved -> sold is the legitimate completion of a reservation.
            $completingReservation = $locked->status === ProductSerial::STATUS_RESERVED
                && $target === ProductSerial::STATUS_SOLD;

            if ($allocating && $alreadyAllocated && ! $completingReservation) {
                return response()->json([
                    'message' => 'This serial number is already allocated.',
                    'error' => 'already_allocated',
                ], 409);
            }

            $locked->update($validated);

            // Moving a serial OUT of an allocated state (sold/reserved) frees it.
            // Clear the order-line pin so a stale link can't make release skip it
            // or let it be silently re-allocated to a second order. order_item_id
            // is not fillable, so it is cleared explicitly here.
            if ($alreadyAllocated && ! $allocating) {
                $locked->order_item_id = null;
                $locked->save();
            }

            return response()->json([
                'message' => 'Serial number updated successfully',
                'data' => new ProductSerialResource($locked),
            ]);
        });
    }
}
