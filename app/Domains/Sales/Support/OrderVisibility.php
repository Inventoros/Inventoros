<?php

declare(strict_types=1);

namespace App\Domains\Sales\Support;

use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\TokenAbilities;

/**
 * Whether the acting user may see a sales order embedded in another record
 * (a return's order).
 *
 * Same gate as a `view_orders` route: the user must hold the permission AND
 * the acting token's declared abilities must allow it, so a token scoped to
 * `manage_returns` does not reveal the order even when its owner could see
 * it in the browser. Session requests are governed by the user's
 * permissions alone.
 */
final class OrderVisibility
{
    public static function allows(?User $user): bool
    {
        if (! $user instanceof User || ! $user->hasPermission(Permission::VIEW_ORDERS)) {
            return false;
        }

        return TokenAbilities::tokenAllows($user->currentAccessToken())(Permission::VIEW_ORDERS->value);
    }
}
