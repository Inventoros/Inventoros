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
 * An order's date is a timestamp column (1970-01-02 to 2038-01-18) and its
 * address and notes are TEXT (16,000 characters fit on MySQL). Values past
 * that are a validation error on REST and MCP, as on the web form, rather
 * than a database error on MySQL and MariaDB.
 */
class OrderColumnBoundsApiTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    public function test_dates_and_texts_the_columns_cannot_hold_are_refused(): void
    {
        $this->markInstalled();
        $organization = $this->makeOrganization('Acme');
        $admin = $this->makeAdmin($organization);
        $product = $this->makeProduct($organization, ['sku' => 'BOLT', 'stock' => 100]);
        Sanctum::actingAs($admin, ['*']);
        $order = ['customer_name' => 'C', 'items' => [['product_id' => $product->id, 'quantity' => 1]]];
        $long = str_repeat('a', 16001);

        $this->postJson('/api/v1/orders', $order + ['order_date' => '2205-03-01'])
            ->assertStatus(422)->assertJsonValidationErrors('order_date');
        $this->postJson('/api/v1/orders', $order + ['notes' => $long, 'customer_address' => $long])
            ->assertStatus(422)->assertJsonValidationErrors(['notes', 'customer_address']);
        $this->assertSame(0, Order::count());

        $id = $this->postJson('/api/v1/orders', $order + ['order_date' => '2030-01-01', 'notes' => str_repeat('a', 16000)])
            ->assertStatus(201)->json('data.id');
        $this->putJson("/api/v1/orders/{$id}", ['notes' => $long, 'customer_address' => $long])
            ->assertStatus(422)->assertJsonValidationErrors(['notes', 'customer_address']);

        InventorosServer::actingAs($admin)
            ->tool(CreateOrderTool::class, $order + ['order_date' => '2205-03-01'])
            ->assertHasErrors(['order date']);
        $this->assertSame(1, Order::count());
    }
}
