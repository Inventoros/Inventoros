<?php

declare(strict_types=1);

namespace App\Domains\Sales\Contracts;

use App\Domains\Sales\Models\Order;

/**
 * Asked by OrderService::replaceItems() before an order's lines change.
 *
 * Work outside Sales may hold on to an order's line rows while it is in
 * progress (the scan station's pick sessions do). Such a domain binds its
 * own implementation, so Sales does not depend on it. The default allows
 * every edit.
 *
 * Called inside the edit's transaction, after the order row is locked.
 */
interface OrderLineEditGuard
{
    /**
     * Why the order's lines may not change right now, ready to show the
     * user, or null when they may.
     */
    public function refusal(Order $order): ?string;
}
