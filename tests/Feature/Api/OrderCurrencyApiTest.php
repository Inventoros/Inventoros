<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Mcp\Servers\InventorosServer;
use App\Mcp\Tools\CreateOrderTool;
use App\Models\Order\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * An order is placed in a currency the web order form offers (a configured
 * one or the organization's), stored in capitals, on REST, GraphQL and MCP.
 */
class OrderCurrencyApiTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    public function test_an_unknown_currency_is_refused_and_a_known_one_is_stored_in_capitals(): void
    {
        $this->markInstalled();
        $organization = $this->makeOrganization('Acme');
        $admin = $this->makeAdmin($organization);
        $product = $this->makeProduct($organization, ['sku' => 'BOLT', 'stock' => 100]);
        Sanctum::actingAs($admin, ['*']);
        $order = fn (string $currency) => [
            'customer_name' => 'C', 'currency' => $currency,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 5]],
        ];

        $this->postJson('/api/v1/orders', $order('Z1'))->assertStatus(422)->assertJsonValidationErrors('currency');

        $graphql = $this->postJson('/graphql', ['query' => "mutation { createOrder(customer_name: \"C\", currency: \"Z1\", items: [{ product_id: {$product->id}, quantity: 1, unit_price: 5 }]) { id } }"]);
        $this->assertSame('validation', $graphql->json('errors.0.message'));
        $this->assertArrayHasKey('currency', $graphql->json('errors.0.extensions.validation'));

        InventorosServer::actingAs($admin)->tool(CreateOrderTool::class, $order('Z1'))->assertHasErrors(['currency']);
        $this->assertSame(0, Order::count());

        $id = $this->postJson('/api/v1/orders', $order(' eur'))->assertStatus(201)->json('data.id');
        $this->assertSame('EUR', Order::findOrFail($id)->currency);

        $this->postJson('/graphql', ['query' => "mutation { createOrder(customer_name: \"C\", currency: \"Eur\", items: [{ product_id: {$product->id}, quantity: 1, unit_price: 5 }]) { id currency } }"])
            ->assertJsonPath('data.createOrder.currency', 'EUR');

        InventorosServer::actingAs($admin)->tool(CreateOrderTool::class, $order('eur'))->assertHasNoErrors();
        $this->assertSame(['EUR'], Order::query()->distinct()->pluck('currency')->all());
    }
}
