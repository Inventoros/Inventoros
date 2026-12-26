<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Support;

use App\Domains\Sales\Contracts\OrderLineEditGuard;
use App\Domains\Sales\Models\Order;
use App\Domains\Scanning\Models\ScanSession;

/**
 * An open pick session records its units against the order's line rows and
 * hands them off by line id, so the lines must not be replaced under it.
 * Verify sessions do not block edits: they re-read the lines when they
 * complete.
 *
 * Opening a pick session locks the order row, as the edit does, so a session
 * cannot open between this check and the edit.
 */
final class OpenPickSessionGuard implements OrderLineEditGuard
{
    public function refusal(Order $order): ?string
    {
        $picking = ScanSession::withoutGlobalScopes()
            ->where('organization_id', $order->organization_id)
            ->where('workflow', 'pick')
            ->where('status', ScanSession::OPEN)
            ->where('reference_type', 'order')
            ->where('reference_id', $order->getKey())
            ->exists();

        return $picking
            ? __('This order is being picked at the scan station. Finish or cancel the pick first.')
            : null;
    }
}
