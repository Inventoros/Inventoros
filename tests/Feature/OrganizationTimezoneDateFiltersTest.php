<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exports\ActivityLogExport;
use App\Exports\OrderLinesExport;
use App\Exports\OrdersExport;
use App\Models\ActivityLog;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\StockAdjustment;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\ReceivablesAgingService;
use App\Services\Reports\ReportPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A day in a report or a date filter is the organization's day: midnight to
 * midnight in its time zone, not in UTC. In Los Angeles, 6pm on March 31 is
 * already April 1 in UTC.
 */
class OrganizationTimezoneDateFiltersTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');
        Carbon::setTestNow(Carbon::parse('2026-04-01 01:00:00', 'UTC'));

        $this->organization = Organization::create([
            'name' => 'LA Org', 'email' => 'la@tz.test', 'currency' => 'USD', 'timezone' => 'America/Los_Angeles',
        ]);
        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@tz.test', 'password' => bcrypt('password'),
            'organization_id' => $this->organization->id, 'role' => 'admin',
        ]);
        $this->product = Product::create([
            'organization_id' => $this->organization->id, 'sku' => 'TZ-1', 'name' => 'Clock',
            'price' => 10, 'currency' => 'USD', 'stock' => 100, 'min_stock' => 0, 'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Run $create as if it happened at $utc. */
    private function at(string $utc, callable $create): mixed
    {
        $now = Carbon::now();
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));

        try {
            return $create();
        } finally {
            Carbon::setTestNow($now);
        }
    }

    /**
     * Adjustments at 6pm March 31 (inside March 31 in LA) and at 10pm March
     * 30 (UTC March 31, but the day before in LA).
     *
     * @return array{0: StockAdjustment, 1: StockAdjustment}
     */
    private function adjustments(): array
    {
        $make = fn (string $reason) => StockAdjustment::create([
            'organization_id' => $this->organization->id, 'product_id' => $this->product->id,
            'user_id' => $this->admin->id, 'type' => 'manual', 'quantity_before' => 100,
            'adjustment_quantity' => 1, 'quantity_after' => 101, 'reason' => $reason,
        ]);

        return [
            $this->at('2026-04-01 01:00:00', fn () => $make('evening of the 31st')),
            $this->at('2026-03-31 05:00:00', fn () => $make('night of the 30th')),
        ];
    }

    /** @return array{0: Order, 1: Order} */
    private function orders(): array
    {
        $make = fn (string $number) => Order::create([
            'organization_id' => $this->organization->id, 'order_number' => $number, 'customer_name' => 'Casey',
            'status' => 'pending', 'order_date' => '2026-03-31', 'subtotal' => 10, 'tax' => 0, 'shipping' => 0,
            'total' => 10, 'currency' => 'USD',
        ]);
        $orders = [
            $this->at('2026-04-01 01:00:00', fn () => $make('ORD-EVENING')),
            $this->at('2026-03-31 05:00:00', fn () => $make('ORD-NIGHT-BEFORE')),
        ];
        foreach ($orders as $order) {
            OrderItem::create([
                'order_id' => $order->id, 'product_id' => $this->product->id, 'product_name' => 'Clock',
                'sku' => 'TZ-1', 'quantity' => 1, 'unit_price' => 10, 'subtotal' => 10, 'total' => 10,
            ]);
        }

        return $orders;
    }

    private const MARCH_31 = ['date_from' => '2026-03-31', 'date_to' => '2026-03-31'];

    public function test_the_stock_movement_report_filters_by_the_organization_day(): void
    {
        [$evening] = $this->adjustments();

        $this->actingAs($this->admin)
            ->get(route('reports.stock-movement', self::MARCH_31))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.total_adjustments', 1)
                ->where('adjustments.data.0.id', $evening->id));
    }

    public function test_the_stock_adjustment_list_filters_by_the_organization_day(): void
    {
        [$evening] = $this->adjustments();

        $this->actingAs($this->admin)
            ->get(route('stock-adjustments.index', self::MARCH_31))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('adjustments.data', 1)
                ->where('adjustments.data.0.id', $evening->id));
    }

    public function test_the_stock_adjustment_api_filters_by_the_organization_day(): void
    {
        [$evening] = $this->adjustments();
        Sanctum::actingAs($this->admin, ['*']);

        $this->getJson('/api/v1/stock-adjustments?'.http_build_query(self::MARCH_31))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $evening->id);
    }

    public function test_order_exports_filter_by_the_organization_day(): void
    {
        [$evening] = $this->orders();

        $this->assertSame([$evening->id], (new OrdersExport($this->organization->id, self::MARCH_31))->query()->pluck('id')->all());
        $this->assertSame([$evening->id], (new OrderLinesExport($this->organization->id, self::MARCH_31))->query()->pluck('order_items.order_id')->all());
    }

    public function test_the_activity_log_filters_by_the_organization_day(): void
    {
        $make = fn (string $description) => ActivityLog::create([
            'organization_id' => $this->organization->id, 'user_id' => $this->admin->id,
            'subject_type' => $this->product->getMorphClass(), 'subject_id' => $this->product->id,
            'action' => 'updated', 'description' => $description,
        ]);
        $evening = $this->at('2026-04-01 01:00:00', fn () => $make('evening'));
        $this->at('2026-03-31 05:00:00', fn () => $make('night before'));

        $this->assertSame([$evening->id], (new ActivityLogExport($this->organization->id, self::MARCH_31))->query()->pluck('id')->all());

        $this->actingAs($this->admin)
            ->get(route('activity-log.index', self::MARCH_31))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('activities.data', 1)
                ->where('activities.data.0.id', $evening->id));
    }

    public function test_a_report_period_defaults_to_the_organization_today(): void
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => $this->admin);

        $period = ReportPeriod::fromRequest($request, 30);

        $this->assertSame(['date_from' => '2026-03-01', 'date_to' => '2026-03-31'], $period->toFilters());
        // Timestamps such as created_at are compared with the organization's day.
        $this->assertSame('2026-03-01 08:00:00', $period->startsAt()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-04-01 06:59:59', $period->endsAt()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-01 07:59:59', $period->previous()->endsAt()->format('Y-m-d H:i:s'));
    }

    public function test_receivables_age_from_the_organization_today(): void
    {
        Order::create([
            'organization_id' => $this->organization->id, 'order_number' => 'ORD-TODAY', 'customer_name' => 'Casey',
            'status' => 'pending', 'order_date' => '2026-03-31', 'total' => 50, 'amount_paid' => 0,
            'payment_status' => 'unpaid', 'currency' => 'USD',
        ]);

        $report = app(ReceivablesAgingService::class)->build($this->organization->id);

        $this->assertSame('2026-03-31', $report['summary']['as_of']);
        $this->assertSame(0, $report['orders'][0]['age_days']);
        $this->assertSame('current', $report['orders'][0]['bucket']);
    }

    public function test_the_dashboard_month_is_the_organization_month(): void
    {
        Order::create([
            'organization_id' => $this->organization->id, 'order_number' => 'ORD-MARCH', 'customer_name' => 'Casey',
            'status' => 'pending', 'order_date' => '2026-03-31', 'subtotal' => 40, 'tax' => 0, 'shipping' => 0,
            'total' => 40, 'currency' => 'USD',
        ]);

        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.revenueThisMonth', 40)
                ->where('stats.revenueMonthToDate', 40));
    }

    public function test_an_api_order_without_a_date_is_dated_the_organization_today(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $id = $this->postJson('/api/v1/orders', [
            'customer_name' => 'Casey',
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 10]],
        ])->assertCreated()->json('data.id');

        $this->assertSame('2026-03-31', Order::findOrFail($id)->order_date->toDateString());
    }
}
