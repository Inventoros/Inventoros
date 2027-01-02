<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Platform\Exceptions\BusinessRuleException;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Stock\Models\StockAudit;
use App\Domains\Stock\Models\StockAuditItem;
use App\Domains\Stock\Services\StockAuditReadService;
use App\Domains\Stock\Services\StockAuditReviewService;
use App\Domains\Stock\Services\StockAuditService;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Controllers\Api\Concerns\HandlesApiResponses;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StockAudit\RecordStockAuditCountRequest;
use App\Http\Requests\Api\StockAudit\StoreStockAuditRequest;
use App\Http\Requests\StockAudit\ReviewStockAuditCountRequest;
use App\Http\Resources\StockAuditItemResource;
use App\Http\Resources\StockAuditResource;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @tags Stock Audits
 */
class StockAuditController extends Controller
{
    use HandlesApiResponses;

    /** The audit's own relations, with only the columns StockAuditResource shows. */
    private const AUDIT_RELATIONS = ['warehouseLocation:id,name,code', 'warehouse', 'creator:id,name'];

    public function reviewCount(ReviewStockAuditCountRequest $request, StockAudit $stockAudit, StockAuditItem $item, StockAuditReviewService $reviews): JsonResponse
    {
        $this->ensureOwnedOr404($request, $stockAudit, __('Stock audit not found'));
        $data = $request->validated();
        try {
            $reviews->decide($stockAudit, $item, $request->user(), $data['decision'], $data['expected_revision'], $data['notes'] ?? null);
        } catch (InvalidStateException $error) {
            return response()->json(['message' => $error->getMessage(), 'error' => $error->errorCode],
                in_array($error->errorCode, ['stale_count', 'review_already_decided'], true) ? 409 : 422);
        }

        return response()->json(['data' => new StockAuditItemResource($item->fresh(self::itemRelations()))]);
    }

    /**
     * List stock audits.
     */
    #[QueryParameter('status', description: 'Filter by status', type: 'string', enum: ['draft', 'in_progress', 'completed', 'cancelled'])]
    #[QueryParameter('audit_type', description: 'Filter by audit type', type: 'string', enum: ['full', 'cycle', 'spot'])]
    #[QueryParameter('sort_by', description: 'Sort field (default: created_at)', type: 'string')]
    #[QueryParameter('sort_dir', description: 'Sort direction: asc or desc (default: desc)', type: 'string', enum: ['asc', 'desc'])]
    #[QueryParameter('per_page', description: 'Items per page (default: 15, max: 100)', type: 'integer')]
    public function index(Request $request): AnonymousResourceCollection
    {
        $organizationId = $request->user()->organization_id;

        $query = StockAudit::with(self::AUDIT_RELATIONS)
            ->withCount('items')
            ->forOrganization($organizationId)
            ->tap(fn ($q) => app(WarehouseAccessService::class)->scopeStockAudits($q, $request->user()))
            ->when($this->filterValues($request, 'status'), function ($query, $statuses) {
                $query->whereIn('stock_audits.status', $statuses);
            })
            ->when($request->input('audit_type'), function ($query, $type) {
                $query->byType($type);
            });

        // Sorting (allowlist to prevent SQL injection)
        $allowedSortColumns = ['created_at', 'updated_at', 'audit_number', 'status', 'started_at', 'completed_at'];
        $sortBy = in_array($request->input('sort_by'), $allowedSortColumns) ? $request->input('sort_by') : 'created_at';
        $sortDir = ($this->filter($request, 'sort_dir') === 'asc') ? 'asc' : 'desc';
        $query->orderBy($sortBy, $sortDir);

        $perPage = $this->perPage($request);
        $audits = $query->paginate($perPage);

        return StockAuditResource::collection($audits);
    }

    /**
     * Display the specified stock audit.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  StockAudit  $stockAudit  The stock audit to display
     */
    public function show(Request $request, StockAudit $stockAudit): JsonResponse
    {
        if ($stockAudit->organization_id !== $request->user()->organization_id) {
            return response()->json([
                'message' => __('Stock audit not found'),
                'error' => 'not_found',
            ], 404);
        }

        app(WarehouseAccessService::class)->authorizeStockAudit($request->user(), $stockAudit);

        $request->validate(['include_items' => ['sometimes', 'in:0,1,true,false']]);
        $stockAudit->load(self::AUDIT_RELATIONS);
        if ($request->boolean('include_items', true)) {
            $stockAudit->load(self::itemRelations('items.'));
        }

        return response()->json([
            'data' => new StockAuditResource($stockAudit),
            'summary' => app(StockAuditReadService::class)->summary($stockAudit),
        ]);
    }

