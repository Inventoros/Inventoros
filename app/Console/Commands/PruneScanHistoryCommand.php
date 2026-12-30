<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Fulfillment\Enums\ShipmentStatus;
use App\Domains\Sales\Enums\OrderStatus;
use App\Domains\Sales\Models\Order;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Scanning\Models\ScanSession;
use App\Domains\Scanning\Models\ScanSessionLine;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Deletes scan station history older than --days (by default
 * config('scanning.history_days'), env SCAN_HISTORY_DAYS): scans, and finished or
 * cancelled sessions with their lines. Open sessions and their scans are kept
 * whatever their age, so a session left open can still be finished or
 * undone. A pick handed off to a shipment is kept, with its lines and units,
 * while its order is still pending or processing and that shipment still
 * exists and is not cancelled: that record is how the station knows the
 * shipment is its own. It is also kept while the order is marked shipped but
 * that shipment has not left the warehouse: the order can then still be
 * corrected back to processing (OrderService::revertMistakenShipment) and
 * the shipment still verified. A cancelled shipment is final and nothing reads its
 * pick any more (claims and "shipped elsewhere" skip cancelled shipments), so
 * that pick goes like any other. Only the station's own history goes:
 * the stock adjustments, transfers, shipments and audit counts the scans made
 * are core records and stay.
 */
final class PruneScanHistoryCommand extends Command
{
    protected $signature = 'scan:prune-history {--days= : Keep this many days of scan history (default: scanning.history_days, SCAN_HISTORY_DAYS, 180)}';

    protected $description = 'Delete scan station history (scans and closed sessions) older than the given number of days';

    /** Below SQLite's 999 bound parameters before 3.32 (still shipped by some hosts). */
    private const BATCH = 500;

    public function handle(): int
    {
        $option = $this->option('days');
        $days = (int) ($option ?? config('scanning.history_days', 180));

        if ($days < 1) {
            $this->error('--days must be 1 or more.');

            return self::FAILURE;
        }

        $cutoff = now()->subDays($days);

        // Scans first, outside open sessions (a scan with no session has
        // nothing to keep it).
        $scans = $this->deleteInBatches(
            Scan::query()
                ->where('created_at', '<', $cutoff)
                ->where(fn (Builder $query) => $query
                    ->whereNull('scan_session_id')
                    ->orWhereNotIn('scan_session_id', ScanSession::query()->select('id')->where('status', ScanSession::OPEN))),
        );

        $sessions = 0;
        ScanSession::query()
            ->where('status', '!=', ScanSession::OPEN)
            ->where('updated_at', '<', $cutoff)
            ->whereNotExists($this->unfinishedPick())
            ->select('id')
            ->chunkById(self::BATCH, function ($chunk) use (&$scans, &$sessions): void {
                $ids = $chunk->modelKeys();
                $scans += Scan::query()->whereIn('scan_session_id', $ids)->delete();
                ScanSessionLine::query()->whereIn('scan_session_id', $ids)->delete();
                $sessions += ScanSession::query()->whereKey($ids)->delete();
            });

        $this->info("Deleted {$scans} scans and {$sessions} sessions older than {$days} days.");

        return self::SUCCESS;
    }

    /**
     * Matches, per session row, a handed-off pick whose shipment (of the same
     * organization) is still live, while the station may still read it:
     * - the order is pending or processing and the shipment is not cancelled;
     * - or the order is shipped and the shipment has not left the warehouse
     *   (nor been cancelled). A shipped order whose shipment left, or a
     *   delivered or cancelled order, keeps nothing.
     *
     * @return Builder<Order>
     */
    private function unfinishedPick(): Builder
    {
        return Order::withoutGlobalScopes()
            ->whereColumn('orders.id', 'scan_sessions.reference_id')
            ->whereColumn('orders.organization_id', 'scan_sessions.organization_id')
            ->whereIn('orders.status', [OrderStatus::PENDING->value, OrderStatus::PROCESSING->value, OrderStatus::SHIPPED->value])
            ->whereNull('orders.deleted_at')
            ->where('scan_sessions.workflow', 'pick')
            ->where('scan_sessions.reference_type', 'order')
            ->whereNotNull('scan_sessions.shipment_id')
            ->whereExists(fn ($shipments) => $shipments
                ->selectRaw('1')
                ->from('shipments')
                ->whereColumn('shipments.id', 'scan_sessions.shipment_id')
                ->whereColumn('shipments.organization_id', 'scan_sessions.organization_id')
                ->where('shipments.status', '!=', ShipmentStatus::CANCELLED->value)
                ->where(fn ($live) => $live
                    ->where('orders.status', '!=', OrderStatus::SHIPPED->value)
                    ->orWhereNotIn('shipments.status', ShipmentStatus::leftValues())));
    }

    /**
     * Delete in batches of ids so a first run over a long history never holds
     * one long lock on the table.
     *
     * @param  Builder<Scan>  $query
     */
    private function deleteInBatches(Builder $query): int
    {
        $deleted = 0;

        do {
            $ids = (clone $query)->orderBy('id')->limit(self::BATCH)->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            $deleted += Scan::query()->whereKey($ids->all())->delete();
        } while ($ids->count() === self::BATCH);

        return $deleted;
    }
}
