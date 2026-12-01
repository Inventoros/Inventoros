<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Order\Order;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * REST and GraphQL order updates decide on the locked, re-read order, not on
 * the copy loaded before the transaction: another request may have cancelled
 * or shipped it in between.
 */
class OrderStatusUpdateConcurrencyTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private User $admin;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->markInstalled();
        $this->org = $this->makeOrganization();
        $this->admin = $this->makeAdmin($this->org);
        $this->product = $this->makeProduct($this->org, ['stock' => 10]);
    }

    private function order(): Order
    {
        return app(OrderService::class)->create([
            'customer_name' => 'Acme', 'status' => 'pending', 'order_date' => now(), 'approval_status' => 'not_required',
            'items' => [['product_id' => $this->product->id, 'quantity' => 4, 'unit_price' => 5]],
        ], $this->admin);
    }

    /**
     * Change the row right after the request has loaded its copy of it.
     *
     * @param  array<string, mixed>  $columns
     */
    private function afterFirstLoad(Order $order, array $columns): void
    {
        $done = false;
        Order::retrieved(function (Order $loaded) use (&$done, $order, $columns) {
            if (! $done && (int) $loaded->id === (int) $order->id) {
                $done = true;
                DB::table('orders')->where('id', $order->id)->update($columns);
            }
        });
    }

    private function graphql(string $arguments): TestResponse
    {
        return $this->postJson('/graphql', ['query' => "mutation { updateOrder({$arguments}) { id status } }"]);
    }

    public function test_rest_does_not_ship_an_order_cancelled_meanwhile(): void
    {
        $order = $this->order();
        Sanctum::actingAs($this->admin, ['*']);
        $this->afterFirstLoad($order, ['status' => 'cancelled']);

        $this->putJson("/api/v1/orders/{$order->id}", ['status' => 'shipped', 'notes' => 'Left today'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'invalid_state_transition')
            ->assertJsonPath('message', 'A cancelled order cannot be reactivated. Create a new order instead.');

        $row = DB::table('orders')->where('id', $order->id)->first();
        $this->assertSame('cancelled', $row->status);
        $this->assertNull($row->shipped_at);
        $this->assertNull($row->notes);
    }

    public function test_rest_does_not_move_a_shipped_order_back(): void
    {
        $order = $this->order();
        Sanctum::actingAs($this->admin, ['*']);
        $this->afterFirstLoad($order, ['status' => 'shipped', 'shipped_at' => '2026-01-02 03:04:05']);

        $this->putJson("/api/v1/orders/{$order->id}", ['status' => 'processing'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'invalid_state_transition');

        $this->assertSame('shipped', DB::table('orders')->where('id', $order->id)->value('status'));
    }

    public function test_rest_keeps_the_ship_date_set_meanwhile(): void
    {
        $order = $this->order();
        Sanctum::actingAs($this->admin, ['*']);
        $this->afterFirstLoad($order, ['status' => 'shipped', 'shipped_at' => '2026-01-02 03:04:05']);

        $this->putJson("/api/v1/orders/{$order->id}", ['status' => 'shipped'])->assertOk();

        $this->assertSame('2026-01-02 03:04:05', (string) $order->fresh()->shipped_at);
    }

    public function test_rest_refuses_to_ship_an_order_sent_back_for_approval_meanwhile(): void
    {
        $order = $this->order();
        Sanctum::actingAs($this->admin, ['*']);
        $this->afterFirstLoad($order, ['approval_status' => 'pending']);

        $this->putJson("/api/v1/orders/{$order->id}", ['status' => 'shipped'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'approval_pending');

        $this->assertSame('pending', DB::table('orders')->where('id', $order->id)->value('status'));
    }

    public function test_graphql_does_not_ship_an_order_cancelled_meanwhile(): void
    {
        $order = $this->order();
        Sanctum::actingAs($this->admin, ['*']);
        $this->afterFirstLoad($order, ['status' => 'cancelled']);

        $this->graphql("id: {$order->id}, status: \"shipped\"")
            ->assertJsonPath('errors.0.message', 'A cancelled order cannot be reactivated. Create a new order instead.');

        $row = DB::table('orders')->where('id', $order->id)->first();
        $this->assertSame('cancelled', $row->status);
        $this->assertNull($row->shipped_at);
    }

    public function test_graphql_refuses_to_ship_an_order_sent_back_for_approval_meanwhile(): void
    {
        $order = $this->order();
        Sanctum::actingAs($this->admin, ['*']);
        $this->afterFirstLoad($order, ['approval_status' => 'pending']);

        $this->graphql("id: {$order->id}, status: \"shipped\"")
            ->assertJsonPath('errors.0.message', Order::APPROVAL_PENDING_MESSAGE);

        $this->assertSame('pending', DB::table('orders')->where('id', $order->id)->value('status'));
    }

    public function test_a_null_rest_status_leaves_the_status_unchanged(): void
    {
        $order = $this->order();
        Sanctum::actingAs($this->admin, ['*']);

        $this->putJson("/api/v1/orders/{$order->id}", ['status' => null, 'notes' => 'Call first'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.notes', 'Call first');

        $this->assertSame(OrderStatus::PENDING, $order->fresh()->status);
    }

    public function test_a_null_graphql_status_leaves_the_status_unchanged(): void
    {
        $order = $this->order();
        Sanctum::actingAs($this->admin, ['*']);

        $this->graphql("id: {$order->id}, status: null, notes: \"Call again\"")
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('data.updateOrder.status', 'pending');

        $this->assertSame('Call again', $order->fresh()->notes);
    }
}
