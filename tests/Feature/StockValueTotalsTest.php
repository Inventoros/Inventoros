<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Inventory\ProductCategory;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Pins the exact stock value totals on the dashboard, the inventory
 * valuation report and the category performance report over one catalogue:
 * simple products in three currencies, a product sold by variant (variants
 * at their own price, at the product's price, inactive and deleted), a
 * product flagged as sold by variant with no variants yet, stock spread over
 * two locations, and products that must not count (inactive, deleted,
 * another organization's).
 *
 * Totals:
 *   HAMMER   CAD Tools   5 x 10 = 50 / cost 5 x 4 = 20   min 0
 *   DRILL    USD Tools   2 x 20 = 40 / cost 0 (none)     min 5 (low)
 *   SHIRT    CAD Parts   S 3 x 12 + M 2 x 15 = 66 / 3 x 5 + 2 x 6 = 27, min 10 (low)
 *   FLAGGED  CAD none    4 x 7  = 28 / 4 x 3 = 12        min 0
 *   LOOSE    EUR none    6 x 5  = 30 / 6 x 1 = 6         min 0
 */
class StockValueTotalsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');
        $this->org = Organization::create(['name' => 'Maple', 'email' => 'maple@org.com', 'currency' => 'CAD', 'timezone' => 'UTC']);
        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@maple.test', 'password' => bcrypt('x'),
            'organization_id' => $this->org->id, 'role' => 'admin',
        ]);
        $other = Organization::create(['name' => 'Other', 'email' => 'other@org.com', 'currency' => 'CAD', 'timezone' => 'UTC']);

        $tools = ProductCategory::create(['organization_id' => $this->org->id, 'name' => 'Tools', 'slug' => 'tools']);
        $parts = ProductCategory::create(['organization_id' => $this->org->id, 'name' => 'Parts', 'slug' => 'parts']);
        $front = $this->location('Front');
        $back = $this->location('Back');

        $hammer = $this->product('HAMMER', 'CAD', 10, 4, 5, $tools->id, ['location_id' => $front]);
        $this->locationStock($hammer, $front, 3);
        $this->locationStock($hammer, $back, 2);

        $drill = $this->product('DRILL', 'USD', 20, null, 2, $tools->id, ['min_stock' => 5, 'location_id' => $back]);
        $this->locationStock($drill, $back, 2);

        // products.stock is not kept for a product sold by variant: the 99
        // must never count.
        $shirt = $this->product('SHIRT', 'CAD', 15, 6, 99, $parts->id, ['has_variants' => true, 'min_stock' => 10, 'location_id' => $front]);
        $small = $this->variant($shirt, 'SHIRT-S', 12, 5, 3);
        $medium = $this->variant($shirt, 'SHIRT-M', null, null, 2);
        $this->variant($shirt, 'SHIRT-L', 100, 50, 7, ['is_active' => false]);
        $this->variant($shirt, 'SHIRT-XL', 100, 50, 9, ['deleted_at' => now()]);
        $this->variantLocationStock($small, $front, 2);
        $this->variantLocationStock($small, $back, 1);
        $this->variantLocationStock($medium, $back, 2);

        $this->product('FLAGGED', 'CAD', 7, 3, 4, null, ['has_variants' => true]);
        $this->product('LOOSE', 'eur', 5, 1, 6, null);

        $this->product('INACTIVE', 'CAD', 500, 1, 1, $tools->id, ['is_active' => false]);
        $this->product('DELETED', 'CAD', 800, 1, 1, $tools->id, ['deleted_at' => now()]);
        $this->product('FOREIGN', 'CAD', 900, 1, 1, null, ['organization_id' => $other->id]);
    }

    private function location(string $name): int
    {
        return DB::table('product_locations')->insertGetId([
            'organization_id' => $this->org->id, 'name' => $name, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function product(string $sku, string $currency, float $price, ?float $cost, int $stock, ?int $categoryId, array $extra = []): int
    {
        return DB::table('products')->insertGetId($extra + [
            'organization_id' => $this->org->id, 'category_id' => $categoryId, 'sku' => $sku, 'name' => $sku,
            'price' => $price, 'purchase_price' => $cost, 'currency' => $currency, 'stock' => $stock,
            'min_stock' => 0, 'is_active' => true, 'has_variants' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function variant(int $productId, string $sku, ?float $price, ?float $cost, int $stock, array $extra = []): int
    {
        return DB::table('product_variants')->insertGetId($extra + [
            'product_id' => $productId, 'organization_id' => $this->org->id, 'sku' => $sku, 'title' => $sku,
            'option_values' => json_encode(['Size' => $sku]), 'price' => $price, 'purchase_price' => $cost,
            'stock' => $stock, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function locationStock(int $productId, int $locationId, int $quantity): void
    {
        DB::table('product_location_stocks')->insert([
            'organization_id' => $this->org->id, 'product_id' => $productId, 'location_id' => $locationId,
            'quantity' => $quantity, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function variantLocationStock(int $variantId, int $locationId, int $quantity): void
    {
        DB::table('variant_location_stocks')->insert([
            'organization_id' => $this->org->id, 'product_variant_id' => $variantId, 'location_id' => $locationId,
            'quantity' => $quantity, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_dashboard_stock_value_totals(): void
    {
        $this->actingAs($this->admin)->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.totalValue', 144)
                ->where('stats.byCurrency.totalValue', [
                    ['currency' => 'CAD', 'amount' => 144],
                    ['currency' => 'EUR', 'amount' => 30],
                    ['currency' => 'USD', 'amount' => 40],
                ])
                ->where('stockByCategory', function ($rows) {
                    $rows = collect($rows)->keyBy(fn ($row) => $row['name'] ?? 'none');

                    $this->assertEqualsCanonicalizing(['Tools', 'Parts', 'none'], $rows->keys()->all());
                    $this->assertEquals(50, $rows['Tools']['value']);
                    $this->assertEquals([['currency' => 'CAD', 'amount' => 50], ['currency' => 'USD', 'amount' => 40]], $rows['Tools']['values']);
                    $this->assertSame(2, $rows['Tools']['count']);
                    $this->assertEquals(66, $rows['Parts']['value']);
                    $this->assertEquals([['currency' => 'CAD', 'amount' => 66]], $rows['Parts']['values']);
                    $this->assertSame(1, $rows['Parts']['count']);
                    $this->assertNull($rows['none']['id']);
                    $this->assertEquals(28, $rows['none']['value']);
                    $this->assertEquals([['currency' => 'CAD', 'amount' => 28], ['currency' => 'EUR', 'amount' => 30]], $rows['none']['values']);
                    $this->assertSame(2, $rows['none']['count']);

                    return true;
                })
                ->etc()
            );
    }

    public function test_inventory_valuation_totals(): void
    {
        $this->actingAs($this->admin)->get(route('reports.inventory-valuation'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/InventoryValuation')
                ->where('summary.total_items', 5)
                ->where('summary.total_quantity', 22)
                ->where('summary.total_stock_value', 144)
                ->where('summary.total_cost_value', 59)
                ->where('summary.total_profit_potential', 85)
                ->where('summary.by_currency', [
                    ['currency' => 'CAD', 'items' => 3, 'quantity' => 14, 'stock_value' => 144, 'cost_value' => 59, 'profit_potential' => 85],
                    ['currency' => 'EUR', 'items' => 1, 'quantity' => 6, 'stock_value' => 30, 'cost_value' => 6, 'profit_potential' => 24],
                    ['currency' => 'USD', 'items' => 1, 'quantity' => 2, 'stock_value' => 40, 'cost_value' => 0, 'profit_potential' => 40],
                ])
                ->where('byCategory', [
                    ['category_id' => $this->categoryId('Parts'), 'category' => 'Parts', 'items' => 1, 'quantity' => 5, 'value' => 66,
                        'values' => [['currency' => 'CAD', 'amount' => 66]]],
                    ['category_id' => $this->categoryId('Tools'), 'category' => 'Tools', 'items' => 2, 'quantity' => 7, 'value' => 50,
                        'values' => [['currency' => 'CAD', 'amount' => 50], ['currency' => 'USD', 'amount' => 40]]],
                    ['category_id' => null, 'category' => 'Uncategorized', 'items' => 2, 'quantity' => 10, 'value' => 28,
                        'values' => [['currency' => 'CAD', 'amount' => 28], ['currency' => 'EUR', 'amount' => 30]]],
                ])
                ->etc()
            );
    }

    public function test_inventory_valuation_category_export_totals(): void
    {
        $csv = $this->actingAs($this->admin)
            ->get(route('reports.inventory-valuation', ['export' => 'csv', 'group' => 'category']))
            ->streamedContent();

        $this->assertStringContainsString('Parts,1,5,CAD,66', $csv);
        $this->assertStringContainsString('Tools,1,5,CAD,50', $csv);
        $this->assertStringContainsString('Tools,1,2,USD,40', $csv);
        $this->assertStringContainsString('Uncategorized,1,4,CAD,28', $csv);
        $this->assertStringContainsString('Uncategorized,1,6,EUR,30', $csv);
    }

    public function test_category_performance_totals(): void
    {
        $this->actingAs($this->admin)->get(route('reports.category-performance'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/CategoryPerformance')
                ->where('summary.total_categories', 3)
                ->where('summary.total_products', 5)
                ->where('summary.total_value', 144)
                ->where('summary.values_by_currency', [
                    ['currency' => 'CAD', 'amount' => 144],
                    ['currency' => 'EUR', 'amount' => 30],
                    ['currency' => 'USD', 'amount' => 40],
                ])
                ->where('categories', [
                    ['category_id' => $this->categoryId('Parts'), 'category_name' => 'Parts', 'product_count' => 1, 'total_stock' => 5,
                        'total_value' => 66, 'average_value' => 66, 'values' => [['currency' => 'CAD', 'amount' => 66]], 'low_stock_items' => 1],
                    ['category_id' => $this->categoryId('Tools'), 'category_name' => 'Tools', 'product_count' => 2, 'total_stock' => 7,
                        'total_value' => 50, 'average_value' => 50, 'values' => [['currency' => 'CAD', 'amount' => 50], ['currency' => 'USD', 'amount' => 40]], 'low_stock_items' => 1],
                    ['category_id' => null, 'category_name' => 'Uncategorized', 'product_count' => 2, 'total_stock' => 10,
                        'total_value' => 28, 'average_value' => 28, 'values' => [['currency' => 'CAD', 'amount' => 28], ['currency' => 'EUR', 'amount' => 30]], 'low_stock_items' => 0],
                ])
            );
    }

    private function categoryId(string $name): int
    {
        return (int) ProductCategory::where('organization_id', $this->org->id)->where('name', $name)->value('id');
    }
}
