<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Support;

use App\Domains\Sales\Contracts\OrderChangeGuard;
use App\Domains\Sales\Models\Order;
use App\Domains\Scanning\Models\ScanSession;

/**
 * An open pick session records its units against the order's line rows and
 * hands them off by line id, so the lines must not be replaced, nor the
 * order deleted, under it. Verify sessions block neither: they re-read the
 * document when they complete.
 *
 * Opening a pick session locks the order row, as edits and deletes do, so a
 * session cannot open between this check and the change.
 */
final class OpenPickSessionGuard implements OrderChangeGuard
{
    public function lineEditRefusal(Order $order): ?string
    {
        return $this->picking($order)
            ? __('This order is being picked at the scan station. Finish or cancel the pick first.')
            : null;
    }

    public function deletionRefusal(Order $order): ?string
    {
        return $this->picking($order)
            ? __('This order is being picked at the scan station. Finish or cancel the pick before deleting it.')
            : null;
    }

    private function picking(Order $order): bool
    {
        return ScanSession::withoutGlobalScopes()
            ->where('organization_id', $order->organization_id)
            ->where('workflow', 'pick')
            ->where('status', ScanSession::OPEN)
            ->where('reference_type', 'order')
            ->where('reference_id', $order->getKey())
            ->exists();
    }
}
