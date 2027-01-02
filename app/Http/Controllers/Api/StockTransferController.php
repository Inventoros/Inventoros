<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Platform\Exceptions\BusinessRuleException;
use App\Domains\Stock\Models\StockTransfer;
use App\Domains\Stock\Services\StockTransferService;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Controllers\Api\Concerns\HandlesApiResponses;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StockTransfer\ShipStockTransferRequest;
use App\Http\Requests\Api\StockTransfer\StoreStockTransferRequest;
use App\Http\Resources\StockTransferResource;
use App\Support\Search;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Stock transfers between locations. Every transition runs through
 * StockTransferService, the same implementation the web controller uses.
 *
 * @tags Stock Transfers
 */
class StockTransferController extends Controller
{
    use HandlesApiResponses;

    public function __construct(private readonly StockTransferService $transfers) {}

    /**
     * List stock transfers.
     */
    #[QueryParameter('search', description: 'Search by transfer number', type: 'string')]
    #[QueryParameter('status', description: 'Filter by status', type: 'string', enum: ['pending', 'in_transit', 'completed', 'cancelled'])]
    #[QueryParameter('warehouse_id', description: 'Only transfers into or out of this warehouse', type: 'integer')]
    #[QueryParameter('per_page', description: 'Items per page (default: 15, max: 100)', type: 'integer')]
    public function index(Request $request): AnonymousResourceCollection
    {
        $transfers = StockTransfer::with(['fromLocation', 'toLocation', 'transferredBy'])
            ->withCount('items')
            ->forOrganization($request->user()->organization_id)
            ->tap(fn ($q) => app(WarehouseAccessService::class)->scopeByAnyLocation($q, $request->user(), ['from_location_id', 'to_location_id']))
            ->when($request->input('warehouse_id'), function ($query, $warehouseId) {
                $query->where(function ($q) use ($warehouseId) {
                    $q->where('from_warehouse_id', $warehouseId)
                        ->orWhere('to_warehouse_id', $warehouseId)
                        ->orWhereHas('fromLocation', fn ($l) => $l->where('warehouse_id', $warehouseId))
                        ->orWhereHas('toLocation', fn ($l) => $l->where('warehouse_id', $warehouseId));
                });
            })
            ->when($this->filter($request, 'search'), fn ($query, $search) => Search::apply($query, ['transfer_number'], $search))
            ->when($this->filterValues($request, 'status'), fn ($query, $statuses) => $query->whereIn('stock_transfers.status', $statuses))
            ->latest()
            ->latest('id')
            ->paginate($this->perPage($request));

        return StockTransferResource::collection($transfers);
    }

    /**
     * Create a pending stock transfer.
     */
    public function store(StoreStockTransferRequest $request): JsonResponse
    {
        $transfer = $this->transfers->create($request->user()->organization_id, $request->user(), $request->validated());

        return response()->json([
            'message' => __('Stock transfer created successfully'),
            'data' => new StockTransferResource($this->loaded($transfer)),
        ], 201);
    }

    /**
     * Show a stock transfer.
     */
    public function show(Request $request, StockTransfer $stockTransfer): JsonResponse
    {
        $this->ensureOwnedOr404($request, $stockTransfer, __('Stock transfer not found'));
        $this->transfers->authorizeTransfer($request->user(), $stockTransfer);

        return response()->json(['data' => new StockTransferResource($this->loaded($stockTransfer))]);
    }

    public function prepare(Request $request, StockTransfer $stockTransfer): JsonResponse
    {
        return $this->transition($request, $stockTransfer, fn () => $this->transfers->prepare($stockTransfer, $request->user()), __('Stock reserved for transfer'));
    }

    /**
     * Mark a pending transfer as shipped (in transit).
     */
    public function ship(ShipStockTransferRequest $request, StockTransfer $stockTransfer): JsonResponse
    {
        return $this->transition($request, $stockTransfer, fn () => $this->transfers->ship($stockTransfer, $request->user(), $request->validated()), __('Stock transfer marked as in transit'));
    }

    /**
     * Complete a pending or in-transit transfer, moving each line's quantity
     * from the source location bin to the destination bin. A short source
     * bin is a 422.
     */
    public function complete(Request $request, StockTransfer $stockTransfer): JsonResponse
    {
        return $this->transition($request, $stockTransfer, fn () => $this->transfers->complete($stockTransfer, $request->user()), __('Stock transfer completed'), 'insufficient_stock');
    }

    /**
     * Cancel a pending or in-transit transfer.
     */
    public function cancel(Request $request, StockTransfer $stockTransfer): JsonResponse
    {
        return $this->transition($request, $stockTransfer, fn () => $this->transfers->cancel($stockTransfer, $request->user()), __('Stock transfer cancelled'));
    }

    /**
     * @param  callable(): StockTransfer  $action
     */
    private function transition(Request $request, StockTransfer $stockTransfer, callable $action, string $message, string $fallbackCode = 'invalid_state'): JsonResponse
    {
        $this->ensureOwnedOr404($request, $stockTransfer, __('Stock transfer not found'));

        try {
            $updated = $action();
        } catch (BusinessRuleException $e) {
            return $this->stateError($e, $fallbackCode);
        }

        return response()->json([
            'message' => $message,
            'data' => new StockTransferResource($this->loaded($updated->fresh())),
        ]);
    }

    private function loaded(StockTransfer $transfer): StockTransfer
    {
        return $transfer->load(['fromLocation', 'toLocation', 'transferredBy', 'completer', 'items.product', 'items.variant']);
    }
}
