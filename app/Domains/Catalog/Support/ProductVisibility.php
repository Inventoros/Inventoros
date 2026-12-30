<?php

declare(strict_types=1);

namespace App\Domains\Catalog\Support;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\TokenAbilities;
use Illuminate\Database\Eloquent\Model;

/**
 * Whether the acting user may see a full product record (prices, cost,
 * margin, stock, notes, supplier costs) where a product is embedded in
 * something else: an order, purchase order, return, transfer, stock audit
 * or stock adjustment line, or a supplier.
 *
 * Same gate as a `view_products` route: the user must hold the permission
 * AND the acting token's declared abilities must allow it, so a token scoped
 * to `view_orders` or `view_suppliers` does not reveal product costs even
 * when its owner could see them in the browser. Session requests are
 * governed by the user's permissions alone. Without it, the product is
 * named: id, name and sku.
 */
final class ProductVisibility
{
    /** What anyone who can see the parent record may see of its product. */
    public const SUMMARY_FIELDS = ['id', 'name', 'sku'];

    /** What anyone who can see the parent record may see of its variant. */
    public const VARIANT_SUMMARY_FIELDS = ['id', 'title', 'sku'];

    public static function allows(?User $user): bool
    {
        if (! $user instanceof User || ! $user->hasPermission(Permission::VIEW_PRODUCTS)) {
            return false;
        }

        return TokenAbilities::tokenAllows($user->currentAccessToken())(Permission::VIEW_PRODUCTS->value);
    }

    /**
     * A nested product for an API payload: what $full returns when the user
     * may see products, otherwise id, name and sku.
     *
     * @param  \Closure(): mixed  $full
     */
    public static function forPayload(?User $user, ?Product $product, \Closure $full): mixed
    {
        if ($product === null) {
            return null;
        }

        return self::allows($user) ? $full() : $product->only(self::SUMMARY_FIELDS);
    }

    /**
     * A nested variant for an API payload: the variant when the user may see
     * products, otherwise id, title and sku.
     *
     * @return ProductVariant|array<string, mixed>|null
     */
    public static function variantForPayload(?User $user, ?ProductVariant $variant): ProductVariant|array|null
    {
        if ($variant === null || self::allows($user)) {
            return $variant;
        }

        return $variant->only(self::VARIANT_SUMMARY_FIELDS);
    }

    /**
     * Narrow loaded Product and ProductVariant models for a page payload:
     * without view_products they serialize as id, name and sku (a variant as
     * id, title and sku). $keep adds what the page shows of the link itself,
     * such as a supplier's `pivot`. Anything else (nulls, other models) is
     * left alone.
     *
     * @param  iterable<mixed>|Model|null  $models
     * @param  array<int, string>  $keep
     */
    public static function narrowModels(?User $user, iterable|Model|null $models, array $keep = []): void
    {
        if ($models === null || self::allows($user)) {
            return;
        }

        foreach ($models instanceof Model ? [$models] : $models as $model) {
            if ($model instanceof Product) {
                $model->setVisible([...self::SUMMARY_FIELDS, ...$keep]);
            } elseif ($model instanceof ProductVariant) {
                $model->setVisible([...self::VARIANT_SUMMARY_FIELDS, ...$keep]);
            }
        }
    }
}
