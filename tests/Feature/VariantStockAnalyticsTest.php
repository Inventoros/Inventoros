<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductVariant;
use App\Models\User;
use App\Services\Reports\InventoryAnalyticsService;
use App\Services\Reports\ReportPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * A product sold by variant keeps its units, bins and movements on its
 * variants; valuation by location and turnover count them there, as the
 * valuation totals do.
 */
class VariantStockAnalyticsTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private User $admin;

    private InventoryAnalyticsService $service;

    private Product $shirt;

    private ProductVariant $small;

    private ProductVariant $large;

    protected function setUp(): void
    {
        parent::setUp();

        $this->markInstalled();
        $this->org = $this->makeOrganization();
        $this->admin = $this->makeAdmin($this->org);
        $this->service = app(InventoryAnalyticsService::class);

        // Left over from before it was sold by variant; not its stock.
        $this->shirt = $this->makeProduct($this->org, [
            'sku' => 'SHIRT', 'price' => 10, 'purchase_price' => 5, 'stock' => 99, 'has_variants' => true,
        ]);
        $this->small = $this->variant('S', 40, null, null);
        $this->large = $this->variant('L', 10, 20, 8);
        // Not for sale, so not counted.
        $this->variant('XL', 70, null, null, false);
        $this->variant('GONE', 70, null, null)->delete();
    }

    private function variant(string $size, int $stock, ?float $price, ?float $cost, bool $active = true): ProductVariant
    {
        return ProductVariant::create([
            'organization_id' => $this->org->id, 'product_id' => $this->shirt->id, 'sku' => "SHIRT-{$size}", 'title' => $size,
            'option_values' => ['Size' => $size], 'stock' => $stock, 'price' => $price, 'purchase_price' => $cost, 'is_active' => $active,
        ]);
    }

    private function bin(ProductVariant $variant, int $locationId, int $quantity): void
    {
        DB::table('variant_location_stocks')->insert([
            'organization_id' => $this->org->id, 'product_variant_id' => $variant->id, 'location_id' => $locationId,
            'quantity' => $quantity, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function adjust(?ProductVariant $variant, int $quantity, string $at): void
    {
        DB::table('stock_adjustments')->insert([
            'organization_id' => $this->org->id, 'product_id' => $this->shirt->id, 'product_variant_id' => $variant?->id,
            'user_id' => $this->admin->id, 'type' => $quantity < 0 ? 'decrease' : 'increase',
            'quantity_before' => 0, 'quantity_after' => 0, 'adjustment_quantity' => $quantity, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    public function test_valuation_by_location_counts_variant_bins_and_unallocated_units(): void
    {
        $shelf = $this->makeLocation($this->org, 'Shelf');
        DB::table('variant_location_stocks')->delete();
        $this->bin($this->small, $shelf->id, 30);
        $this->bin($this->large, $shelf->id, 10);
        DB::table('product_location_stocks')->delete();
        DB::table('product_location_stocks')->insert([
            'organization_id' => $this->org->id, 'product_id' => $this->shirt->id, 'location_id' => $shelf->id,
            'quantity' => 99, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $rows = collect($this->service->valuationByLocation($this->org->id));

        $row = $rows->firstWhere('location', 'Shelf');
        $this->assertSame(1, $row['products']);
        $this->assertSame(40, $row['quantity']);
        // 30 x the product's 5 and 10 x the large one's own 8.
        $this->assertSame(230.0, $row['cost_value']);
        $this->assertSame(500.0, $row['retail_value']);

        $unallocated = $rows->firstWhere('location_id', null);
        $this->assertSame(1, $unallocated['products']);
        $this->assertSame(10, $unallocated['quantity']);
        $this->assertSame(50.0, $unallocated['cost_value']);
        $this->assertSame(100.0, $unallocated['retail_value']);
    }

    public function test_locations_add_up_to_the_valuation_total(): void
    {
        $this->withoutVite();
        $this->makeProduct($this->org, ['sku' => 'PLAIN', 'stock' => 7, 'price' => 3, 'purchase_price' => 2]);

        $this->actingAs($this->admin)->get(route('reports.inventory-valuation'))->assertInertia(fn (Assert $page) => $page
            ->where('summary.total_quantity', 57)
            ->where('byLocation', fn ($rows) => collect($rows)->sum('quantity') === 57)
            ->where('byLocation', fn ($rows) => (float) collect($rows)->sum('cost_value') === 294.0));
    }

    public function test_turnover_counts_variant_stock_and_movements(): void
    {
        $period = ReportPeriod::fromDates('2026-06-01', '2026-06-10');
        // Small: 40 now, 10 sold after the period, 20 sold inside it.
        $this->adjust($this->small, -10, '2026-06-20 10:00:00');
        $this->adjust($this->small, -20, '2026-06-05 10:00:00');
        // Against the product's own unused stock: not a movement of its goods.
        $this->adjust(null, -50, '2026-06-05 10:00:00');

        $row = collect($this->service->inventoryTurnover($this->org->id, $period)['products'])->firstWhere('sku', 'SHIRT');

        // Small closes at 50 and opened at 70; large stayed at 10.
        $this->assertSame(80.0, $row['opening_units']);
        $this->assertSame(60.0, $row['closing_units']);
        // 60 x 5 + 10 x 8.
        $this->assertSame(380.0, $row['average_value']);
    }

    public function test_turnover_lists_an_unsold_variant_product_with_stock(): void
    {
        DB::table('products')->where('id', $this->shirt->id)->update(['stock' => 0]);
        $period = ReportPeriod::fromDates('2026-06-01', '2026-06-10');

        $skus = array_column($this->service->inventoryTurnover($this->org->id, $period)['products'], 'sku');

        $this->assertContains('SHIRT', $skus);
    }

    public function test_a_product_flagged_for_variants_without_any_counts_its_own_stock(): void
    {
        $this->makeProduct($this->org, ['sku' => 'NEW', 'price' => 10, 'purchase_price' => 5, 'stock' => 4, 'has_variants' => true]);
        $period = ReportPeriod::fromDates('2026-06-01', '2026-06-10');

        $row = collect($this->service->inventoryTurnover($this->org->id, $period)['products'])->firstWhere('sku', 'NEW');
        $this->assertSame(4.0, $row['closing_units']);

        $unallocated = collect($this->service->valuationByLocation($this->org->id))->firstWhere('location_id', null);
        $this->assertSame(54, $unallocated['quantity']);
    }
}
