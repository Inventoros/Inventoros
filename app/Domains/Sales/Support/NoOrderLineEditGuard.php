<?php

declare(strict_types=1);

namespace App\Domains\Sales\Support;

use App\Domains\Sales\Contracts\OrderLineEditGuard;
use App\Domains\Sales\Models\Order;

/**
 * The default OrderLineEditGuard: nothing outside Sales holds the lines.
 */
final class NoOrderLineEditGuard implements OrderLineEditGuard
{
    public function refusal(Order $order): ?string
    {
        return null;
    }
}
