<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductCategory;
use App\Models\User;
use App\Services\OrderService;
use App\Services\Reports\InventoryAnalyticsService;
use App\Services\Reports\ReportPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * Revenue on the profit margin and ABC reports is what the goods were sold
 * for: after line discounts and each line's share of the order discount (the
 * split tax and refunds use), without tax or shipping.
 */
class AnalyticsNetRevenueTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private User $admin;

    private InventoryAnalyticsService $service;

    private ReportPeriod $period;

    protected function setUp(): void
    {
        parent::setUp();

        $this->markInstalled();
        $this->org = $this->makeOrganization();
        $this->admin = $this->makeAdmin($this->org);
        $this->service = app(InventoryAnalyticsService::class);
        $this->period = ReportPeriod::fromDates(now()->subDays(5)->toDateString(), now()->toDateString());
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<string, mixed>  $order
     */
    private function order(array $items, array $order = []): void
    {
        app(OrderService::class)->create($order + [
            'customer_name' => 'Acme', 'status' => 'pending', 'order_date' => now()->subDay(),
            'approval_status' => 'not_required', 'items' => $items,
        ], $this->admin);
    }

    /** @return array<string, mixed> */
    private function line(Product $product, int $quantity, float $price, ?string $type = null, ?float $value = null, ?float $rate = null): array
    {
        return [
            'product_id' => $product->id, 'quantity' => $quantity, 'unit_price' => $price,
            'discount_type' => $type, 'discount_value' => $value, 'tax_rate' => $rate,
        ];
    }

    private function product(string $sku, float $cost, ?int $categoryId = null): Product
    {
        return $this->makeProduct($this->org, ['sku' => $sku, 'purchase_price' => $cost, 'category_id' => $categoryId]);
    }

    public function test_a_line_discount_turns_a_profit_into_the_loss_it_is(): void
    {
        $product = $this->product('A', 60);
        $this->order([$this->line($product, 1, 100, 'percent', 50)]);

        $result = $this->service->profitMargin($this->org->id, $this->period);

        foreach ([$result['products'][0], $result['categories'][0], $result['summary']] as $row) {
            $this->assertSame(50.0, $row['revenue']);
            $this->assertSame(60.0, $row['cogs']);
            $this->assertSame(-10.0, $row['margin']);
            $this->assertSame(-20.0, $row['margin_pct']);
        }
    }

    public function test_the_order_discount_is_shared_across_lines_by_their_net(): void
    {
        $category = ProductCategory::create(['organization_id' => $this->org->id, 'name' => 'Tools', 'slug' => 'tools']);
        $a = $this->product('A', 10, $category->id);
        $b = $this->product('B', 10);
        // Nets 100 - 25 = 75 and 25; a 40 order discount takes 30 and 10.
        $this->order(
            [$this->line($a, 1, 100, 'fixed', 25), $this->line($b, 1, 25)],
            ['discount_type' => 'fixed', 'discount_value' => 40],
        );
        // Not discounted: untouched.
        $this->order([$this->line($b, 2, 25)]);

        $result = $this->service->profitMargin($this->org->id, $this->period);
        $revenue = collect($result['products'])->pluck('revenue', 'sku');

        $this->assertSame(45.0, $revenue['A']);
        $this->assertSame(65.0, $revenue['B']);
        $this->assertSame(110.0, $result['summary']['revenue']);
        $this->assertSame(45.0, collect($result['categories'])->firstWhere('category', 'Tools')['revenue']);

        // The same money the orders charged for goods.
        $goods = DB::table('orders')->selectRaw('SUM(subtotal - discount_amount) as goods')->value('goods');
        $this->assertEquals($goods, $result['summary']['revenue']);
    }

    public function test_tax_and_shipping_are_not_revenue(): void
    {
        $product = $this->product('A', 10);
        $this->order(
            [$this->line($product, 1, 100, null, null, 20)],
            ['shipping' => 15, 'discount_type' => 'percent', 'discount_value' => 10],
        );

        // 100 - 10 goods + 18 tax + 15 shipping.
        $this->assertEquals(123, DB::table('orders')->value('total'));
        $this->assertSame(90.0, $this->service->profitMargin($this->org->id, $this->period)['summary']['revenue']);
        $this->assertSame(90.0, $this->service->abcAnalysis($this->org->id, $this->period)['total_revenue']);
    }

    public function test_a_fully_discounted_order_earns_nothing(): void
    {
        $product = $this->product('FREE', 10);
        $this->order([$this->line($product, 1, 30)], ['discount_type' => 'percent', 'discount_value' => 100]);

        $margin = $this->service->profitMargin($this->org->id, $this->period)['products'][0];
        $this->assertSame(0.0, $margin['revenue']);
        $this->assertSame(-10.0, $margin['margin']);
        $this->assertNull($margin['margin_pct']);

        $abc = $this->service->abcAnalysis($this->org->id, $this->period);
        $this->assertSame([], $abc['rows']);
        $this->assertSame(0.0, $abc['total_revenue']);
        $this->assertFalse($abc['truncated']);
    }

    public function test_an_uneven_share_adds_up_to_the_order(): void
    {
        $products = array_map(fn (string $sku) => $this->product($sku, 1), ['A', 'B', 'C']);
        $this->order(
            array_map(fn (Product $p) => $this->line($p, 1, 10), $products),
            ['discount_type' => 'fixed', 'discount_value' => 10],
        );

        $result = $this->service->profitMargin($this->org->id, $this->period);

        $this->assertSame(20.0, $result['summary']['revenue']);
        $this->assertSame([6.67, 6.67, 6.67], array_column($result['products'], 'revenue'));
    }

    public function test_abc_ranks_by_discounted_revenue(): void
    {
        $listed = $this->product('LISTED', 1);
        $sold = $this->product('SOLD', 1);
        // The highest list price, sold at 90% off.
        $this->order([$this->line($listed, 1, 1000, 'percent', 90)]);
        $this->order([$this->line($sold, 1, 900)]);

        $result = $this->service->abcAnalysis($this->org->id, $this->period);

        $this->assertSame(['SOLD', 'LISTED'], array_column($result['rows'], 'sku'));
        $this->assertSame([900.0, 100.0], array_column($result['rows'], 'revenue'));
        $this->assertSame([90.0, 10.0], array_column($result['rows'], 'share_pct'));
        $this->assertSame(['A', 'B'], array_column($result['rows'], 'class'));
        $this->assertSame(1000.0, $result['total_revenue']);
    }

    public function test_the_page_shows_the_discounted_margin(): void
    {
        $this->withoutVite();
        $this->order([$this->line($this->product('A', 60), 1, 100, 'percent', 50)]);

        $this->actingAs($this->admin)->get(route('reports.profit-margin'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('summary.margin', -10));
    }
}
