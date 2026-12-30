<?php

declare(strict_types=1);

namespace App\Domains\Sales\Support;

use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\TokenAbilities;
use App\Domains\Sales\Models\Order;

/**
 * Whether the acting user may see a customer record's details (its email,
 * its portal contacts) where they surface through an order.
 *
 * Same gate as a `view_customers` route: the user must hold the permission
 * AND the acting token's declared abilities must allow it. Session requests
 * are governed by the user's permissions alone. The order's own customer
 * name, email and address are order data and are not covered here.
 */
final class CustomerVisibility
{
    public static function allows(?User $user): bool
    {
        if (! $user instanceof User || ! $user->hasPermission(Permission::VIEW_CUSTOMERS)) {
            return false;
        }

        return TokenAbilities::tokenAllows($user->currentAccessToken())(Permission::VIEW_CUSTOMERS->value);
    }

    /**
     * Whether the user may see the address an order's invoice was last
     * emailed to. With no email on the order (and no recipient typed), the
     * invoice goes to the customer record's address, which needs
     * view_customers; the order's own email, or no address at all, does not.
     */
    public static function allowsInvoiceRecipient(?User $user, Order $order): bool
    {
        $sentTo = trim((string) $order->invoice_sent_to);

        return $sentTo === ''
            || strcasecmp($sentTo, trim((string) $order->customer_email)) === 0
            || self::allows($user);
    }
}
