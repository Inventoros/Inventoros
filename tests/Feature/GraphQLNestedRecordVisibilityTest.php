<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Order\Order;
use App\Models\Order\ReturnOrder;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * Records nested in another GraphQL type keep their own view permission:
 * a return's sales order needs view_orders, on the role and the token.
 */
final class GraphQLNestedRecordVisibilityTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private User $admin;

    private Product $product;

    private Order $order;

    private ReturnOrder $return;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        $this->markInstalled();

        $this->org = $this->makeOrganization('Acme');
        $this->admin = $this->makeAdmin($this->org);
        $this->product = $this->makeProduct($this->org, ['stock' => 40]);

        $this->actingAs($this->admin);
        $this->order = app(OrderService::class)->create([
            'customer_name' => 'Buyer Name', 'customer_email' => 'secret@cust.test', 'customer_address' => '1 Hidden St',
            'notes' => 'ORDER-NOTES-SECRET', 'status' => 'delivered', 'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->product->id, 'quantity' => 4, 'unit_price' => 10]],
        ], $this->admin);
        auth()->forgetGuards();

        $this->return = ReturnOrder::create([
            'organization_id' => $this->org->id, 'order_id' => $this->order->id, 'return_number' => 'RMA-1',
            'type' => 'return', 'status' => 'pending', 'reason' => 'Broken', 'refund_amount' => 0,
        ]);
    }

    private function gql(string $query): TestResponse
    {
        return $this->postJson('/graphql', ['query' => $query]);
    }

    private function returnQuery(): string
    {
        return "{ returnOrder(id: {$this->return->id}) { order_number customer_name order { id order_number customer_email customer_address notes total items { unit_price } } } }";
    }

    private function assertNoOrderDetails(TestResponse $response): void
    {
        $response->assertJsonMissingPath('errors')
            ->assertJsonPath('data.returnOrder.order_number', $this->order->order_number)
            ->assertJsonPath('data.returnOrder.customer_name', 'Buyer Name')
            ->assertJsonPath('data.returnOrder.order', null);
        $response->assertDontSee('secret@cust.test', false);
        $response->assertDontSee('ORDER-NOTES-SECRET', false);
        $response->assertDontSee('1 Hidden St', false);
    }

    public function test_return_order_does_not_expose_the_sales_order_without_view_orders(): void
    {
        Sanctum::actingAs($this->makeMember($this->org, ['manage_returns']));

        $this->assertNoOrderDetails($this->gql($this->returnQuery()));
        $this->gql('{ returnOrders { id order { customer_email notes } } }')
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('data.returnOrders.0.order', null);
    }

    public function test_return_order_does_not_expose_the_sales_order_to_a_token_without_view_orders(): void
    {
        $user = $this->makeMember($this->org, ['manage_returns', 'view_orders']);
        $token = $user->createToken('returns', ['manage_returns'])->plainTextToken;

        $this->assertNoOrderDetails($this->withToken($token)->postJson('/graphql', ['query' => $this->returnQuery()]));
    }

    public function test_return_order_keeps_the_sales_order_with_view_orders(): void
    {
        Sanctum::actingAs($this->makeMember($this->org, ['manage_returns', 'view_orders']), ['manage_returns', 'view_orders']);

        $this->gql($this->returnQuery())
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('data.returnOrder.order.id', $this->order->id)
            ->assertJsonPath('data.returnOrder.order.customer_email', 'secret@cust.test')
            ->assertJsonPath('data.returnOrder.order.notes', 'ORDER-NOTES-SECRET');
    }
}
