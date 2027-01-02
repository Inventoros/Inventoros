<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Catalog\Models\Product;
use App\Domains\Platform\Support\SequenceNumberRetry;
use App\Domains\Stock\Enums\TrackingType;
use App\Domains\Stock\Models\ProductBatch;
use App\Http\Controllers\Api\Concerns\HandlesApiResponses;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductBatchResource;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * @tags Batch Tracking
 */
class BatchTrackingController extends Controller
{
    use HandlesApiResponses;

    /**
     * List batches for a product.
     */
    public function index(Request $request, Product $product): AnonymousResourceCollection|JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => __('Product not found')], 404);
        }

        $batches = $product->batches()
            ->latest()
            ->paginate($this->perPage($request));

        return ProductBatchResource::collection($batches);
    }

    /**
     * Create a new batch for a product.
     */
    public function store(Request $request, Product $product): JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => __('Product not found')], 404);
        }

        if ($product->tracking_type !== TrackingType::BATCH) {
            return response()->json([
                'message' => __('This product does not use batch tracking.'),
                'errors' => ['tracking_type' => [__('This product does not use batch tracking.')]],
            ], 422);
        }

        $organizationId = $request->user()->organization_id;

        $validated = $request->validate([
            // A batch number names one lot of this product; another product
            // may use the same number.
            'batch_number' => ['nullable', 'string', 'max:255', Rule::unique('product_batches', 'batch_number')
                ->where('organization_id', $organizationId)
                ->where('product_id', $product->id)],
            'quantity' => ['required', 'integer', 'min:0'],
            'manufactured_date' => ['nullable', 'date'],
            'expiry_date' => ['nullable', 'date', 'after_or_equal:manufactured_date'],
            'notes' => ['nullable', 'string'],
        ]);

        $supplied = empty($validated['batch_number']) ? null : $validated['batch_number'];
        $validated['organization_id'] = $organizationId;
        $validated['product_id'] = $product->id;

        // A generated number that a concurrent request took meanwhile is
        // retried with a fresh one; the retry owns the transaction so each
        // attempt reads the sequence anew. A supplied number taken meanwhile
        // is the same refusal as the validation above.
        $batch = SequenceNumberRetry::create(fn () => DB::transaction(function () use ($validated, $supplied, $organizationId): ProductBatch {
            try {
                return ProductBatch::create(['batch_number' => $supplied ?? ProductBatch::generateBatchNumber($organizationId)] + $validated);
            } catch (QueryException $e) {
                if ($supplied !== null && SequenceNumberRetry::isUniqueConstraintViolation($e)) {
                    throw ValidationException::withMessages([
                        'batch_number' => [__('validation.unique', ['attribute' => __('validation.attributes.batch_number')])],
                    ]);
                }

                throw $e;
            }
        }));

        return response()->json([
            'message' => __('Batch created successfully'),
            'data' => new ProductBatchResource($batch),
        ], 201);
    }

    /**
     * Display a specific batch.
     */
    public function show(Request $request, Product $product, ProductBatch $batch): JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => __('Product not found')], 404);
        }

        if ($batch->product_id !== $product->id) {
            return response()->json(['message' => __('Batch not found')], 404);
        }

        return response()->json([
            'data' => new ProductBatchResource($batch),
        ]);
    }

    /**
     * Rename a batch or change its notes.
     *
     * The number stays unique on the product. Quantity and dates are not
     * edited here: quantity moves with stock, and a lot's dates travel with
     * it on transfers. Labels already printed keep the old number.
     */
    public function update(Request $request, Product $product, ProductBatch $batch): JsonResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => __('Product not found')], 404);
        }

        if ($batch->product_id !== $product->id) {
            return response()->json(['message' => __('Batch not found')], 404);
        }

        $validated = $request->validate([
            'batch_number' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('product_batches', 'batch_number')
                ->where('organization_id', $batch->organization_id)
                ->where('product_id', $product->id)
                ->ignore($batch->id)],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        try {
            $batch->update($validated);
        } catch (UniqueConstraintViolationException) {
            // Another request took the number after validation passed.
            throw ValidationException::withMessages([
                'batch_number' => [__('validation.unique', ['attribute' => __('validation.attributes.batch_number')])],
            ]);
        }

        return response()->json([
            'message' => __('Batch updated successfully'),
            'data' => new ProductBatchResource($batch),
        ]);
    }
}
