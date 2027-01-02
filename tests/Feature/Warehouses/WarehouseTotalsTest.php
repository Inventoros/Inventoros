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
    }
}
