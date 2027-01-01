<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Mcp\Servers\InventorosServer;
use App\Mcp\Tools\CreatePurchaseOrderTool;
use App\Models\Inventory\Supplier;
use App\Models\Purchasing\PurchaseOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * A purchase order line's quantity is an int column. A larger count is a
 * validation error on REST and MCP, as on the web form, rather than a
 * database error (GraphQL's Int type already stops it).
 */
class PurchaseOrderLineQuantityBoundsApiTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    public function test_a_line_quantity_beyond_the_column_range_is_a_validation_error(): void
    {
        $this->markInstalled();
        $organization = $this->makeOrganization('Acme');
        $admin = $this->makeAdmin($organization);
        $product = $this->makeProduct($organization, ['sku' => 'BOLT']);
        $supplier = Supplier::create(['organization_id' => $organization->id, 'name' => 'Supplier', 'is_active' => true]);
        $header = ['supplier_id' => $supplier->id, 'order_date' => now()->toDateString(), 'currency' => 'USD'];
        $line = ['product_id' => $product->id, 'quantity' => 2147483648, 'unit_cost' => 0];

        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/v1/purchase-orders', $header + ['items' => [$line]])
            ->assertStatus(422)->assertJsonValidationErrors('items.0.quantity');

        $po = PurchaseOrder::create($header + [
            'organization_id' => $organization->id, 'po_number' => 'PO-1', 'status' => 'draft',
            'subtotal' => 0, 'tax' => 0, 'shipping' => 0, 'total' => 0,
        ]);
        $this->putJson("/api/v1/purchase-orders/{$po->id}", ['items' => [$line]])
            ->assertStatus(422)->assertJsonValidationErrors('items.0.quantity');

        InventorosServer::actingAs($admin)
            ->tool(CreatePurchaseOrderTool::class, $header + ['items' => [$line]])
            ->assertHasErrors(['quantity']);

        $this->assertSame(1, PurchaseOrder::count());
        $this->assertSame(0, $po->items()->count());
    }
}
