<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductVariant;
use App\Models\Inventory\VariantLocationStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * Units of a product sold by variant sit in variant bins. The warehouse page
 * counts them in its on-hand, utilisation and product count.
 */
class WarehouseVariantOnHandTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
    }

    public function test_the_warehouse_page_counts_variant_stock(): void
    {
        $shirt = Product::create([
            'organization_id' => $this->organization->id, 'sku' => 'SHIRT', 'name' => 'Shirt', 'price' => 10, 'currency' => 'USD',
            'stock' => 0, 'is_active' => true, 'has_variants' => true, 'location_id' => $this->locationB->id,
        ]);
        foreach (['S' => 10, 'M' => 20] as $size => $quantity) {
            $variant = ProductVariant::create([
                'organization_id' => $this->organization->id, 'product_id' => $shirt->id, 'sku' => "SHIRT-{$size}",
                'title' => $size, 'option_values' => ['Size' => $size], 'stock' => $quantity, 'is_active' => true,
            ]);
            VariantLocationStock::updateOrCreate(
                ['product_variant_id' => $variant->id, 'location_id' => $this->locationB->id],
                ['organization_id' => $this->organization->id, 'quantity' => $quantity],
            );
        }
        $this->warehouseB->update(['capacity' => 240]);
        $this->locationB->update(['capacity' => 200]);

        // Plain bins: productA 40 and productB 50 at B. Variant bins: 30.
        $this->actingAs($this->admin)->get(route('warehouses.show', $this->warehouseB))
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.on_hand', 120)
                ->where('stats.products_count', 3)
                ->where('stats.utilisation', 50)
                ->where('locations.0.on_hand', 120)
                ->where('locations.0.utilisation', 60));
    }
}
