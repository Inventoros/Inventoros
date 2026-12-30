<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Support;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;

/**
 * Whether a variant keeps its stock in bins: it has one, or its product has a
 * location that core starts the first bin at. A blind receipt of such a
 * variant needs a location, so the station checks this when it books one and
 * the lookup reports it, so the screen asks for the location first.
 */
final class VariantBins
{
    public static function binned(Product $product, ProductVariant $variant): bool
    {
        return $product->location_id !== null
            || $variant->locationStocks()->withoutGlobalScopes()->exists();
    }
}
