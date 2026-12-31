<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A variant with no price of its own sells at the product's price
 * (ProductVariant::effective_price), so the price range of a product sold by
 * variant must count it at that price instead of leaving it out.
 */
final class ProductPriceRangeTest extends TestCase
{
    use RefreshDatabase;

    private Product $tee;

    protected function setUp(): void
    {
        parent::setUp();

        $organization = Organization::create([
            'name' => 'Acme', 'email' => 'acme@example.com', 'currency' => 'USD', 'timezone' => 'UTC',
        ]);

        $this->tee = Product::create([
            'organization_id' => $organization->id,
            'sku' => 'TEE',
            'name' => 'Tee',
            'price' => 5,
            'currency' => 'USD',
            'stock' => 0,
            'min_stock' => 0,
            'has_variants' => true,
        ]);
    }

    private function variant(string $size, ?string $price): void
    {
        ProductVariant::create([
            'product_id' => $this->tee->id,
            'organization_id' => $this->tee->organization_id,
            'sku' => 'TEE-'.$size,
            'option_values' => ['Size' => $size],
            'price' => $price,
            'stock' => 0,
        ]);
    }

    public function test_a_variant_without_its_own_price_counts_at_the_product_price(): void
    {
        $this->variant('S', null);
        $this->variant('XL', '20.00');

        $this->assertSame(['min' => '5.00', 'max' => '20.00'], $this->tee->fresh()->price_range);
    }

    public function test_variant_prices_compare_as_numbers(): void
    {
        $this->variant('S', '9.50');
        $this->variant('M', '10.00');
        $this->variant('L', '100.00');

        $this->assertSame(['min' => '9.50', 'max' => '100.00'], $this->tee->fresh()->price_range);
    }
}
