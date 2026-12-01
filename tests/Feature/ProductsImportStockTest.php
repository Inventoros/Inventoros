<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Imports\ProductsImport;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\ProductVariant;
use App\Models\Inventory\StockAdjustment;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\StockReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * The stock column of a product import: a recount like any other for a plain
 * product, and never a parent's stock for a product stocked by variant.
 */
final class ProductsImportStockTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    private ProductLocation $location;

    protected function setUp(): void
    {
        parent::setUp();
        SystemSetting::set('installed', true, 'boolean');
        $this->organization = Organization::factory()->create();
        $this->admin = User::factory()->admin()->forOrganization($this->organization->id)->create();
        $this->location = ProductLocation::factory()->create(['organization_id' => $this->organization->id]);
        $this->actingAs($this->admin);
    }

    public function test_a_recount_below_reserved_stock_takes_the_bins_down_with_the_total(): void
    {
        $product = $this->product(['stock' => 10]);
        ProductLocationStock::updateOrCreate(
            ['organization_id' => $this->organization->id, 'product_id' => $product->id, 'location_id' => $this->location->id],
            ['quantity' => 10],
        );
        app(StockReservationService::class)->reserve($product, null, 5, 'booking', 'Z', $this->location->id);

        $stats = $this->import($product, 2);

        $this->assertSame([], $stats['errors']);
        $this->assertSame(2, (int) $product->fresh()->stock);
        $this->assertSame(2, (int) ProductLocationStock::where('product_id', $product->id)->sum('quantity'));
    }

    public function test_a_product_stocked_by_variant_keeps_its_stock(): void
    {
        $product = $this->product(['stock' => 0, 'has_variants' => true, 'price' => 5]);
        $variant = ProductVariant::create([
            'organization_id' => $this->organization->id, 'product_id' => $product->id, 'sku' => 'V1', 'title' => 'S',
            'option_values' => ['Size' => 'S'], 'stock' => 4, 'is_active' => true,
        ]);

        $stats = $this->import($product, 25, price: 9);

        $this->assertSame(0, (int) $product->fresh()->stock);
        $this->assertSame(4, (int) $variant->fresh()->stock);
        $this->assertSame(0, StockAdjustment::where('product_id', $product->id)->where('type', 'recount')->count());
        // The row's other columns are still imported, and the user is told.
        $this->assertEquals(9, $product->fresh()->price);
        $this->assertSame(1, $stats['updated']);
        $this->assertStringContainsString('variant', $stats['warnings'][0]['warnings'][0]);
    }

    public function test_re_importing_an_unchanged_export_of_a_variant_product_gives_no_warning(): void
    {
        $product = $this->product(['stock' => 0, 'has_variants' => true]);
        ProductVariant::create([
            'organization_id' => $this->organization->id, 'product_id' => $product->id, 'sku' => 'V1', 'title' => 'S',
            'option_values' => ['Size' => 'S'], 'stock' => 4, 'is_active' => true,
        ]);

        $this->assertSame([], $this->import($product, 0)['warnings']);
    }

    private function product(array $attributes): Product
    {
        return Product::factory()->create($attributes + [
            'organization_id' => $this->organization->id, 'location_id' => $this->location->id,
            'type' => 'standard', 'tracking_type' => 'none', 'has_variants' => false, 'is_active' => true,
        ]);
    }

    /**
     * @return array<string, mixed> the import's stats
     */
    private function import(Product $product, int $stock, float $price = 1): array
    {
        $import = new ProductsImport($this->organization->id, $this->admin);
        $import->collection(new Collection([
            collect(['sku' => $product->sku, 'name' => $product->name, 'price' => $price, 'stock' => $stock]),
        ]));

        return $import->getStats();
    }
}
