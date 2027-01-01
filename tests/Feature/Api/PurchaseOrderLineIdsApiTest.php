<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\Supplier;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\Purchasing\PurchaseOrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * A REST purchase order edit or receipt names lines by id. Only the lines of
 * the purchase order in the URL are accepted, as on the web form and in MCP.
 */
class PurchaseOrderLineIdsApiTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $organization;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->markInstalled();
        $this->organization = $this->makeOrganization('Acme');
        $this->product = $this->makeProduct($this->organization, ['sku' => 'BOLT']);
        Sanctum::actingAs($this->makeAdmin($this->organization), ['*']);
    }

    private function purchaseOrder(Organization $organization, Product $product, string $status): PurchaseOrder
    {
        $supplier = Supplier::create(['organization_id' => $organization->id, 'name' => 'Supplier '.$organization->id, 'is_active' => true]);
        $po = PurchaseOrder::create([
            'organization_id' => $organization->id, 'supplier_id' => $supplier->id, 'po_number' => 'PO-'.uniqid(),
            'status' => $status, 'order_date' => now(), 'subtotal' => 5, 'tax' => 0,
            'shipping' => 0, 'total' => 5, 'currency' => 'USD',
        ]);
        $po->items()->create([
            'product_id' => $product->id, 'product_name' => $product->name, 'sku' => $product->sku, 'quantity_ordered' => 5,
            'quantity_received' => 0, 'unit_cost' => 1, 'subtotal' => 5, 'tax' => 0, 'total' => 5,
        ]);

        return $po;
    }

    /** A line on another organization's purchase order. */
    private function foreignLine(): PurchaseOrderItem
    {
        $other = $this->makeOrganization('Other');

        return $this->purchaseOrder($other, $this->makeProduct($other, ['sku' => 'NUT']), 'sent')->items()->firstOrFail();
    }

    public function test_an_edit_refuses_a_line_of_another_purchase_order(): void
    {
        $po = $this->purchaseOrder($this->organization, $this->product, 'draft');
        $own = $po->items()->firstOrFail();

        $this->putJson("/api/v1/purchase-orders/{$po->id}", [
            'items' => [['id' => $this->foreignLine()->id, 'product_id' => $this->product->id, 'quantity' => 3, 'unit_cost' => '1.00']],
        ])->assertStatus(422)->assertJsonValidationErrors('items.0.id');

        // The line was not replaced by a new one.
        $this->assertSame([$own->id], $po->items()->pluck('id')->all());
        $this->assertSame(5, (int) $own->fresh()->quantity_ordered);
    }

    public function test_a_receipt_refuses_a_line_of_another_purchase_order(): void
    {
        $po = $this->purchaseOrder($this->organization, $this->product, 'sent');
        $foreign = $this->foreignLine();

        $this->postJson("/api/v1/purchase-orders/{$po->id}/receive", [
            'items' => [['id' => $foreign->id, 'quantity_to_receive' => 5]],
        ])->assertStatus(422)->assertJsonValidationErrors('items.0.id');

        $this->assertSame(0, (int) $foreign->fresh()->quantity_received);
    }

    public function test_the_own_lines_are_still_accepted(): void
    {
        $po = $this->purchaseOrder($this->organization, $this->product, 'sent');
        $own = $po->items()->firstOrFail();

        $this->postJson("/api/v1/purchase-orders/{$po->id}/receive", [
            'items' => [['id' => $own->id, 'quantity_to_receive' => 2]],
        ])->assertOk();

        $this->assertSame(2, (int) $own->fresh()->quantity_received);
    }
}
