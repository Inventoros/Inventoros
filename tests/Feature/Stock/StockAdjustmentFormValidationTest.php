<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Models\Inventory\StockAdjustment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * Out-of-range input on the stock adjustment form is a field error, not a
 * database error.
 */
class StockAdjustmentFormValidationTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
    }

    private function adjust(array $overrides): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('stock-adjustments.store'), array_merge([
            'product_id' => $this->productB->id, 'type' => 'manual', 'adjustment_quantity' => 1, 'reason' => 'Found on the floor',
        ], $overrides));
    }

    public function test_a_quantity_beyond_the_column_range_is_a_field_error(): void
    {
        $this->adjust(['adjustment_quantity' => 2147483648])->assertSessionHasErrors('adjustment_quantity');
        $this->adjust(['adjustment_quantity' => -2147483649])->assertSessionHasErrors('adjustment_quantity');

        $this->assertSame(50, $this->productB->fresh()->stock);
        $this->assertSame(0, StockAdjustment::where('product_id', $this->productB->id)->count());
    }

    public function test_notes_are_bounded(): void
    {
        $this->adjust(['notes' => str_repeat('n', 2001)])->assertSessionHasErrors('notes');
        $this->adjust(['notes' => str_repeat('n', 2000)])->assertSessionHasNoErrors();

        $this->assertSame(51, $this->productB->fresh()->stock);
    }

    public function test_an_adjustment_that_would_take_stock_past_the_column_range_is_a_field_error(): void
    {
        $this->productB->update(['stock' => 2000000000]);

        $this->adjust(['adjustment_quantity' => 2000000000])->assertSessionHasErrors('adjustment_quantity');
        $this->assertSame(2000000000, $this->productB->fresh()->stock);

        $this->adjust(['adjustment_quantity' => 147483647])->assertSessionHasNoErrors();
        $this->assertSame(2147483647, $this->productB->fresh()->stock);
    }
}
