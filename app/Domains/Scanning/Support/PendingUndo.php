<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Support;

use App\Domains\Scanning\Models\Scan;
use App\Domains\Stock\Models\StockAdjustmentRequest;
use App\Domains\Stock\Models\StockTransfer;

/**
 * An undo whose reversal was held for approval. The original scan keeps a
 * link to the held request in undo_data['pending'] and is neither undone nor
 * undoable until the request is decided. Core has no hook for the decision,
 * so the state is read from the request whenever it is needed:
 *
 *   applied  the adjustment request was approved (the adjustment is booked),
 *            or the reverse transfer was completed (approving a station
 *            transfer completes it)
 *   failed   the adjustment request was rejected or cancelled, or the
 *            transfer was cancelled (a rejected transfer is cancelled)
 *   pending  anything else, including a transfer approved but not completed
 *            (one approved before approval completed station transfers)
 *
 * A request that no longer exists booked nothing, so it counts as failed.
 */
final class PendingUndo
{
    public const PENDING = 'pending';

    public const APPLIED = 'applied';

    public const FAILED = 'failed';

    public const ADJUSTMENT_REQUEST = 'stock_adjustment_request';

    public const TRANSFER = 'stock_transfer';

    /**
     * The pending reversal a scan points at, if any.
     *
     * @return array{scan_id: int, type: string, id: int}|null
     */
    public static function of(Scan $scan): ?array
    {
        $pending = is_array($scan->undo_data) ? ($scan->undo_data['pending'] ?? null) : null;

        if (! is_array($pending) || ! isset($pending['type'], $pending['id'])) {
            return null;
        }

        return [
            'scan_id' => (int) ($pending['scan_id'] ?? 0),
            'type' => (string) $pending['type'],
            'id' => (int) $pending['id'],
        ];
    }

    /**
     * The link to record on the original for a held undo scan.
     *
     * @return array{scan_id: int, type: string, id: int}
     */
    public static function link(Scan $undo): array
    {
        return [
            'scan_id' => (int) $undo->id,
            'type' => (string) $undo->effect_type,
            'id' => (int) $undo->effect_id,
        ];
    }

    /**
     * The state of one scan's pending reversal, or null when it has none.
     */
    public static function state(Scan $scan): ?string
    {
        return self::states([$scan])[$scan->id] ?? null;
    }

    /**
     * The state of each scan's pending reversal, keyed by scan id. Scans
     * without one are left out. Reads only, one query per request type.
     *
     * @param  iterable<Scan>  $scans
     * @return array<int, string>
     */
    public static function states(iterable $scans): array
    {
        $links = [];
        $ids = [self::ADJUSTMENT_REQUEST => [], self::TRANSFER => []];
        $organizations = [];

        foreach ($scans as $scan) {
            $pending = self::of($scan);
            if ($pending === null) {
                continue;
            }

            $links[$scan->id] = $pending;
            $organizations[$scan->organization_id] = true;
            if (array_key_exists($pending['type'], $ids)) {
                $ids[$pending['type']][] = $pending['id'];
            }
        }

        if ($links === []) {
            return [];
        }

        $organizationIds = array_keys($organizations);

        $requests = $ids[self::ADJUSTMENT_REQUEST] === [] ? [] : StockAdjustmentRequest::withoutGlobalScopes()
            ->whereIn('organization_id', $organizationIds)
            ->whereIn('id', array_unique($ids[self::ADJUSTMENT_REQUEST]))
            ->pluck('status', 'id')
            ->all();

        $transfers = $ids[self::TRANSFER] === [] ? [] : StockTransfer::withoutGlobalScopes()
            ->whereIn('organization_id', $organizationIds)
            ->whereIn('id', array_unique($ids[self::TRANSFER]))
            ->get(['id', 'status', 'approval_status'])
            ->keyBy('id')
            ->all();

        $states = [];
        foreach ($links as $scanId => $pending) {
            $states[$scanId] = match ($pending['type']) {
                self::ADJUSTMENT_REQUEST => self::requestState($requests[$pending['id']] ?? null),
                self::TRANSFER => self::transferState($transfers[$pending['id']] ?? null),
                default => self::PENDING,
            };
        }

        return $states;
    }

    private static function requestState(mixed $status): string
    {
        $status = $status instanceof \BackedEnum ? $status->value : $status;

        return match ($status) {
            null, StockAdjustmentRequest::STATUS_REJECTED, 'cancelled' => self::FAILED,
            StockAdjustmentRequest::STATUS_APPROVED => self::APPLIED,
            default => self::PENDING,
        };
    }

    private static function transferState(?StockTransfer $transfer): string
    {
        return match (true) {
            $transfer === null => self::FAILED,
            $transfer->status === 'completed' => self::APPLIED,
            $transfer->status === 'cancelled', $transfer->approval_status === StockTransfer::APPROVAL_REJECTED => self::FAILED,
            default => self::PENDING,
        };
    }
}
