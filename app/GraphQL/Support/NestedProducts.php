<?php

declare(strict_types=1);

namespace App\GraphQL\Support;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Support\ProductVisibility;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use WeakMap;

/**
 * Products reached through another GraphQL type (order, purchase order,
 * return, transfer and stock adjustment lines, Supplier.products).
 *
 * Without view_products on the user and the token (ProductVisibility), such
 * a product resolves as a summary: a copy that carries id, name and sku,
 * and every other Product field resolves to null (ProductType's privacy
 * checks isSummary()). Products a query or mutation returns directly are
 * gated by that operation's own permission and are left whole.
 */
final class NestedProducts
{
    /** @var WeakMap<Product, true>|null */
    private static ?WeakMap $summaries = null;

    public static function one(?Product $product): ?Product
    {
        if ($product === null || ProductVisibility::allows(auth()->user())) {
            return $product;
        }

        return self::summaryOf($product);
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return Collection<int, Product>
     */
    public static function many(Collection $products): Collection
    {
        if (ProductVisibility::allows(auth()->user())) {
            return $products;
        }

        return $products->map(fn (Product $product) => self::summaryOf($product));
    }

    public static function isSummary(mixed $product): bool
    {
        return $product instanceof Product && self::$summaries !== null && isset(self::$summaries[$product]);
    }

    private static function summaryOf(Product $product): Product
    {
        $summary = $product->newInstance([], true);
        $summary->setRawAttributes(Arr::only($product->getAttributes(), ProductVisibility::SUMMARY_FIELDS), true);

        self::$summaries ??= new WeakMap;
        self::$summaries[$summary] = true;

        return $summary;
    }
}
