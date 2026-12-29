<?php

declare(strict_types=1);

namespace App\Domains\Purchasing\Support;

use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\TokenAbilities;

/**
 * Whether the acting user may see a supplier's details (contact person,
 * email, phone, address, website, payment terms, notes, rating, metadata)
 * where a supplier is embedded in something else: a product, a purchase
 * order.
 *
 * Same gate as a `view_suppliers` route: the user must hold the permission
 * AND the acting token's declared abilities must allow it, so a token scoped
 * to `view_products` or `view_purchase_orders` does not reveal supplier
 * details even when its owner could see them in the browser. Session
 * requests (no personal access token) are governed by the user's
 * permissions alone.
 */
final class SupplierVisibility
{
    public static function allows(?User $user): bool
    {
        if (! $user instanceof User || ! $user->hasPermission(Permission::VIEW_SUPPLIERS)) {
            return false;
        }

        return TokenAbilities::tokenAllows($user->currentAccessToken())(Permission::VIEW_SUPPLIERS->value);
    }
}
