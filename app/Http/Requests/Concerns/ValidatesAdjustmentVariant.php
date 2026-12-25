<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Support\VariantLineValidator;
use App\Domains\Stock\Models\StockAdjustment;
use Illuminate\Validation\Validator;

/**
 * The variant on a manual stock adjustment (web and REST), by the same rule
 * the domain applies (StockAdjustment::assertProductLevelAdjustable()):
 *
 *  - a chosen variant must belong to the product;
 *  - a product that keeps its stock on its variants (has_variants and at
 *    least one variant that is not deleted) needs one. A product with
 *    has_variants but no variant yet is adjusted on its own stock.
 */
trait ValidatesAdjustmentVariant
{
    protected function validateAdjustmentVariant(Validator $validator): void
    {
        $organizationId = (int) $this->user()->organization_id;

        $errors = VariantLineValidator::errors(
            [$this->only(['product_id', 'product_variant_id'])],
            $organizationId,
            requireVariant: false,
        );

        if (isset($errors[0])) {
            $validator->errors()->add('product_variant_id', $errors[0]);

            return;
        }

        if ($this->filled('product_variant_id') || ! is_numeric($this->input('product_id'))) {
            return;
        }

        $product = Product::where('organization_id', $organizationId)->find((int) $this->input('product_id'));

        if ($product?->stocksOnVariants()) {
            $validator->errors()->add('product_variant_id', __(StockAdjustment::VARIANT_REQUIRED_MESSAGE));
        }
    }
}
