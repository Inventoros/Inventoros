<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductCategory;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Reports\InventoryAnalyticsService;
use App\Services\Reports\ReportPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * The profit margin, ABC, sales by location, turnover and low stock reports
 * never add amounts in different currencies together: headline money is in
 * the organization's currency, every currency is listed beside it, and rows
 * and exports carry their currency.
 */
class MultiCurrencyAnalyticsReportsTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private User $admin;

    private InventoryAnalyticsService $service;

    private ReportPeriod $period;

    private Product $usd;

    private Product $huf;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->markInstalled();
        $this->org = $this->makeOrganization();
        $this->admin = $this->makeAdmin($this->org);
        $this->service = app(InventoryAnalyticsService::class);
        $this->period = ReportPeriod::fromDates(now()->subDays(5)->toDateString(), now()->toDateString());

        $category = ProductCategory::create(['organization_id' => $this->org->id, 'name' => 'Tools', 'slug' => 'tools']);
        $this->usd = $this->makeProduct($this->org, [
            'sku' => 'USD-1', 'purchase_price' => 60, 'stock' => 3, 'category_id' => $category->id,
        ]);
        $this->huf = $this->makeProduct($this->org, [
            'sku' => 'HUF-1', 'purchase_price' => 20000, 'price' => 36000, 'currency' => 'HUF', 'stock' => 2, 'category_id' => $category->id,
        ]);
    }

    private function sell(Product $product, string $currency, float $price, ?float $cost, ?int $warehouseId = null, ?string $date = null): void
    {
        $date ??= now()->subDay()->format('Y-m-d H:i:s');
        $orderId = DB::table('orders')->insertGetId([
            'organization_id' => $this->org->id, 'order_number' => uniqid('O'), 'status' => 'delivered', 'warehouse_id' => $warehouseId,
            'subtotal' => $price, 'tax' => 0, 'total' => $price, 'currency' => $currency,
            'order_date' => $date, 'created_at' => $date, 'updated_at' => $date,
        ]);
        DB::table('order_items')->insert([
            'order_id' => $orderId, 'product_id' => $product->id, 'product_name' => $product->name, 'sku' => $product->sku,
            'quantity' => 1, 'unit_price' => $price, 'unit_cost' => $cost, 'subtotal' => $price, 'tax' => 0, 'total' => $price,
            'created_at' => $date, 'updated_at' => $date,
        ]);
    }

    public function test_profit_margin_is_per_currency(): void
    {
        $this->sell($this->usd, 'USD', 100, 60);
        $this->sell($this->huf, 'huf', 36000, 20000);

        $result = $this->service->profitMargin($this->org->id, $this->period);

        $this->assertSame('USD', $result['summary']['currency']);
        $this->assertSame(100.0, $result['summary']['revenue']);
        $this->assertSame(60.0, $result['summary']['cogs']);
        $this->assertSame(40.0, $result['summary']['margin_pct']);
        // Counts cover every currency.
        $this->assertSame(2, $result['summary']['units']);
        $this->assertSame(
            [['USD', 100.0, 40.0], ['HUF', 36000.0, 16000.0]],
            array_map(fn (array $c) => [$c['currency'], $c['revenue'], $c['margin']], $result['summary']['by_currency']),
        );

        // The organization's currency first, however small its amounts.
        $this->assertSame([['USD-1', 'USD', 100.0], ['HUF-1', 'HUF', 36000.0]],
            array_map(fn (array $r) => [$r['sku'], $r['currency'], $r['revenue']], $result['products']));
        $this->assertSame([['Tools', 'USD', 100.0], ['Tools', 'HUF', 36000.0]],
            array_map(fn (array $r) => [$r['category'], $r['currency'], $r['revenue']], $result['categories']));
    }

    public function test_a_product_sold_in_two_currencies_has_a_row_for_each(): void
    {
        $this->sell($this->usd, 'USD', 100, 60);
        $this->sell($this->usd, 'EUR', 90, 60);

        $rows = $this->service->profitMargin($this->org->id, $this->period)['products'];

        $this->assertSame(['USD', 'EUR'], array_column($rows, 'currency'));
        $this->assertSame([100.0, 90.0], array_column($rows, 'revenue'));
        // The cost was recorded in dollars, so it is not taken from euros.
        $this->assertSame([60.0, 0.0], array_column($rows, 'cogs'));
        $this->assertSame([false, true], array_column($rows, 'cost_missing'));
    }

    public function test_abc_classifies_within_each_currency(): void
    {
        $small = $this->makeProduct($this->org, ['sku' => 'USD-2']);
        $this->sell($this->usd, 'USD', 90, 60);
        $this->sell($small, 'USD', 10, 1);
        $this->sell($this->huf, 'HUF', 36000, 20000);

        $result = $this->service->abcAnalysis($this->org->id, $this->period);

        $this->assertSame('USD', $result['currency']);
        $this->assertSame(100.0, $result['total_revenue']);
        $this->assertSame(
            [['USD-1', 'USD', 90.0, 'A'], ['USD-2', 'USD', 10.0, 'B'], ['HUF-1', 'HUF', 100.0, 'A']],
            array_map(fn (array $r) => [$r['sku'], $r['currency'], $r['share_pct'], $r['class']], $result['rows']),
        );
        $this->assertSame(1, $result['summary']['A']['count']);
        $this->assertSame(90.0, $result['summary']['A']['revenue']);
        $this->assertSame(
            [['currency' => 'USD', 'amount' => 100.0], ['currency' => 'HUF', 'amount' => 36000.0]],
            $result['totals_by_currency'],
        );
        $this->assertFalse($result['truncated']);
    }

    public function test_sales_by_location_is_per_currency(): void
    {
        $north = Warehouse::create(['organization_id' => $this->org->id, 'name' => 'North', 'code' => 'N', 'is_active' => true]);
        $location = $this->makeLocation($this->org, 'Bin');
        $this->usd->update(['location_id' => $location->id]);
        $this->sell($this->usd, 'USD', 100, 60, $north->id);
        $this->sell($this->usd, 'HUF', 36000, 60, $north->id);
        $before = now()->subDays(8)->format('Y-m-d H:i:s');
        $this->sell($this->usd, 'HUF', 18000, 60, $north->id, $before);
        $this->sell($this->usd, 'EUR', 7, 60, $north->id, $before);

        $result = $this->service->salesByLocation($this->org->id, $this->period);
        $row = fn (array $r) => [$r['name'], $r['currency'], $r['orders'], $r['revenue'], $r['previous_revenue'], $r['delta_pct']];

        $expected = fn (string $name) => [
            [$name, 'USD', 1, 100.0, 0.0, null],
            [$name, 'HUF', 1, 36000.0, 18000.0, 100.0],
            // Sold only in the period before.
            [$name, 'EUR', 0, 0.0, 7.0, -100.0],
        ];
        $this->assertSame($expected('North'), array_map($row, $result['byWarehouse']));
        $this->assertSame($expected('Bin'), array_map($row, $result['byLocation']));
    }

    public function test_turnover_is_per_currency(): void
    {
        $this->sell($this->usd, 'USD', 100, 60);
        $this->sell($this->huf, 'HUF', 36000, 20000);

        $result = $this->service->inventoryTurnover($this->org->id, $this->period);

        $this->assertSame('USD', $result['summary']['currency']);
        $this->assertSame(2, $result['summary']['products']);
        $this->assertSame(60.0, $result['summary']['cogs']);
        $this->assertSame(180.0, $result['summary']['average_value']);
        $this->assertSame(0.33, $result['summary']['turnover']);
        $this->assertSame(
            [['USD', 60.0, 180.0], ['HUF', 20000.0, 40000.0]],
            array_map(fn (array $c) => [$c['currency'], $c['cogs'], $c['average_value']], $result['summary']['by_currency']),
        );
        $this->assertSame([['USD-1', 'USD'], ['HUF-1', 'HUF']], array_map(fn (array $r) => [$r['sku'], $r['currency']], $result['products']));
        $this->assertSame([['Tools', 'USD', 60.0], ['Tools', 'HUF', 20000.0]],
            array_map(fn (array $r) => [$r['category'], $r['currency'], $r['cogs']], $result['categories']));
    }

    public function test_low_stock_reorder_cost_is_per_currency(): void
    {
        $this->usd->update(['stock' => 0, 'min_stock' => 5]);
        $this->huf->update(['stock' => 0, 'min_stock' => 5]);

        $this->actingAs($this->admin)->get(route('reports.low-stock'))->assertInertia(fn (Assert $page) => $page
            ->where('summary.total_low_stock', 2)
            ->where('summary.out_of_stock', 2)
            ->where('summary.currency', 'USD')
            ->where('summary.total_reorder_cost', 300)
            ->where('summary.reorder_cost_by_currency', [
                ['currency' => 'USD', 'amount' => 300],
                ['currency' => 'HUF', 'amount' => 100000],
            ])
            ->where('products.0.currency', 'USD')
            ->where('products.1.currency', 'HUF'));
    }

    public function test_a_single_currency_organization_sees_the_same_figures_and_keys(): void
    {
        $this->sell($this->usd, 'USD', 100, 60);

        $result = $this->service->profitMargin($this->org->id, $this->period);

        $this->assertCount(1, $result['products']);
        $this->assertCount(1, $result['summary']['by_currency']);
        foreach (['units', 'revenue', 'cogs', 'margin', 'margin_pct', 'units_without_cost', 'cost_missing', 'units_estimated_cost', 'cost_estimated'] as $key) {
            $this->assertSame($result['products'][0][$key], $result['summary'][$key], $key);
        }
    }

    public function test_exports_carry_the_currency(): void
    {
        $this->sell($this->usd, 'USD', 100, 60);
        $this->sell($this->huf, 'HUF', 36000, 20000);
        $this->usd->update(['min_stock' => 50]);
        $this->huf->update(['min_stock' => 50]);

        $exports = [
            'profit-margin' => [[], ['group' => 'category']],
            'abc-analysis' => [[]],
            'sales-by-location' => [[], ['group' => 'location']],
            'inventory-turnover' => [[], ['group' => 'category']],
            'low-stock' => [[]],
        ];
        foreach ($exports as $report => $groups) {
            foreach ($groups as $group) {
                $csv = $this->actingAs($this->admin)
                    ->get(route("reports.{$report}", ['export' => 'csv'] + $group))
                    ->assertOk()->streamedContent();
                $label = $report.' '.($group['group'] ?? '');
                // Added after the existing columns, so their positions hold.
                $this->assertMatchesRegularExpression('/,"?Currency"?\r?\n/', $csv, $label);
                $this->assertMatchesRegularExpression('/,"?USD"?\r?\n/', $csv, $label);
                $this->assertMatchesRegularExpression('/,"?HUF"?\r?\n/', $csv, $label);
            }
        }
    }

    public function test_valuation_counts_products_in_a_currency_without_stock(): void
    {
        $this->huf->update(['stock' => 0]);

        $this->actingAs($this->admin)->get(route('reports.inventory-valuation'))->assertInertia(fn (Assert $page) => $page
            ->where('summary.total_items', 2)
            ->where('summary.by_currency.1.currency', 'HUF')
            ->where('summary.by_currency.1.items', 1));
    }

    public function test_sales_analysis_counts_free_orders_in_another_currency(): void
    {
        $this->sell($this->usd, 'USD', 100, 60);
        $this->sell($this->usd, 'EUR', 0, 60);

        $this->actingAs($this->admin)->get(route('reports.sales-analysis'))->assertInertia(fn (Assert $page) => $page
            ->where('summary.total_orders', 2)
            ->where('comparison.current.total_orders', 2));
    }
}
