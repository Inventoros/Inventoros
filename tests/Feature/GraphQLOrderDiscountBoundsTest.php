<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Order\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * Order and line discount values are capped at 99,999,999 on REST and MCP;
 * GraphQL took any size, which a decimal(12, 2) column cannot hold on MySQL
 * or PostgreSQL.
 */
final class GraphQLOrderDiscountBoundsTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    public function test_create_and_update_order_refuse_a_discount_past_the_rest_cap(): void
    {
        $this->markInstalled();
        $org = $this->makeOrganization('Acme');
        $product = $this->makeProduct($org);
        Sanctum::actingAs($this->makeAdmin($org), ['*']);

        $orderLevel = $this->postJson('/graphql', ['query' => "mutation { createOrder(customer_name: \"Big\", discount_type: \"fixed\", discount_value: 100000000, items: [{ product_id: {$product->id}, quantity: 1 }]) { id } }"]);
        $this->assertSame('validation', $orderLevel->json('errors.0.message'));
        $this->assertArrayHasKey('discount_value', $orderLevel->json('errors.0.extensions.validation'));

        $lineLevel = $this->postJson('/graphql', ['query' => "mutation { createOrder(customer_name: \"Big\", items: [{ product_id: {$product->id}, quantity: 1, discount_type: \"fixed\", discount_value: 100000000 }]) { id } }"]);
        $this->assertSame('validation', $lineLevel->json('errors.0.message'));
        $this->assertArrayHasKey('items.0.discount_value', $lineLevel->json('errors.0.extensions.validation'));

        $this->assertSame(0, Order::count());

        $created = $this->postJson('/graphql', ['query' => "mutation { createOrder(customer_name: \"Fine\", items: [{ product_id: {$product->id}, quantity: 1 }]) { id } }"]);
        $id = $created->json('data.createOrder.id');
        $this->assertNotNull($id);

        $update = $this->postJson('/graphql', ['query' => "mutation { updateOrder(id: {$id}, discount_type: \"fixed\", discount_value: 100000000) { id } }"]);
        $this->assertSame('validation', $update->json('errors.0.message'));
        $this->assertArrayHasKey('discount_value', $update->json('errors.0.extensions.validation'));
        $this->assertNull(Order::find($id)->discount_value);
    }
}
