<?php

declare(strict_types=1);

namespace App\Domains\Stock\Services;

use App\Domains\Approvals\Support\ApprovalSettings;
use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Platform\Support\SequenceNumberRetry;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\ProductLocationStock;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Models\StockAudit;
use App\Domains\Stock\Models\StockAuditCount;
use App\Domains\Stock\Models\StockAuditItem;
use App\Domains\Stock\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The single implementation of the stock-audit (cycle count) write path:
 * create, start, record counts and complete.
 *
 * Shared by the web StockAuditController and the REST API so the snapshot of
 * system quantities, count recording and recount adjustments cannot drift
 * between surfaces. State violations throw InvalidStateException.
 */
final class StockAuditService
{
    public function __construct(
        private readonly WarehouseAccessService $warehouseAccess,
        private readonly StockAuditSnapshot $snapshot,
        private readonly ProductLocationStockService $bins,
    ) {}

    /**
     * Create a draft audit and seed one item per product in scope.
     *
     * The lines are inserted with one INSERT ... SELECT (see
     * StockAuditSnapshot), so the cost does not grow with the inventory.
     *
     * @param  array{name: string, description?: string|null, audit_type: string, warehouse_location_id?: int|null, notes?: string|null, product_ids?: array<int, int>|null}  $data
     *
     * @api
     */
    public function create(int $organizationId, User $actor, array $data): StockAudit
    {
        // Verify location belongs to organization if provided
        if (! empty($data['warehouse_location_id'])) {
            ProductLocation::where('id', $data['warehouse_location_id'])
                ->forOrganization($organizationId)
                ->firstOrFail();
        }

        // A restricted user audits their own warehouses only; an audit with no
        // location spans the whole organization.
        $warehouseId = ! empty($data['warehouse_id']) ? (int) $data['warehouse_id'] : null;
        if ($warehouseId !== null) {
            Warehouse::forOrganization($organizationId)->findOrFail($warehouseId);
            $this->warehouseAccess->authorizeWarehouse($actor, $warehouseId);
            if (! empty($data['warehouse_location_id']) && ! ProductLocation::whereKey($data['warehouse_location_id'])->where('warehouse_id', $warehouseId)->exists()) {
                throw ValidationException::withMessages(['warehouse_location_id' => 'The location must be in the selected warehouse.']);
            }
        } else {
            $this->warehouseAccess->authorizeLocation($actor, $data['warehouse_location_id'] ?? null);
        }

        return SequenceNumberRetry::create(fn () => DB::transaction(function () use ($data, $organizationId, $actor, $warehouseId) {
            $audit = StockAudit::create([
                'organization_id' => $organizationId,
                'audit_number' => StockAudit::generateAuditNumber($organizationId),
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'status' => 'draft',
                'audit_type' => $data['audit_type'],
                'warehouse_id' => $warehouseId,
                'warehouse_location_id' => $data['warehouse_location_id'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
                // The organization's stock-adjustment approval workflow
                // overrides an opt-out: a recount is a stock adjustment.
                'require_variance_approval' => (bool) ($data['require_variance_approval'] ?? false) || self::organizationRequiresReview($organizationId),
            ]);

            // Get products to include in the audit
            $productQuery = ! empty($data['product_ids'])
                // Specific products selected
                ? Product::forOrganization($organizationId)->active()->whereIntegerInRaw('id', $data['product_ids'])
                : $this->productsInScope($organizationId, $audit->warehouse_location_id);

            // A location-scoped audit counts that bin; otherwise the line
            // shows the product's primary location.
            $this->snapshot->seed($audit, $productQuery);

            return $audit;
        }));
    }

    /**
     * Change a draft audit. A location that differs rebuilds its lines (see
     * moveDraft()).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException When it is no longer a draft
     */
    public function updateDraft(StockAudit $audit, User $actor, array $data): void
    {
        DB::transaction(function () use ($audit, $actor, $data): void {
            $locked = StockAudit::whereKey($audit->id)->where('organization_id', $actor->organization_id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['audit' => __('Only draft audits can be edited.')]);
            }
            $this->warehouseAccess->authorizeStockAudit($actor, $locked);
            // The lines belong to the location they were drawn up for.
            $this->moveDraft($locked, isset($data['warehouse_location_id']) ? (int) $data['warehouse_location_id'] : null);
            $locked->update([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'audit_type' => $data['audit_type'],
                'notes' => $data['notes'] ?? null,
                'require_variance_approval' => (bool) ($data['require_variance_approval'] ?? $locked->require_variance_approval)
                    || self::organizationRequiresReview((int) $locked->organization_id),
            ]);
        }, 3);
    }

