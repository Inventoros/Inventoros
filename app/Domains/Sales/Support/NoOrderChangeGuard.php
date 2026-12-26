<?php

declare(strict_types=1);

namespace App\Domains\Sales\Support;

use App\Domains\Sales\Contracts\OrderChangeGuard;
use App\Domains\Sales\Models\Order;

/**
 * The default OrderChangeGuard: nothing outside Sales holds the order.
 */
final class NoOrderChangeGuard implements OrderChangeGuard
{
    public function lineEditRefusal(Order $order): ?string
    {
        return null;
    }

    public function deletionRefusal(Order $order): ?string
    {
        return null;
    }
}
