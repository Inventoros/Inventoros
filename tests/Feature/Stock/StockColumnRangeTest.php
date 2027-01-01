<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Exceptions\InsufficientStockException;
use App\Models\Inventory\ProductVariant;
use App\Models\Inventory\StockAdjustment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * Stock columns are 32-bit integers. Every surface applies stock through
 * StockAdjustment, which checks the total under its row lock, so an increase
 * past the range is refused as a stock rule (a 422 or form error) rather than
 * failing in the database on MySQL and PostgreSQL.
 */
class StockColumnRangeTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
    }

    public function test_a_product_increase_past_the_range_is_refused_under_the_lock(): void
    {
        $this->productB->update(['stock' => 2000000000]);

        try {
            StockAdjustment::adjust($this->productB->fresh(), 2000000000, 'manual', 'Found', actor: $this->admin);
            $this->fail('The increase must be refused.');
        } catch (InsufficientStockException) {
            // Refused.
        }

        $this->assertSame(2000000000, $this->productB->fresh()->stock);
        StockAdjustment::adjust($this->productB->fresh(), 147483647, 'manual', 'Found', actor: $this->admin);
        $this->assertSame(2147483647, $this->productB->fresh()->stock);
    }

    public function test_a_variant_increase_past_the_range_is_refused_under_the_lock(): void
    {
        $this->productA->update(['has_variants' => true]);
        $variant = ProductVariant::create([
            'organization_id' => $this->organization->id, 'product_id' => $this->productA->id,
            'option_values' => ['Size' => 'M'], 'sku' => 'ALPHA-M', 'title' => 'Medium', 'stock' => 2000000000, 'is_active' => true,
        ]);

        try {
            StockAdjustment::adjustVariant($variant, 2000000000, 'manual', 'Found', actor: $this->admin);
            $this->fail('The increase must be refused.');
        } catch (InsufficientStockException) {
            // Refused.
        }

        $this->assertSame(2000000000, $variant->fresh()->stock);
    }
}
