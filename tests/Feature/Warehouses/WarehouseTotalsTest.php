<?php

declare(strict_types=1);

namespace Tests\Feature\Warehouses;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A user limited to some warehouses sees totals over orders and payments
 * for the orders they can open (their warehouses' and those with none),
 * as the orders and receivables pages list them. Everyone else sees the
 * whole organization, as before.
 */
final class WarehouseTotalsTest extends TestCase
{
    use RefreshDatabase, WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();

        foreach ([$this->restricted, $this->unassigned] as $user) {
            $role = Role::create([
                'organization_id' => $this->organization->id,
                'name' => 'Reporter', 'slug' => 'reporter-'.uniqid(),
                'permissions' => ['view_orders', 'view_reports', 'view_payments'],
            ]);
            $user->roles()->attach($role->id);
            $user->unsetRelation('roles');
        }

        // Alpha 10, Bravo 100, no warehouse 1000: all unpaid and this month.
        $this->makeOrder('ORD-ALPHA', $this->warehouseA->id, 10);
        $this->makeOrder('ORD-BRAVO', $this->warehouseB->id, 100);
        $this->makeOrder('ORD-NONE', null, 1000);
    }

    public function test_the_dashboard_order_and_money_tiles_follow_the_viewers_warehouses(): void
    {
        $this->assertDashboard($this->restricted, orders: 2, amount: 1010);
    }

    public function test_the_dashboard_tiles_are_unchanged_for_users_without_a_restriction(): void
    {
        $this->assertDashboard($this->unassigned, orders: 3, amount: 1110);
        $this->assertDashboard($this->admin, orders: 3, amount: 1110);
    }

    public function test_the_sales_analysis_follows_the_viewers_warehouses(): void
    {
        $this->assertSalesAnalysis($this->restricted, orders: 2, amount: 1010, items: 101);
    }

    public function test_the_sales_analysis_is_unchanged_for_users_without_a_restriction(): void
    {
        $this->assertSalesAnalysis($this->unassigned, orders: 3, amount: 1110, items: 111);
        $this->assertSalesAnalysis($this->admin, orders: 3, amount: 1110, items: 111);
    }

    public function test_profit_margin_and_abc_analysis_follow_the_viewers_warehouses(): void
    {
        $this->assertSoldLines($this->restricted, units: 101, amount: 1010);
    }

    public function test_profit_margin_and_abc_analysis_are_unchanged_for_users_without_a_restriction(): void
    {
        $this->assertSoldLines($this->unassigned, units: 111, amount: 1110);
        $this->assertSoldLines($this->admin, units: 111, amount: 1110);
    }

    private function assertSoldLines(User $user, int $units, int $amount): void
    {
        $period = ['date_from' => now()->startOfMonth()->toDateString(), 'date_to' => now()->toDateString()];

        $this->actingAs($user)->get(route('reports.profit-margin', $period))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.units', $units)
                ->where('summary.revenue', fn ($value) => (float) $value === (float) $amount)
                ->where('products', fn ($rows) => collect($rows)->sum('units') === $units));

        $this->actingAs($user)->get(route('reports.abc-analysis', $period))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('total_revenue', fn ($value) => (float) $value === (float) $amount)
                ->where('summary', fn ($classes) => (float) collect($classes)->sum('revenue') === (float) $amount));
    }

    private function assertSalesAnalysis(User $user, int $orders, int $amount, int $items): void
    {
        $period = ['date_from' => now()->startOfMonth()->toDateString(), 'date_to' => now()->toDateString()];

        $this->actingAs($user)->get(route('reports.sales-analysis', $period))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.total_orders', $orders)
                ->where('summary.total_revenue', fn ($value) => (float) $value === (float) $amount)
                ->where('summary.total_items_sold', $items)
                ->where('summary.total_outstanding', fn ($value) => (float) $value === (float) $amount)
                ->where('comparison.current.total_orders', $orders)
                ->where('comparison.current.total_items_sold', $items)
                ->where('topProducts', fn ($rows) => collect($rows)->sum('quantity_sold') === $items));
    }

    private function assertDashboard(User $user, int $orders, int $amount): void
    {
        $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.totalOrders', $orders)
                ->where('stats.pendingOrders', $orders)
                ->where('stats.revenueThisMonth', fn ($value) => (float) $value === (float) $amount)
                ->where('stats.revenueMonthToDate', fn ($value) => (float) $value === (float) $amount)
                ->where('stats.outstandingReceivables', fn ($value) => (float) $value === (float) $amount));
    }

    private function makeOrder(string $number, ?int $warehouseId, int $total): void
    {
        DB::table('orders')->insert([
            'organization_id' => $this->organization->id, 'order_number' => $number, 'status' => 'pending',
            'warehouse_id' => $warehouseId, 'subtotal' => $total, 'tax' => 0, 'total' => $total, 'currency' => 'USD',
            'payment_status' => 'unpaid', 'amount_paid' => 0,
            'order_date' => now()->startOfMonth(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        // One line of a tenth of the total in units.
        DB::table('order_items')->insert([
            'order_id' => DB::table('orders')->where('order_number', $number)->value('id'),
            'product_name' => "Item {$number}", 'sku' => "SKU-{$number}", 'quantity' => intdiv($total, 10),
            'unit_price' => 10, 'subtotal' => $total, 'tax' => 0, 'total' => $total,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