    /**
     * Create a draft stock audit.
     *
     * Items are seeded from `product_ids` when given, otherwise from the
     * products at `warehouse_location_id`, otherwise from every active product.
     */
    public function store(StoreStockAuditRequest $request, StockAuditService $audits): JsonResponse
    {
        $audit = $audits->create($request->user()->organization_id, $request->user(), $request->validated());

        return response()->json([
            'message' => __('Stock audit created successfully'),
            'data' => new StockAuditResource($this->loaded($audit, $request->boolean('include_items', true))),
        ], 201);
    }

    /**
     * Start a draft audit, snapshotting current system quantities.
     */
    public function start(Request $request, StockAudit $stockAudit, StockAuditService $audits): JsonResponse
    {
        $this->ensureOwnedOr404($request, $stockAudit, __('Stock audit not found'));

        try {
            $audits->start($stockAudit, $request->user());
        } catch (BusinessRuleException $e) {
            return $this->stateError($e);
        }

        return response()->json([
            'message' => __('Stock audit started'),
            'data' => new StockAuditResource($this->loaded($stockAudit->fresh(), $request->boolean('include_items', true))),
        ]);
    }

    /**
     * Record the physical count for one item of an in-progress audit.
     */
    public function recordCount(RecordStockAuditCountRequest $request, StockAudit $stockAudit, StockAuditItem $item, StockAuditService $audits): JsonResponse
    {
        $this->ensureOwnedOr404($request, $stockAudit, __('Stock audit not found'));

        $validated = $request->validated();

        try {
            $audits->recordCount($stockAudit, $item, $request->user(), (int) $validated['counted_quantity'], $validated['notes'] ?? null, $validated['expected_revision'] ?? null);
        } catch (BusinessRuleException $e) {
            if ($e instanceof InvalidStateException && $e->errorCode === 'stale_count') {
                return response()->json(['message' => $e->getMessage(), 'error' => 'stale_count'], 409);
            }

            return $this->stateError($e);
        }

        return response()->json([
            'message' => __('Count recorded'),
            'data' => new StockAuditItemResource($item->fresh(self::itemRelations())),
        ]);
    }

    /**
     * Complete an in-progress audit, booking a recount stock adjustment for
     * every counted item that differs from its system quantity.
     */
    public function complete(Request $request, StockAudit $stockAudit, StockAuditService $audits): JsonResponse
    {
        $this->ensureOwnedOr404($request, $stockAudit, __('Stock audit not found'));
        $request->validate(['allow_uncounted' => ['sometimes', 'boolean']]);

        try {
            // allow_uncounted=true confirms completing with uncounted lines,
            // which are left unchanged; without it they refuse (422).
            $adjustmentsCreated = $audits->complete($stockAudit, $request->user(), $request->boolean('allow_uncounted'));
        } catch (BusinessRuleException $e) {
            return $this->stateError($e);
        }

        return response()->json([
            'message' => __('Stock audit completed'),
            'adjustments_created' => $adjustmentsCreated,
            'data' => new StockAuditResource($this->loaded($stockAudit->fresh(), $request->boolean('include_items', true))),
        ]);
    }

    private function loaded(StockAudit $audit, bool $includeItems = true): StockAudit
    {
        $audit->load(self::AUDIT_RELATIONS);

        return $includeItems ? $audit->load(self::itemRelations('items.')) : $audit;
    }

    /**
     * What a line carries. Archived products, variants and locations are
     * still named, as on the web page (StockAuditReadService::relations()):
     * an audit is a record of what was counted. The whole product and
     * variant are loaded because the REST line embeds their resources; the
     * location and counter keep the read service's narrow columns, so no
     * password hash or two-factor secret is read for a line.
     *
     * @return array<string, \Closure|string>
     */
    private static function itemRelations(string $prefix = ''): array
    {
        $relations = StockAuditReadService::relations();
        $withTrashed = fn ($query) => $query->withTrashed();
        $relations['product'] = $withTrashed;
        $relations['variant'] = $withTrashed;

        return array_combine(
            array_map(fn (string $name) => $prefix.$name, array_keys($relations)),
            array_values($relations),
        );
    }
}
