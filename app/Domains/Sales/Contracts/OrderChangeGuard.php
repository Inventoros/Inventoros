<?php

declare(strict_types=1);

namespace App\Domains\Sales\Contracts;

use App\Domains\Sales\Models\Order;

/**
 * Asked by OrderService before an order's lines are replaced
 * (replaceItems()) or the order is deleted (restockForDeletion()).
 *
 * Work outside Sales may hold on to an order and its line rows while it is
 * in progress (the scan station's pick sessions do). Such a domain binds its
 * own implementation, so Sales does not depend on it. The default allows
 * every change.
 *
 * Called inside the change's transaction, after the order row is locked.
 */
interface OrderChangeGuard
{
    /**
     * Why the order's lines may not change right now, ready to show the
     * user, or null when they may.
     */
    public function lineEditRefusal(Order $order): ?string;

    /**
     * Why the order may not be deleted right now, ready to show the user,
     * or null when it may.
     */
    public function deletionRefusal(Order $order): ?string;
}
