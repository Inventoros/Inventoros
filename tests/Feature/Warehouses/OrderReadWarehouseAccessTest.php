<?php

declare(strict_types=1);

namespace Tests\Feature\Warehouses;

use App\Enums\ShipmentStatus;
use App\Exports\ExportFactory;
use App\Models\Customer;
use App\Models\DataExport;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Role;
use App\Models\Shipping\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Order pages follow the warehouse rule the order changes in OrderService
 * apply: an order bound to a warehouse needs that warehouse; an order with
 * no warehouse is open to everyone who may see orders. The order page's
 * shipment panel shows only shipments from the user's warehouses.
 */
class OrderReadWarehouseAccessTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    private Order $orderA;

    private Order $orderB;

    private Order $orderNone;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        array_push($this->stockPermissions, 'view_orders', 'edit_orders', 'view_shipments', 'create_shipments', 'export_data', 'view_customers');
        $this->setUpWarehouseAccess();

        $this->customer = Customer::create(['organization_id' => $this->organization->id, 'name' => 'Casey Co']);
        $this->orderA = $this->order('ORD-ALPHA', $this->warehouseA->id);
        $this->orderB = $this->order('ORD-BRAVO', $this->warehouseB->id);
        $this->orderNone = $this->order('ORD-NOWHERE', null);
    }

    private function order(string $number, ?int $warehouseId): Order
    {
        return Order::withoutGlobalScopes()->create([
            'organization_id' => $this->organization->id, 'order_number' => $number, 'source' => 'manual',
            'customer_id' => $this->customer->id, 'customer_name' => 'Casey Co', 'status' => 'processing',
            'subtotal' => 10, 'tax' => 0, 'shipping' => 0, 'total' => 10, 'currency' => 'USD',
            'order_date' => now(), 'warehouse_id' => $warehouseId,
        ]);
    }

    public function test_the_order_list_leaves_out_orders_of_other_warehouses(): void
    {
        $this->actingAs($this->restricted)
            ->get(route('orders.index'))
            ->assertOk()
            ->assertSee('ORD-ALPHA')
            ->assertSee('ORD-NOWHERE')
            ->assertDontSee('ORD-BRAVO');

        $this->actingAs($this->admin)
            ->get(route('orders.index'))
            ->assertOk()
            ->assertSee('ORD-BRAVO');
    }

    public function test_an_order_of_another_warehouse_cannot_be_opened_edited_or_invoiced(): void
    {
        $as = $this->actingAs($this->restricted);

        $as->get(route('orders.show', $this->orderB))->assertForbidden();
        $as->get(route('orders.edit', $this->orderB))->assertForbidden();
        $as->get(route('orders.invoice.download', $this->orderB))->assertForbidden();
        $as->get(route('orders.invoice.preview', $this->orderB))->assertForbidden();

        $as->get(route('orders.show', $this->orderA))->assertOk();
        $as->get(route('orders.show', $this->orderNone))->assertOk();
        $as->get(route('orders.edit', $this->orderNone))->assertOk();
    }

    public function test_the_pre_tracking_count_covers_only_orders_the_user_may_mark_paid(): void
    {
        $role = $this->restricted->roles()->firstOrFail();
        $role->update(['permissions' => array_merge($role->permissions, ['view_payments', 'record_payments'])]);
        $this->restricted->unsetRelation('roles');
        Order::withoutGlobalScopes()->update(['payment_status' => 'untracked']);

        // Marking them paid skips orders of other warehouses, so counting
        // those kept offering an action that could never clear them.
        $this->actingAs($this->restricted)
            ->get(route('orders.index'))
            ->assertInertia(fn (Assert $page) => $page->where('untrackedOrderCount', 2));

        $this->actingAs($this->admin)
            ->get(route('orders.index'))
            ->assertInertia(fn (Assert $page) => $page->where('untrackedOrderCount', 3));
    }

    public function test_the_customer_page_lists_only_orders_the_user_may_see(): void
    {
        $this->actingAs($this->restricted)
            ->get(route('customers.show', $this->customer))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('orders', 2))
            ->assertDontSee('ORD-BRAVO');
    }

    public function test_the_customer_list_counts_only_orders_the_user_may_see(): void
    {
        $this->actingAs($this->restricted)
            ->get(route('customers.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('customers.data.0.orders_count', 2));

        $this->actingAs($this->admin)
            ->get(route('customers.index'))
            ->assertInertia(fn (Assert $page) => $page->where('customers.data.0.orders_count', 3));
    }

    public function test_order_exports_leave_out_orders_of_other_warehouses(): void
    {
        Queue::fake();
        config(['exports.sync_row_limit' => 0]);
        foreach ([$this->orderA, $this->orderB, $this->orderNone] as $order) {
            OrderItem::create(['order_id' => $order->id, 'product_id' => $this->productA->id, 'product_name' => 'Alpha Widget',
                'sku' => $order->order_number.'-LINE', 'quantity' => 1, 'unit_price' => 10, 'subtotal' => 10, 'total' => 10]);
        }

        $this->actingAs($this->restricted)->get(route('import-export.export-orders'))->assertRedirect();
        $this->actingAs($this->restricted)->get(route('import-export.export-orders', ['mode' => 'lines']))->assertRedirect();

        $orders = DataExport::where('type', 'orders')->firstOrFail();
        $lines = DataExport::where('type', 'order_lines')->firstOrFail();
        $this->assertSame(2, $orders->row_count);
        $this->assertSame(2, $lines->row_count);

        $numbers = ExportFactory::make('orders', $orders->organization_id, $orders->filters)->query()->pluck('order_number')->sort()->values()->all();
        $this->assertSame(['ORD-ALPHA', 'ORD-NOWHERE'], $numbers);
        $skus = ExportFactory::make('order_lines', $lines->organization_id, $lines->filters)->query()->pluck('order_items.sku')->sort()->values()->all();
        $this->assertSame(['ORD-ALPHA-LINE', 'ORD-NOWHERE-LINE'], $skus);
    }

    public function test_the_shipment_panel_shows_only_shipments_from_the_users_warehouses(): void
    {
        Shipment::create(['organization_id' => $this->organization->id, 'order_id' => $this->orderNone->id, 'warehouse_id' => $this->warehouseA->id,
            'status' => ShipmentStatus::SHIPPED, 'carrier' => 'manual', 'tracking_number' => 'TRACK-ALPHA']);
        Shipment::create(['organization_id' => $this->organization->id, 'order_id' => $this->orderNone->id, 'warehouse_id' => $this->warehouseB->id,
            'status' => ShipmentStatus::SHIPPED, 'carrier' => 'manual', 'tracking_number' => 'TRACK-BRAVO']);

        $this->actingAs($this->restricted)
            ->get(route('orders.show', $this->orderNone))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('shipments', 1)
                ->where('shipments.0.tracking_number', 'TRACK-ALPHA')
                ->has('shipping.warehouses', 1)
                ->where('shipping.warehouses.0.name', 'Alpha Warehouse'))
            ->assertDontSee('TRACK-BRAVO')
            ->assertDontSee('Bravo Warehouse');

        $this->actingAs($this->admin)
            ->get(route('orders.show', $this->orderNone))
            ->assertInertia(fn (Assert $page) => $page->has('shipments', 2)->has('shipping.warehouses', 2));
    }

    public function test_the_dashboard_recent_orders_follow_the_users_warehouses(): void
    {
        $this->actingAs($this->restricted)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('recentOrders', 2))
            ->assertDontSee('ORD-BRAVO');
    }

    public function test_the_dashboard_hides_a_customer_record_invoice_address_without_view_customers(): void
    {
        $this->customer->forceFill(['email' => 'records@casey.test'])->save();
        $this->orderA->forceFill(['customer_email' => null, 'invoice_sent_to' => 'records@casey.test'])->save();
        $clerk = $this->makeRoleUser(['view_orders', 'view_products']);

        $this->actingAs($clerk)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('records@casey.test');
    }

    public function test_global_search_leaves_out_orders_of_other_warehouses(): void
    {
        $orders = $this->actingAs($this->restricted)
            ->getJson(route('search', ['q' => 'ORD-']))
            ->assertOk()
            ->json('orders');

        $titles = array_column($orders, 'title');
        sort($titles);
        $this->assertSame(['ORD-ALPHA', 'ORD-NOWHERE'], $titles);
    }

    private function makeRoleUser(array $permissions): User
    {
        $role = Role::create([
            'name' => 'Clerk '.uniqid(), 'slug' => 'clerk-'.uniqid(), 'organization_id' => $this->organization->id,
            'is_system' => false, 'permissions' => $permissions,
        ]);
        $user = User::factory()->forOrganization($this->organization->id)->create();
        $user->roles()->attach($role->id);

        return $user;
    }
}
