<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Mcp\Servers\InventorosServer;
use App\Mcp\Tools\CreateOrderTool;
use App\Mcp\Tools\CreatePurchaseOrderTool;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * A deleted product named in a request body is a 422 on that field, like
 * another organization's id. It used to be added as a kit component, or
 * fail later as a 404 (purchase orders, work orders, stock adjustments) or
 * a 500 (orders, and an internal error over GraphQL).
 */
class DeletedProductInApiBodyTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private User $admin;

    private Product $deleted;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        $this->org = $this->makeOrganization('Acme');
        $this->admin = $this->makeAdmin($this->org);
        $this->deleted = $this->makeProduct($this->org, ['sku' => 'GONE-1']);
        $this->deleted->delete();
    }

    public function test_rest_bodies_refuse_a_deleted_product(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $kit = $this->makeProduct($this->org, ['type' => 'kit', 'stock' => 0]);
        $supplier = Supplier::create(['organization_id' => $this->org->id, 'name' => 'Bolt Supply', 'is_active' => true]);

        $this->postJson('/api/v1/orders', ['customer_name' => 'Ann', 'items' => [['product_id' => $this->deleted->id, 'quantity' => 1]]])
            ->assertStatus(422)->assertJsonValidationErrors('items.0.product_id');

        $this->postJson('/api/v1/purchase-orders', [
            'supplier_id' => $supplier->id, 'order_date' => now()->toDateString(), 'currency' => 'USD',
            'items' => [['product_id' => $this->deleted->id, 'quantity' => 1, 'unit_cost' => 1]],
        ])->assertStatus(422)->assertJsonValidationErrors('items.0.product_id');

        $this->postJson("/api/v1/products/{$kit->id}/components", ['component_product_id' => $this->deleted->id, 'quantity' => 1])
            ->assertStatus(422)->assertJsonValidationErrors('component_product_id');

        $this->postJson('/api/v1/work-orders', ['product_id' => $this->deleted->id, 'quantity' => 1])
            ->assertStatus(422)->assertJsonValidationErrors('product_id');

        $this->postJson('/api/v1/stock-adjustments', ['product_id' => $this->deleted->id, 'quantity' => 1, 'type' => 'manual'])
            ->assertStatus(422)->assertJsonValidationErrors('product_id');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('purchase_orders', 0);
        $this->assertDatabaseCount('product_components', 0);
        $this->assertDatabaseCount('work_orders', 0);
    }

    public function test_graphql_refuses_a_deleted_product(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $order = $this->postJson('/graphql', ['query' => "mutation { createOrder(customer_name: \"Ann\", items: [{ product_id: {$this->deleted->id}, quantity: 1 }]) { id } }"]);
        $this->assertSame('validation', $order->json('errors.0.message'));
        $this->assertArrayHasKey('items.0.product_id', $order->json('errors.0.extensions.validation'));

        $adjustment = $this->postJson('/graphql', ['query' => "mutation { createStockAdjustment(product_id: {$this->deleted->id}, quantity: 1, type: \"manual\") { id } }"]);
        $this->assertSame('validation', $adjustment->json('errors.0.message'));
        $this->assertArrayHasKey('product_id', $adjustment->json('errors.0.extensions.validation'));

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_mcp_refuses_a_deleted_product(): void
    {
        $supplier = Supplier::create(['organization_id' => $this->org->id, 'name' => 'Bolt Supply', 'is_active' => true]);

        InventorosServer::actingAs($this->admin)
            ->tool(CreateOrderTool::class, ['customer_name' => 'Ann', 'items' => [['product_id' => $this->deleted->id, 'quantity' => 1]]])
            ->assertHasErrors(['The selected product is invalid.']);

        InventorosServer::actingAs($this->admin)
            ->tool(CreatePurchaseOrderTool::class, ['supplier_id' => $supplier->id, 'items' => [['product_id' => $this->deleted->id, 'quantity' => 1, 'unit_cost' => 1]]])
            ->assertHasErrors(['The selected product is invalid.']);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('purchase_orders', 0);
    }
}
