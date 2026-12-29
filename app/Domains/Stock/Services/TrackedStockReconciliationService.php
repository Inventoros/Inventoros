<?php

declare(strict_types=1);

namespace App\Domains\Stock\Services;

use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Models\User;
use App\Domains\Stock\Enums\TrackingType;
use App\Domains\Stock\Models\ProductBatch;
use App\Domains\Stock\Models\ProductSerial;
use App\Domains\Stock\Models\StockAdjustment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Surfaces (and optionally corrects) drift between a product's recorded
 * stock and its batch/serial tracking records.
 *
 * For batch/serial-tracked products the tracking tables are maintained
 * independently of products.stock, so the two can silently diverge — a
 * batch received without a matching adjustment, a serial marked sold
 * outside the normal fulfilment path, and so on. Until batch/serial
 * records become the authoritative source of stock, this service gives
 * operators a way to detect that drift and, when they choose, to correct
 * products.stock to match the tracking records through the same audited
 * adjustment path every other stock change uses.
 */
final class TrackedStockReconciliationService
{
    /**
     * The tracked total for a product is:
     *  - batch:  the sum of its batch quantities;
     *  - serial: the count of its serials that are still available.
     *
     * @return Collection<int, array{
     *     product: Product,
     *     tracking_type: string,
     *     recorded_stock: int,
     *     tracked_total: int,
     *     difference: int
     * }>
     */
    public function discrepancies(int $organizationId): Collection
    {
        return Product::query()
            ->where('organization_id', $organizationId)
            ->whereIn('tracking_type', [TrackingType::BATCH->value, TrackingType::SERIAL->value])
            ->get()
            ->map(fn (Product $product): array => $this->state($product))
            ->filter(fn (array $row): bool => $row['difference'] !== 0)
            ->values();
    }

    /**
     * Correct products.stock to match the tracking records for every drifted
     * product in the organization. Each correction is written through the
     * audited recount adjustment path (row-locked, logged, webhook-fired),
     * never a raw stock overwrite, and is attributed to $actor.
     *
     * Without $allowDecrease, stock is only ever raised. Units with no record
     * are a normal state (opening stock, PO receipts), so lowering stock to
     * the record count could wipe out real stock. Each product left alone for
     * that reason is passed to $onSkippedDecrease.
     *
     * @param  (callable(array{product: Product, tracking_type: string, recorded_stock: int, tracked_total: int, difference: int}): void)|null  $onSkippedDecrease
     * @return int the number of products corrected
     */
    public function reconcile(int $organizationId, User $actor, bool $allowDecrease = false, ?callable $onSkippedDecrease = null): int
    {
        $fixed = 0;
        $skipped = [];

        $candidates = Product::query()->where('organization_id', $organizationId)
            ->whereIn('tracking_type', [TrackingType::BATCH->value, TrackingType::SERIAL->value])
            ->select('id')->lazyById(250);

        foreach ($candidates as $candidate) {
            $fixed += DB::transaction(function () use ($candidate, $organizationId, $actor, $allowDecrease, &$skipped): int {
                // A retried attempt decides afresh.
                unset($skipped[$candidate->id]);
                // Discovery is not evidence for a write: stock/tracking may
                // have changed or the product may have been archived meanwhile.
                $product = Product::query()->where('organization_id', $organizationId)
                    ->whereIn('tracking_type', [TrackingType::BATCH->value, TrackingType::SERIAL->value])
                    ->whereKey($candidate->id)->lockForUpdate()->first();
                if ($product === null) {
                    return 0;
                }
                $row = $this->state($product, lockTracking: true);
                if ($row['difference'] === 0) {
                    return 0;
                }
                if ($row['difference'] < 0 && ! $allowDecrease) {
                    $skipped[$product->id] = $row;

                    return 0;
                }
                StockAdjustment::adjust(
                    product: $row['product'],
                    quantity: $row['difference'],
                    type: 'recount',
                    reason: 'Tracked-stock reconciliation',
                    notes: sprintf(
                        'Reconciled to %s records: recorded %d, tracked %d.',
                        $row['tracking_type'],
                        $row['recorded_stock'],
                        $row['tracked_total'],
                    ),
                    actor: $actor,
                );

                return 1;
            }, 3);
        }

        // Reported once the transactions are done, so a retried attempt
        // cannot report a product twice or one it went on to correct.
        if ($onSkippedDecrease !== null) {
            foreach ($skipped as $row) {
                $onSkippedDecrease($row);
            }
        }

        return $fixed;
    }

    /**
     * How many of a batch- or serial-tracked product's units have no batch or
     * serial record: recorded stock minus the tracked total, never below 0.
     * Opening stock and PO receipts book units without records. Always 0 for
     * an untracked product.
     */
    public function untrackedUnits(Product $product): int
    {
        if (! $this->isTracked($product)) {
            return 0;
        }

        return max(0, -$this->state($product)['difference']);
    }

    private function isTracked(Product $product): bool
    {
        $type = $product->tracking_type instanceof TrackingType
            ? $product->tracking_type : TrackingType::tryFrom((string) $product->tracking_type);

        return $type === TrackingType::BATCH || $type === TrackingType::SERIAL;
    }

    private function state(Product $product, bool $lockTracking = false): array
    {
        $type = $product->tracking_type instanceof TrackingType
            ? $product->tracking_type : TrackingType::from((string) $product->tracking_type);
        $query = ($type === TrackingType::BATCH ? ProductBatch::query() : ProductSerial::query())
            ->where('organization_id', $product->organization_id)->where('product_id', $product->id);
        if ($lockTracking) {
            // Locking reads also see current rows if a caller already opened
            // a repeatable-read transaction before discovering candidates.
            // Fetch bounded pages; SQL aggregate queries cannot use FOR UPDATE
            // on every supported database.
            $columns = $type === TrackingType::BATCH ? ['id', 'quantity'] : ['id', 'status'];
            $trackedTotal = 0;
            foreach ($query->select($columns)->lockForUpdate()->lazyById(500) as $record) {
                $trackedTotal += $type === TrackingType::BATCH
                    ? (int) $record->quantity : (int) ($record->status === ProductSerial::STATUS_AVAILABLE);
            }
        } else {
            $trackedTotal = $type === TrackingType::BATCH
                ? (int) $query->sum('quantity')
                : $query->where('status', ProductSerial::STATUS_AVAILABLE)->count();
        }
        $recorded = (int) $product->stock;

        return [
            'product' => $product, 'tracking_type' => $type->value,
            'recorded_stock' => $recorded, 'tracked_total' => $trackedTotal,
            'difference' => $trackedTotal - $recorded,
        ];
    }
}
