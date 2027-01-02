<?php

declare(strict_types=1);

namespace Tests\Feature\Warehouses;

use App\Domains\Sales\Models\OrderPayment;
use App\Domains\Sales\Services\OrderPaymentService;
use App\Mcp\Resources\RecentOrdersResource;
use App\Mcp\Servers\InventorosServer;
use App\Mcp\Tools\EmailOrderInvoiceTool;
use App\Mcp\Tools\GetOrderTool;
use App\Mcp\Tools\ListOrdersTool;
use App\Mcp\Tools\RecordPaymentTool;
use App\Models\Customer;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Order\ReturnOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * REST, GraphQL and MCP order reads follow the same warehouse rule as the
 * order pages and the order changes: an order bound to a warehouse needs
 * that warehouse; an order with no warehouse is open to everyone who may see
 * orders.
 */
class ApiOrderReadWarehouseAccessTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    private Order $orderA;

    private Order $orderB;

    private Order $orderNone;

    protected function setUp(): void
    {
        parent::setUp();
        array_push($this->stockPermissions, 'view_orders', 'edit_orders', 'view_payments', 'view_customers', 'record_payments');
        $this->setUpWarehouseAccess();

        $this->orderA = $this->order('ORD-ALPHA', $this->warehouseA->id);
        $this->orderB = $this->order('ORD-BRAVO', $this->warehouseB->id);
        $this->orderNone = $this->order('ORD-NOWHERE', null);
    }

    private function order(string $number, ?int $warehouseId): Order
    {
        return Order::withoutGlobalScopes()->create([
            'organization_id' => $this->organization->id, 'order_number' => $number, 'source' => 'manual',
            'customer_name' => 'Casey Co', 'customer_email' => 'casey@customer.test', 'status' => 'processing',
            'subtotal' => 10, 'tax' => 0, 'shipping' => 0, 'total' => 10, 'currency' => 'USD',
            'order_date' => now(), 'warehouse_id' => $warehouseId,
        ]);
    }

    public function test_rest_order_reads_follow_the_users_warehouses(): void
    {
        Sanctum::actingAs($this->restricted, ['*']);

        $numbers = array_column($this->getJson('/api/v1/orders')->assertOk()->json('data'), 'order_number');
        sort($numbers);
        $this->assertSame(['ORD-ALPHA', 'ORD-NOWHERE'], $numbers);

        $this->getJson("/api/v1/orders/{$this->orderB->id}")->assertForbidden();
        $this->getJson("/api/v1/orders/{$this->orderB->id}/payments")->assertForbidden();
        $this->getJson("/api/v1/orders/{$this->orderNone->id}")->assertOk();
        $this->getJson("/api/v1/orders/{$this->orderA->id}/payments")->assertOk();
    }

    public function test_rest_customer_orders_follow_the_users_warehouses(): void
    {
        $customer = Customer::create(['organization_id' => $this->organization->id, 'name' => 'Casey Co']);
        foreach ([$this->orderA, $this->orderB, $this->orderNone] as $order) {
            $order->forceFill(['customer_id' => $customer->id])->save();
        }
        Sanctum::actingAs($this->restricted, ['*']);

        $numbers = array_column($this->getJson("/api/v1/customers/{$customer->id}/orders")->assertOk()->json('data'), 'order_number');
        sort($numbers);
        $this->assertSame(['ORD-ALPHA', 'ORD-NOWHERE'], $numbers);
    }

    public function test_rest_and_graphql_customer_order_counts_follow_the_users_warehouses(): void
    {
        $customer = Customer::create(['organization_id' => $this->organization->id, 'name' => 'Casey Co']);
        foreach ([$this->orderA, $this->orderB, $this->orderNone] as $order) {
            $order->forceFill(['customer_id' => $customer->id])->save();
        }

        // Their warehouse's order and the one with none; everyone else all three.
        foreach ([[$this->restricted, 2], [$this->unassigned, 3], [$this->admin, 3]] as [$user, $count]) {
            Sanctum::actingAs($user, ['*']);

            $this->getJson('/api/v1/customers')->assertOk()->assertJsonPath('data.0.orders_count', $count);
            $this->getJson("/api/v1/customers/{$customer->id}")->assertOk()->assertJsonPath('data.orders_count', $count);
            $this->postJson('/graphql', ['query' => '{ customers { orders_count } }'])->assertJsonPath('data.customers.0.orders_count', $count);
            $this->postJson('/graphql', ['query' => "{ customer(id: {$customer->id}) { orders_count } }"])->assertJsonPath('data.customer.orders_count', $count);
        }
    }

    public function test_rest_invoice_email_for_an_order_of_another_warehouse_is_refused(): void
    {
        Mail::fake();
        Sanctum::actingAs($this->restricted, ['*']);

        $this->postJson("/api/v1/orders/{$this->orderB->id}/invoice/email")->assertForbidden();
        Mail::assertNothingQueued();
        Mail::assertNothingSent();
    }

    public function test_graphql_order_reads_follow_the_users_warehouses(): void
    {
        Sanctum::actingAs($this->restricted, ['*']);

        $numbers = array_column($this->postJson('/graphql', ['query' => '{ orders { order_number } }'])->json('data.orders'), 'order_number');
        sort($numbers);
        $this->assertSame(['ORD-ALPHA', 'ORD-NOWHERE'], $numbers);

        $denied = $this->postJson('/graphql', ['query' => "{ order(id: {$this->orderB->id}) { order_number } }"]);
        $this->assertNotEmpty($denied->json('errors'));
        $this->assertNull($denied->json('data.order'));

        $this->postJson('/graphql', ['query' => "{ order(id: {$this->orderNone->id}) { order_number } }"])
            ->assertJsonPath('data.order.order_number', 'ORD-NOWHERE');
    }

    public function test_mcp_order_reads_follow_the_users_warehouses(): void
    {
        InventorosServer::actingAs($this->restricted)->tool(ListOrdersTool::class)
            ->assertOk()->assertSee('ORD-ALPHA')->assertSee('ORD-NOWHERE')->assertDontSee('ORD-BRAVO');

        InventorosServer::actingAs($this->restricted)->resource(RecentOrdersResource::class)
            ->assertOk()->assertSee('ORD-ALPHA')->assertDontSee('ORD-BRAVO');

        InventorosServer::actingAs($this->restricted)->tool(GetOrderTool::class, ['id' => $this->orderB->id])
            ->assertHasErrors()->assertDontSee('ORD-BRAVO');

        InventorosServer::actingAs($this->restricted)->tool(GetOrderTool::class, ['id' => $this->orderNone->id])
            ->assertOk()->assertSee('ORD-NOWHERE');
    }

    public function test_mcp_cannot_email_the_invoice_of_an_order_of_another_warehouse(): void
    {
        Mail::fake();

        InventorosServer::actingAs($this->restricted)->tool(EmailOrderInvoiceTool::class, ['id' => $this->orderB->id])
            ->assertHasErrors();
        Mail::assertNothingQueued();
        Mail::assertNothingSent();
    }

    public function test_a_header_only_rest_update_of_an_order_of_another_warehouse_is_refused(): void
    {
        Sanctum::actingAs($this->restricted, ['*']);

        $this->putJson("/api/v1/orders/{$this->orderB->id}", [])->assertForbidden()->assertDontSee('ORD-BRAVO');
        $this->putJson("/api/v1/orders/{$this->orderB->id}", ['notes' => 'Changed', 'status' => 'shipped'])->assertForbidden();

        $fresh = $this->orderB->fresh();
        $this->assertNull($fresh->notes);
        $this->assertSame('processing', $fresh->status->value);

        $this->putJson("/api/v1/orders/{$this->orderNone->id}", ['notes' => 'Fine'])->assertOk();
        $this->assertSame('Fine', $this->orderNone->fresh()->notes);
    }

    public function test_a_graphql_update_of_an_order_of_another_warehouse_is_refused(): void
    {
        Sanctum::actingAs($this->restricted, ['*']);

        $response = $this->postJson('/graphql', ['query' => "mutation { updateOrder(id: {$this->orderB->id}, notes: \"Changed\") { order_number notes } }"]);

        $this->assertNotEmpty($response->json('errors'));
        $this->assertNull($response->json('data.updateOrder'));
        $this->assertNull($this->orderB->fresh()->notes);
    }

    public function test_graphql_return_hides_its_order_when_the_order_is_in_another_warehouse(): void
    {
        $line = OrderItem::create(['order_id' => $this->orderB->id, 'product_id' => $this->productA->id, 'product_name' => 'Alpha Widget',
            'sku' => 'ALPHA-1', 'quantity' => 1, 'unit_price' => 10, 'subtotal' => 10, 'total' => 10]);
        $return = ReturnOrder::create([
            'organization_id' => $this->organization->id, 'order_id' => $this->orderB->id, 'return_number' => 'RMA-WH-1',
            'type' => 'return', 'status' => 'pending', 'reason' => 'x', 'refund_amount' => 0,
        ]);
        $return->items()->create(['order_item_id' => $line->id, 'product_id' => $this->productA->id, 'quantity' => 1,
            'refund_amount' => 0, 'condition' => 'new', 'restock' => true]);
        $this->restricted->roles()->first()->forceFill(['permissions' => [...$this->stockPermissions, 'manage_returns']])->save();
        Sanctum::actingAs($this->restricted->fresh(), ['*']);

        $response = $this->postJson('/graphql', ['query' => "{ returnOrder(id: {$return->id}) { return_number order_number order { order_number } } }"])
            ->assertJsonMissingPath('errors');

        $response->assertJsonPath('data.returnOrder.return_number', 'RMA-WH-1')
            ->assertJsonPath('data.returnOrder.order_number', 'ORD-BRAVO');
        $this->assertNull($response->json('data.returnOrder.order'));
    }

    public function test_rest_payment_changes_on_an_order_of_another_warehouse_are_refused(): void
    {
        $payment = $this->paidByAdmin($this->orderB);
        Sanctum::actingAs($this->restricted, ['*']);

        $this->postJson("/api/v1/orders/{$this->orderB->id}/payments", ['amount' => 1, 'method' => 'cash'])->assertForbidden();
        $this->postJson("/api/v1/orders/{$this->orderB->id}/refunds", ['amount' => 1, 'method' => 'cash'])->assertForbidden();
        $this->postJson("/api/v1/orders/{$this->orderB->id}/payments/{$payment->id}/void", [])->assertForbidden();

        $this->assertSame(1, OrderPayment::withoutGlobalScopes()->where('order_id', $this->orderB->id)->count());
        $this->assertNull($payment->fresh()->voided_at);

        $this->postJson("/api/v1/orders/{$this->orderNone->id}/payments", ['amount' => 4, 'method' => 'cash'])->assertCreated();
    }

    public function test_web_payment_changes_on_an_order_of_another_warehouse_are_refused(): void
    {
        $payment = $this->paidByAdmin($this->orderB);

        $this->actingAs($this->restricted)->post(route('orders.payments.store', $this->orderB), ['amount' => 1, 'method' => 'cash'])->assertForbidden();
        $this->actingAs($this->restricted)->post(route('orders.payments.store', $this->orderB), ['type' => 'refund', 'amount' => 1, 'method' => 'cash'])->assertForbidden();
        $this->actingAs($this->restricted)->post(route('orders.payments.void', [$this->orderB, $payment]))->assertForbidden();

        $this->assertSame(1, OrderPayment::withoutGlobalScopes()->where('order_id', $this->orderB->id)->count());
        $this->assertNull($payment->fresh()->voided_at);

        $this->actingAs($this->restricted)->post(route('orders.payments.store', $this->orderNone), ['amount' => 4, 'method' => 'cash'])->assertRedirect();
        $this->assertSame(1, OrderPayment::withoutGlobalScopes()->where('order_id', $this->orderNone->id)->count());
    }

    public function test_marking_pre_tracking_orders_paid_skips_orders_of_other_warehouses(): void
    {
        Order::withoutGlobalScopes()->whereKey([$this->orderA->id, $this->orderB->id, $this->orderNone->id])
            ->update(['payment_status' => 'untracked', 'order_date' => now()->subDays(10)]);

        $this->actingAs($this->restricted)->post(route('orders.payments.mark-pre-tracking-paid'), ['before' => now()->format('Y-m-d')])
            ->assertRedirect();

        $this->assertSame('untracked', $this->orderB->fresh()->payment_status->value);
        $this->assertSame(0, OrderPayment::withoutGlobalScopes()->where('order_id', $this->orderB->id)->count());
        $this->assertNotSame('untracked', $this->orderA->fresh()->payment_status->value);
        $this->assertNotSame('untracked', $this->orderNone->fresh()->payment_status->value);
    }

    public function test_mcp_cannot_record_a_payment_on_an_order_of_another_warehouse(): void
    {
        InventorosServer::actingAs($this->restricted)
            ->tool(RecordPaymentTool::class, ['order_id' => $this->orderB->id, 'amount' => 1, 'method' => 'cash'])
            ->assertHasErrors();
        $this->assertSame(0, OrderPayment::withoutGlobalScopes()->where('order_id', $this->orderB->id)->count());

        InventorosServer::actingAs($this->restricted)
            ->tool(RecordPaymentTool::class, ['order_id' => $this->orderNone->id, 'amount' => 1, 'method' => 'cash'])
            ->assertHasNoErrors();
    }

    private function paidByAdmin(Order $order): OrderPayment
    {
        return app(OrderPaymentService::class)->record($order, $this->admin, ['amount' => 5, 'method' => 'cash']);
    }
}
