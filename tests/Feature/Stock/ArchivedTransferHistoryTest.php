<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\ProductVariant;
use App\Services\StockTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * A finished transfer still names what moved and where, after the product,
 * the variant or a location was archived.
 */
class ArchivedTransferHistoryTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
    }

    public function test_a_completed_transfer_names_an_archived_product_variant_and_location(): void
    {
        $shelf = ProductLocation::create(['organization_id' => $this->organization->id, 'warehouse_id' => $this->warehouseB->id, 'name' => 'Overflow shelf', 'code' => 'B-9', 'is_active' => true]);
        $variant = ProductVariant::create(['organization_id' => $this->organization->id, 'product_id' => $this->productB->id, 'sku' => 'BRAVO-1-RED', 'title' => 'Red', 'option_values' => ['Colour' => 'Red']]);
        $service = app(StockTransferService::class);
        $transfer = $service->create($this->organization->id, $this->admin, [
            'from_location_id' => $this->locationB->id, 'to_location_id' => $shelf->id,
            'items' => [['product_id' => $this->productB->id, 'quantity' => 50]],
        ]);
        $service->complete($transfer, $this->admin);
        // Line history of a variant that has since been retired.
        $transfer->items()->first()->update(['product_variant_id' => $variant->id]);

        $variant->delete();
        $this->productB->delete();
        ProductLocationStock::where('location_id', $shelf->id)->delete();
        $shelf->delete();

        $this->actingAs($this->admin)->get(route('stock-transfers.show', $transfer))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('transfer.to_location.name', 'Overflow shelf')
                ->where('transfer.items.0.product.name', 'Bravo Widget')
                ->where('transfer.items.0.variant.title', 'Red'));

        $this->actingAs($this->admin)->get(route('stock-transfers.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('transfers.data.0.to_location.name', 'Overflow shelf'));
    }
}
