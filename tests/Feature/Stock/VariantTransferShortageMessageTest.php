<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Models\Inventory\ProductVariant;
use App\Services\StockTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * A variant line that is short says how many of that variant there are, not
 * the parent product's total.
 */
class VariantTransferShortageMessageTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
    }

    public function test_a_short_variant_line_reports_the_variants_stock(): void
    {
        $this->productA->update(['has_variants' => true]);
        $variant = ProductVariant::create([
            'organization_id' => $this->organization->id, 'product_id' => $this->productA->id,
            'option_values' => ['Size' => 'M'], 'sku' => 'ALPHA-M', 'title' => 'Medium', 'stock' => 20, 'is_active' => true,
        ]);
        $transfer = app(StockTransferService::class)->create($this->organization->id, $this->admin, [
            'from_location_id' => $this->locationA->id, 'to_location_id' => $this->locationB->id,
            'items' => [['product_id' => $this->productA->id, 'product_variant_id' => $variant->id, 'quantity' => 25]],
        ]);

        $this->actingAs($this->admin)->post(route('stock-transfers.complete', $transfer))
            ->assertSessionHas('error', 'Insufficient stock for Alpha Widget (Medium): have 20, transfer requires 25.');

        $this->assertSame('pending', $transfer->fresh()->status);
        $this->assertSame(20, $variant->fresh()->stock);
    }
}
