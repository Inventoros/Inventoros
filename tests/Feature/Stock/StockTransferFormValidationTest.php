<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\StockTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * The stock transfer form reports another organization's (or a deleted)
 * location or product, and an out-of-range quantity, as field errors.
 */
class StockTransferFormValidationTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
    }

    private function payload(array $overrides = [], array $item = []): array
    {
        return array_merge([
            'from_location_id' => $this->locationA->id,
            'to_location_id' => $this->locationB->id,
            'items' => [array_merge(['product_id' => $this->productA->id, 'quantity' => 5], $item)],
        ], $overrides);
    }

    public function test_locations_and_products_of_another_organization_are_field_errors(): void
    {
        $other = Organization::create(['name' => 'Other', 'email' => 'other@org.test', 'currency' => 'USD', 'timezone' => 'UTC']);
        $theirLocation = ProductLocation::create(['organization_id' => $other->id, 'name' => 'Theirs', 'code' => 'T-1', 'is_active' => true]);
        $theirProduct = Product::create(['organization_id' => $other->id, 'sku' => 'THEIRS', 'name' => 'Theirs', 'price' => 1, 'currency' => 'USD', 'stock' => 5, 'is_active' => true]);

        $this->actingAs($this->admin)->post(route('stock-transfers.store'), $this->payload(['to_location_id' => $theirLocation->id]))
            ->assertSessionHasErrors('to_location_id');
        $this->actingAs($this->admin)->post(route('stock-transfers.store'), $this->payload(['from_location_id' => $theirLocation->id]))
            ->assertSessionHasErrors('from_location_id');
        $this->actingAs($this->admin)->post(route('stock-transfers.store'), $this->payload([], ['product_id' => $theirProduct->id]))
            ->assertSessionHasErrors('items.0.product_id');

        $this->assertSame(0, StockTransfer::count());
    }

    public function test_a_deleted_location_is_a_field_error(): void
    {
        $retired = ProductLocation::create(['organization_id' => $this->organization->id, 'warehouse_id' => $this->warehouseB->id, 'name' => 'Old', 'code' => 'OLD', 'is_active' => true]);
        $retired->delete();

        $this->actingAs($this->admin)->post(route('stock-transfers.store'), $this->payload(['to_location_id' => $retired->id]))
            ->assertSessionHasErrors('to_location_id');

        $this->assertSame(0, StockTransfer::count());
    }

    public function test_a_quantity_beyond_the_column_range_is_a_field_error(): void
    {
        $this->actingAs($this->admin)->post(route('stock-transfers.store'), $this->payload([], ['quantity' => 2147483648]))
            ->assertSessionHasErrors('items.0.quantity');

        $this->assertSame(0, StockTransfer::count());
    }
}
