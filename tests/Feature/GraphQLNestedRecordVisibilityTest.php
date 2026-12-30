<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\Supplier;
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
 * a return's sales order needs view_orders, and a product reached through
 * an order, purchase order, return, transfer, stock adjustment or supplier
 * carries only id, name and sku without view_products. Both on the role
 * and the token.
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

    /**
     * Act as the admin through a real personal access token limited to
     * $abilities (Sanctum::actingAs() fakes the token's abilities).
     *
     * @param  array<int, string>  $abilities
     */
    private function asAdminToken(array $abilities): void
    {
        $this->withToken($this->admin->createToken('scoped', $abilities)->plainTextToken);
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
        Sanctum::actingAs($this->makeMember($this->org, ['manage_returns', 'view_orders']));

        $this->gql($this->returnQuery())
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('data.returnOrder.order.id', $this->order->id)
            ->assertJsonPath('data.returnOrder.order.customer_email', 'secret@cust.test')
            ->assertJsonPath('data.returnOrder.order.notes', 'ORDER-NOTES-SECRET');
    }

    // ---- Nested products (#526) -------------------------------------------

    private const PRODUCT_QUERY_FIELDS = 'id name sku purchase_price price stock profit profit_margin notes suppliers { cost_price } variants { id }';

    private function secretProduct(): void
    {
        $this->product->forceFill(['purchase_price' => 7.25, 'notes' => 'PRODUCT-NOTES-SECRET'])->save();
    }

    private function assertSummaryProduct(TestResponse $response, string $path): void
    {
        $response->assertJsonMissingPath('errors')
            ->assertJsonPath("{$path}.id", $this->product->id)
            ->assertJsonPath("{$path}.name", $this->product->name)
            ->assertJsonPath("{$path}.sku", $this->product->sku);
        foreach (['purchase_price', 'price', 'stock', 'profit', 'profit_margin', 'notes', 'suppliers', 'variants'] as $field) {
            $response->assertJsonPath("{$path}.{$field}", null);
        }
        $response->assertDontSee('PRODUCT-NOTES-SECRET', false);
    }

    public function test_order_lines_carry_a_product_summary_for_a_token_without_view_products(): void
    {
        $this->secretProduct();
        $this->asAdminToken(['view_orders']);

        $this->assertSummaryProduct(
            $this->gql("{ order(id: {$this->order->id}) { items { product { ".self::PRODUCT_QUERY_FIELDS.' } } } }'),
            'data.order.items.0.product',
        );
    }

    public function test_return_lines_and_stock_adjustments_carry_a_product_summary_without_view_products(): void
    {
        $this->secretProduct();
        $this->return->items()->create(['order_item_id' => $this->order->items->first()->id, 'product_id' => $this->product->id, 'quantity' => 1, 'condition' => 'damaged']);
        Sanctum::actingAs($this->makeMember($this->org, ['manage_returns', 'manage_stock']));

        $this->assertSummaryProduct(
            $this->gql("{ returnOrder(id: {$this->return->id}) { items { product { ".self::PRODUCT_QUERY_FIELDS.' } } } }'),
            'data.returnOrder.items.0.product',
        );
        $this->assertSummaryProduct(
            $this->gql('{ stockAdjustments { product { '.self::PRODUCT_QUERY_FIELDS.' } } }'),
            'data.stockAdjustments.0.product',
        );
    }

    public function test_supplier_products_carry_a_summary_for_a_token_without_view_products(): void
    {
        $this->secretProduct();
        $supplier = Supplier::create(['organization_id' => $this->org->id, 'name' => 'Acme Supply', 'is_active' => true]);
        $supplier->products()->attach($this->product->id, ['cost_price' => 7.25]);
        $this->asAdminToken(['view_suppliers']);

        $this->assertSummaryProduct(
            $this->gql("{ supplier(id: {$supplier->id}) { products { ".self::PRODUCT_QUERY_FIELDS.' } } }'),
            'data.supplier.products.0',
        );
    }

    public function test_nested_products_stay_whole_with_view_products(): void
    {
        $this->secretProduct();
        $this->asAdminToken(['view_orders', 'view_products']);

        $this->gql("{ order(id: {$this->order->id}) { items { product { id purchase_price notes stock } } } }")
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('data.order.items.0.product.purchase_price', 7.25)
            ->assertJsonPath('data.order.items.0.product.notes', 'PRODUCT-NOTES-SECRET');
    }

    public function test_the_product_query_itself_is_unchanged(): void
    {
        $this->secretProduct();
        Sanctum::actingAs($this->makeMember($this->org, ['view_products']));

        $this->gql("{ product(id: {$this->product->id}) { purchase_price notes stock } }")
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('data.product.purchase_price', 7.25)
            ->assertJsonPath('data.product.notes', 'PRODUCT-NOTES-SECRET');
    }
}
