<?php

declare(strict_types=1);

namespace App\Domains\Purchasing\Support;

use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\TokenAbilities;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Purchasing\Models\Supplier;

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
    /**
     * What anyone who can see the product or purchase order may see of its
     * supplier: enough to name it and price in its currency.
     */
    public const BASIC_FIELDS = ['id', 'name', 'code', 'currency'];

    public static function allows(?User $user): bool
    {
        return self::holds($user, Permission::VIEW_SUPPLIERS);
    }

    /**
     * Whether the user may see the supplier email a purchase order is sent
     * to: anyone who may see supplier details, and anyone who may send
     * purchase orders (edit_purchase_orders), whose send dialog starts from
     * that address. Same role AND token rule as allows().
     */
    public static function allowsPurchaseOrderEmail(?User $user): bool
    {
        return self::allows($user) || self::holds($user, Permission::EDIT_PURCHASE_ORDERS);
    }

    /**
     * Narrow raw Supplier models (one, a collection, or null) to the basic
     * fields plus $extra, unless the user may see supplier details.
     *
     * @param  Supplier|iterable<Supplier|null>|null  $suppliers
     * @param  array<int, string>  $extra
     */
    public static function narrow(?User $user, Supplier|iterable|null $suppliers, array $extra = []): void
    {
        if ($suppliers === null || self::allows($user)) {
            return;
        }

        foreach ($suppliers instanceof Supplier ? [$suppliers] : $suppliers as $supplier) {
            $supplier?->setVisible([...self::BASIC_FIELDS, ...$extra]);
        }
    }

    /**
     * Narrow purchase order suppliers: the basic fields, plus the email for
     * users who may send purchase orders when $withEmail is set.
     *
     * @param  Supplier|iterable<Supplier|null>|null  $suppliers
     */
    public static function narrowForPurchaseOrders(?User $user, Supplier|iterable|null $suppliers, bool $withEmail = false): void
    {
        self::narrow($user, $suppliers, $withEmail && self::allowsPurchaseOrderEmail($user) ? ['email'] : []);
    }

    /**
     * A purchase order's supplier for an API payload: what $full returns
     * when the user may see supplier details, otherwise the basic fields
     * and, for users who may send purchase orders, the email.
     *
     * @param  \Closure(): mixed  $full
     */
    public static function forPurchaseOrder(?User $user, ?Supplier $supplier, \Closure $full): mixed
    {
        if ($supplier === null) {
            return null;
        }

        if (self::allows($user)) {
            return $full();
        }

        return $supplier->only([...self::BASIC_FIELDS, ...(self::allowsPurchaseOrderEmail($user) ? ['email'] : [])]);
    }

    /**
     * Hide sent_to (normally the supplier's email) on raw PurchaseOrder
     * models (one, a collection, or null) unless the user may see the
     * purchase order email (see allowsPurchaseOrderEmail()).
     *
     * @param  PurchaseOrder|iterable<PurchaseOrder|null>|null  $purchaseOrders
     */
    public static function hideRecipientOnPurchaseOrders(?User $user, PurchaseOrder|iterable|null $purchaseOrders): void
    {
        if ($purchaseOrders === null || self::allowsPurchaseOrderEmail($user)) {
            return;
        }

        foreach ($purchaseOrders instanceof PurchaseOrder ? [$purchaseOrders] : $purchaseOrders as $purchaseOrder) {
            $purchaseOrder?->makeHidden('sent_to');
        }
    }

    private static function holds(?User $user, Permission $permission): bool
    {
        if (! $user instanceof User || ! $user->hasPermission($permission)) {
            return false;
        }

        return TokenAbilities::tokenAllows($user->currentAccessToken())($permission->value);
    }
}