    /**
     * Delete a draft audit. The status is read again under the audit row
     * lock that start() takes, so a draft started meanwhile is not deleted.
     *
     * @throws InvalidStateException invalid_status when it is no longer a draft
     */
    public function deleteDraft(StockAudit $audit, User $actor): void
    {
        $this->warehouseAccess->authorizeStockAudit($actor, $audit);

        DB::transaction(function () use ($audit, $actor): void {
            $locked = StockAudit::whereKey($audit->id)->where('organization_id', $actor->organization_id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft') {
                throw new InvalidStateException('Only draft audits can be deleted.', 'invalid_status');
            }

            $locked->delete();
        });
    }

    /**
     * Point a draft audit at another location (null: the whole organization)
     * and rebuild its lines for it, so a line never carries the bin or the
     * quantity of the old location. An audit that covered everything in its
     * old scope covers everything in the new one; hand-picked products (or a
     * cycle count's) stay picked.
     *
     * Runs inside the caller's transaction, which holds the audit row lock.
     */
    public function moveDraft(StockAudit $audit, ?int $locationId): void
    {
        if ($audit->status !== 'draft') {
            throw new InvalidStateException('Only draft audits can be edited.', 'invalid_status');
        }

        $oldLocationId = $audit->warehouse_location_id !== null ? (int) $audit->warehouse_location_id : null;

        if ($oldLocationId === $locationId) {
            return;
        }

        $organizationId = (int) $audit->organization_id;
        $listed = $audit->items()->distinct()->pluck('product_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $inScope = $this->snapshot->countable($this->productsInScope($organizationId, $oldLocationId))
            ->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();

        $audit->update(['warehouse_location_id' => $locationId]);
        $audit->items()->delete();

        $this->snapshot->seed($audit, $audit->cycle_count_schedule_id === null && $listed === $inScope
            ? $this->productsInScope($organizationId, $locationId)
            : Product::forOrganization($organizationId)->active()->whereIntegerInRaw('id', $listed));
        $audit->unsetRelation('items');
    }

    /**
     * The active products an audit of a location covers: those assigned to
     * it, and those that have stock binned there although their primary
     * location is elsewhere. Every active product without a location.
     *
     * @return Builder<Product>
     */
    private function productsInScope(int $organizationId, ?int $locationId): Builder
    {
        return Product::forOrganization($organizationId)->active()
            ->when($locationId !== null, fn (Builder $query) => $query->where(fn ($q) => $q
                ->where('location_id', $locationId)
                ->orWhereIn('id', ProductLocationStock::query()
                    ->select('product_id')
                    ->where('location_id', $locationId)
                    ->where('quantity', '>', 0))
                ->orWhereHas('activeVariants.locationStocks', fn ($bins) => $bins->where('location_id', $locationId)->where('quantity', '>', 0))));
    }

    /**
     * Start a draft audit, snapshotting current system quantities.
     *
     * @api
     */
    public function start(StockAudit $stockAudit, User $actor): StockAudit
    {
        $this->warehouseAccess->authorizeStockAudit($actor, $stockAudit);

        return DB::transaction(function () use ($stockAudit, $actor) {
            InventoryWorkflowLock::acquire((int) $stockAudit->organization_id);
            $locked = StockAudit::whereKey($stockAudit->getKey())->lockForUpdate()->firstOrFail();
            $this->warehouseAccess->authorizeStockAudit($actor, $locked);
            $this->assertWarehouseScope($locked);

            if ($locked->status !== 'draft') {
                throw new InvalidStateException('Only draft audits can be started.', 'invalid_status');
            }

            if (! $locked->items()->exists()) {
                throw new InvalidStateException('Cannot start an audit with no items.', 'no_items');
            }

            // Snapshot only after claiming the draft under the same lock
            // completion and counting use. A stale start cannot reopen it.
            // One UPDATE re-reads every line, however many there are.
            $this->snapshot->refresh($locked);

            $locked->update([
                'status' => 'in_progress',
                'started_at' => now(),
                'require_variance_approval' => $locked->require_variance_approval || self::organizationRequiresReview((int) $locked->organization_id),
            ]);
            $stockAudit->setRawAttributes($locked->getAttributes(), true);
            // Lines loaded before the snapshot are stale; load them again on use.
            $stockAudit->unsetRelation('items');

            return $stockAudit;
        });
    }

    /**
     * Record the physical count for one audit item.
     *
     * Pass the item's count_revision as expectedRevision to reject a delayed
     * update when its evidence has changed. Omitting it retains the existing
     * unconditional write contract. A conflict throws stale_count.
     *
     * @api
     */
    public function recordCount(StockAudit $stockAudit, StockAuditItem $item, User $actor, int $countedQuantity, ?string $notes = null, ?string $expectedRevision = null): StockAuditItem
    {
        $this->warehouseAccess->authorizeStockAudit($actor, $stockAudit);

        return DB::transaction(function () use ($stockAudit, $item, $actor, $countedQuantity, $notes, $expectedRevision) {
            // Parent before item: serialize counts with completion so no
            // count can overwrite the evidence after its stock was booked.
            $locked = StockAudit::whereKey($stockAudit->getKey())->lockForUpdate()->firstOrFail();
            $this->warehouseAccess->authorizeStockAudit($actor, $locked);
            $this->assertWarehouseScope($locked);

            if ($locked->status !== 'in_progress') {
                throw new InvalidStateException('Audit is not in progress', 'invalid_status');
            }

            $lockedItem = StockAuditItem::whereKey($item->getKey())->lockForUpdate()->firstOrFail();
            if ($lockedItem->stock_audit_id !== $locked->id) {
                throw new InvalidStateException('Item does not belong to this audit', 'item_mismatch');
            }

            if ($expectedRevision !== null && ! hash_equals($lockedItem->count_revision, $expectedRevision)) {
                throw new InvalidStateException('This count has changed. Review the latest count before saving yours.', 'stale_count');
            }

            // Measure the variance against the stock on hand now, not the
            // snapshot taken when the audit started. Stock that moved between
            // the start and this count is already reflected on the shelf, so
            // booking counted - start snapshot would apply it a second time.
            // Lock the stock row so no movement lands between this read and
            // the count being saved.
            DB::table('products')->where('id', $lockedItem->product_id)->lockForUpdate()->first();
            if ($lockedItem->product_variant_id !== null) {
                DB::table('product_variants')->where('id', $lockedItem->product_variant_id)->lockForUpdate()->first();
            }
            $this->snapshot->refresh($locked, $lockedItem);
            $lockedItem->refresh();

            $lockedItem->forceFill([
                'count_sequence' => (int) $lockedItem->count_sequence + 1,
                'review_status' => $locked->require_variance_approval && $countedQuantity !== $lockedItem->system_quantity ? 'pending' : 'not_required',
                'review_revision' => null, 'reviewed_by' => null, 'reviewer_name' => null, 'reviewed_at' => null, 'review_notes' => null,
                'counted_quantity' => $countedQuantity,
                'discrepancy' => $countedQuantity - $lockedItem->system_quantity,
                'status' => 'counted',
                'counted_by' => $actor->id,
                'counted_at' => now(),
                'notes' => $notes ?? $lockedItem->notes,
            ])->save();
            StockAuditCount::create([
                'organization_id' => $locked->organization_id, 'stock_audit_id' => $locked->id,
                'stock_audit_item_id' => $lockedItem->id, 'sequence' => $lockedItem->count_sequence,
                'system_quantity' => $lockedItem->system_quantity, 'counted_quantity' => $lockedItem->counted_quantity,
                'discrepancy' => $lockedItem->discrepancy, 'counted_by' => $actor->id, 'actor_name' => $actor->name,
                'counted_at' => $lockedItem->counted_at, 'notes' => $lockedItem->notes, 'is_snapshot' => false,
            ]);
            $item->setRawAttributes($lockedItem->getAttributes(), true);

            return $item;
        });
    }

    /**
     * Complete an in-progress audit, booking a recount adjustment for every
     * counted item whose count differs from the system quantity.
     *
     * The location bins move with the total: a location-scoped audit books
     * each variance into the audited bin; an organization-wide audit lets
     * StockAdjustment::adjust() drain a shortfall from the bins in
     * fulfilment order and put an overage in the primary bin.
     *
     * Lines nobody counted never adjust stock. Completing while any are left
     * is refused unless the caller confirms it with $allowUncounted, so an
     * audit cannot be closed at 0% by accident.
     *
     * @return int the number of stock adjustments created
     *
     * @throws InvalidStateException uncounted_items when lines are uncounted and not allowed
     * @throws InvalidStateException completion_vetoed when a stock_audit_completing filter refuses
     *
     * @api
     */
    public function complete(StockAudit $stockAudit, User $actor, bool $allowUncounted = false): int
    {
        $this->warehouseAccess->authorizeStockAudit($actor, $stockAudit);

        if ($stockAudit->status !== 'in_progress') {
            throw new InvalidStateException('Only in-progress audits can be completed.', 'invalid_status');
        }

        // An audit started before the organization turned stock-adjustment
        // approvals on still has its variances reviewed. This is committed on
        // its own so the review gate below can refuse and the lines become
        // reviewable.
        if (self::organizationRequiresReview((int) $stockAudit->organization_id)) {
            StockAudit::whereKey($stockAudit->getKey())->where('status', 'in_progress')
                ->where('require_variance_approval', false)->update(['require_variance_approval' => true]);
        }

        $adjustmentsCreated = 0;

        DB::transaction(function () use ($stockAudit, $actor, $allowUncounted, &$adjustmentsCreated) {
            // Lock and re-read the audit so two concurrent completions
            // serialize on this row; the second waits, then sees the
            // 'completed' status and is rejected below — otherwise both
            // would re-apply every recount adjustment (double write).
            $locked = StockAudit::whereKey($stockAudit->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'in_progress') {
                throw new InvalidStateException('Only in-progress audits can be completed.', 'invalid_status');
            }

            $this->assertWarehouseScope($locked);
            if ($locked->require_variance_approval) {
                foreach ($locked->items()->lazyById(200) as $line) {
                    if (StockAuditReviewService::needsReview($line)) {
                        throw new InvalidStateException('Review all variances and finish requested recounts before completing the audit.', 'unreviewed_variances');
                    }
                }
            }
            DB::table('products')->where('organization_id', $locked->organization_id)
                ->whereIn('id', $locked->items()->select('product_id'))->select('id')->orderBy('id')->lockForUpdate()
                ->chunkById(500, static function (): void {});

            $uncounted = $locked->items()->whereNull('counted_quantity')->count();
            $total = $locked->items()->count();
            if ($uncounted > 0 && ! $allowUncounted) {
                throw new InvalidStateException(
                    "{$uncounted} of {$total} item(s) have not been counted. Count them, or confirm completing without them (uncounted items are left unchanged).",
                    'uncounted_items',
                );
            }

            // Plugins may refuse (or hold) the completion: true allows it, a
            // string is the reason it is refused, false a generic refusal.
            // Runs under the audit lock, before anything is booked.
            $verdict = apply_filters('stock_audit_completing', true, $locked, $actor, $allowUncounted);

            if ($verdict !== true) {
                throw new InvalidStateException(
                    is_string($verdict) && trim($verdict) !== ''
                        ? $verdict
                        : 'An installed plugin is not allowing this audit to be completed yet.',
                    'completion_vetoed',
                );
            }

            // withTrashed: a product deleted after it was counted still books
            // its recount; without it the relation is null and the
            // adjustment fails, so the audit could never be completed.
            $withTrashed = fn ($query) => $query->withTrashed();
            foreach ($locked->items()->with(['product' => $withTrashed, 'variant' => $withTrashed])->lazyById(200) as $item) {
                if ($locked->require_variance_approval && StockAuditReviewService::needsReview($item)) {
                    throw new InvalidStateException('Review all variances and finish requested recounts before completing the audit.', 'unreviewed_variances');
                }
                // Skip items that haven't been counted
                if ($item->counted_quantity === null) {
                    if (! $allowUncounted) {
                        throw new InvalidStateException('An audit line has not been counted.', 'uncounted_items');
                    }

                    continue;
                }

                $discrepancy = $item->counted_quantity - $item->system_quantity;

                // The variance is relative to stock when the line was counted,
                // so later movements stay booked. If what left since then is
                // more than the count found, the count no longer describes the
                // shelf: refuse rather than drive stock negative.
                // Read it fresh: an earlier line of this audit may have just
                // adjusted the same product in another bin.
                $onHand = (int) ($item->product_variant_id !== null
                    ? DB::table('product_variants')->where('id', $item->product_variant_id)->value('stock')
                    : DB::table('products')->where('id', $item->product_id)->value('stock'));
                if ($discrepancy < 0 && $onHand + $discrepancy < 0) {
                    throw $this->stockMoved($item);
                }

                // The same for the bin the variance is booked into: units that
                // left it since the count must not take it below zero.
                $binId = $locked->warehouse_id !== null ? $item->location_id : $locked->warehouse_location_id;
                if ($discrepancy < 0 && $binId !== null
                    && $this->bins->onHandAt($item->variant ?? $item->product, (int) $binId) + $discrepancy < 0) {
                    throw $this->stockMoved($item);
                }

                $item->update([
                    'discrepancy' => $discrepancy,
                    'status' => 'adjusted',
                ]);

                // Create stock adjustment if there's a discrepancy
                if ($discrepancy !== 0) {
                    if ($item->product_variant_id !== null) {
                        StockAdjustment::adjustVariant(
                            variant: $item->variant,
                            quantity: $discrepancy,
                            type: 'recount',
                            reason: "Stock audit: {$locked->audit_number}",
                            notes: "Audit '{$locked->name}' - System: {$item->system_quantity}, Counted: {$item->counted_quantity}",
                            reference: $locked, actor: $actor, locationId: $locked->warehouse_id !== null ? $item->location_id : $locked->warehouse_location_id,
                        );
                    } else {
                        StockAdjustment::adjust(
                            product: $item->product,
                            quantity: $discrepancy,
                            type: 'recount',
                            reason: "Stock audit: {$locked->audit_number}",
                            notes: "Audit '{$locked->name}' - System: {$item->system_quantity}, Counted: {$item->counted_quantity}",
                            reference: $locked,
                            actor: $actor,
                            locationId: $locked->warehouse_id !== null ? $item->location_id : $locked->warehouse_location_id,
                        );
                    }
                    $adjustmentsCreated++;
                }
            }

            $locked->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);
        });

        return $adjustmentsCreated;
    }

    /**
     * Whether the organization holds stock adjustments for approval, which
     * makes variance review mandatory on its stock audits.
     */
    public static function organizationRequiresReview(int $organizationId): bool
    {
        return ApprovalSettings::forOrganization($organizationId)->stockAdjustmentsEnabled;
    }

    private function stockMoved(StockAuditItem $item): InvalidStateException
    {
        $label = $item->variant?->sku ?? $item->product?->sku ?? $item->product?->name ?? (string) $item->product_id;

        return new InvalidStateException(
            "Stock for {$label} has moved since it was counted and completing would take it below zero. Recount it, then complete the audit.",
            'stock_moved_since_count',
        );
    }

    private function assertWarehouseScope(StockAudit $audit): void
    {
        if ($audit->warehouse_id !== null && $audit->items()->whereDoesntHave('location', fn ($q) => $q->where('warehouse_id', $audit->warehouse_id))->exists()) {
            throw new InvalidStateException('An audited location has moved or been removed. Create a new audit for the current warehouse layout.', 'scope_changed');
        }
    }
}
