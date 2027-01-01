<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Mcp\Servers\InventorosServer;
use App\Mcp\Tools\CreatePurchaseOrderTool;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\Supplier;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * A purchase order's currency is a supported code (or the organization's),
 * stored in capitals, on REST, GraphQL and MCP as on the web form.
 */
class PurchaseOrderCurrencyApiTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $organization;

    private User $admin;

    private Product $product;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->markInstalled();
        $this->organization = $this->makeOrganization('Acme');
        $this->admin = $this->makeAdmin($this->organization);
        $this->product = $this->makeProduct($this->organization, ['sku' => 'BOLT']);
        $this->supplier = Supplier::create(['organization_id' => $this->organization->id, 'name' => 'Supplier', 'is_active' => true]);
        Sanctum::actingAs($this->admin, ['*']);
    }

    /** @return array<string, mixed> */
    private function payload(string $currency): array
    {
        return [
            'supplier_id' => $this->supplier->id,
            'order_date' => now()->toDateString(),
            'currency' => $currency,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_cost' => 1]],
        ];
    }

    public function test_rest_refuses_an_unknown_currency_and_stores_capitals(): void
    {
        $this->postJson('/api/v1/purchase-orders', $this->payload('Z1'))
            ->assertStatus(422)->assertJsonValidationErrors('currency');
        $this->assertSame(0, PurchaseOrder::count());

        $id = $this->postJson('/api/v1/purchase-orders', $this->payload('usd'))->assertStatus(201)->json('data.id');
        $this->assertSame('USD', PurchaseOrder::findOrFail($id)->currency);

        $this->putJson("/api/v1/purchase-orders/{$id}", ['currency' => 'Z1'])
            ->assertStatus(422)->assertJsonValidationErrors('currency');
        $this->assertSame('USD', PurchaseOrder::findOrFail($id)->currency);
    }

    public function test_graphql_refuses_an_unknown_currency(): void
    {
        $query = sprintf(
            'mutation { createPurchaseOrder(supplier_id: %d, order_date: "%s", currency: "Z1", items: [{ product_id: %d, quantity: 1, unit_cost: 1 }]) { id } }',
            $this->supplier->id, now()->toDateString(), $this->product->id,
        );

        $response = $this->postJson('/graphql', ['query' => $query]);

        $this->assertSame('validation', $response->json('errors.0.message'));
        $this->assertArrayHasKey('currency', $response->json('errors.0.extensions.validation'));
        $this->assertSame(0, PurchaseOrder::count());
    }

    public function test_mcp_refuses_an_unknown_currency_and_stores_capitals(): void
    {
        InventorosServer::actingAs($this->admin)
            ->tool(CreatePurchaseOrderTool::class, $this->payload('Z1'))
            ->assertHasErrors(['currency']);
        $this->assertSame(0, PurchaseOrder::count());

        InventorosServer::actingAs($this->admin)
            ->tool(CreatePurchaseOrderTool::class, $this->payload('usd'))
            ->assertHasNoErrors();
        $this->assertSame('USD', PurchaseOrder::query()->value('currency'));
    }

    public function test_the_suppliers_own_currency_is_accepted_on_every_surface(): void
    {
        // CZK is a real code outside config/currencies.php, set on the supplier.
        $this->supplier->forceFill(['currency' => 'CZK'])->save();

        $id = $this->postJson('/api/v1/purchase-orders', $this->payload('czk'))->assertStatus(201)->json('data.id');
        $this->assertSame('CZK', PurchaseOrder::findOrFail($id)->currency);
        $this->putJson("/api/v1/purchase-orders/{$id}", ['currency' => 'CZK', 'notes' => 'kept'])->assertOk();

        InventorosServer::actingAs($this->admin)
            ->tool(CreatePurchaseOrderTool::class, $this->payload('CZK'))
            ->assertHasNoErrors();

        $query = sprintf(
            'mutation { createPurchaseOrder(supplier_id: %d, order_date: "%s", currency: " Czk", items: [{ product_id: %d, quantity: 1, unit_cost: 1 }]) { id currency } }',
            $this->supplier->id, now()->toDateString(), $this->product->id,
        );
        $this->postJson('/graphql', ['query' => $query])->assertJsonPath('data.createPurchaseOrder.currency', 'CZK');

        // Another real code that neither the configuration, the organization
        // nor the supplier uses is still refused.
        $this->postJson('/api/v1/purchase-orders', $this->payload('TRY'))
            ->assertStatus(422)->assertJsonValidationErrors('currency');
        $this->assertSame(3, PurchaseOrder::count());
    }

    public function test_graphql_accepts_any_capitals_as_rest_and_mcp_do(): void
    {
        $query = sprintf(
            'mutation { createPurchaseOrder(supplier_id: %d, order_date: "%s", currency: "Usd", items: [{ product_id: %d, quantity: 1, unit_cost: 1 }]) { id currency } }',
            $this->supplier->id, now()->toDateString(), $this->product->id,
        );

        $this->postJson('/graphql', ['query' => $query])->assertJsonPath('data.createPurchaseOrder.currency', 'USD');
    }
}
