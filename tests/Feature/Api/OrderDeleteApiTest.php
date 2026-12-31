<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Fulfillment\Models\ShipmentItem;
use App\Models\Order\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * DELETE /api/v1/orders/{order} follows the web delete: the order's
 * warehouse is checked even when nothing is restocked, and the order is
 * soft-deleted with its lines kept.
 */
class OrderDeleteApiTest extends TestCase
{
    use RefreshDatabase, WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWarehouseAccess();
        $role = $this->restricted->roles()->firstOrFail();
        $role->update(['permissions' => array_merge($this->stockPermissions, ['view_orders', 'delete_orders'])]);
        $this->restricted->unsetRelation('roles');
    }

    private function order(string $status, ?int $warehouseId): Order
    {
        return Order::create([
            'organization_id' => $this->organization->id,
            'warehouse_id' => $warehouseId,
            'order_number' => 'ORD-'.uniqid(),
            'customer_name' => 'Delete Test',
            'status' => $status,
            'subtotal' => 0,
            'total' => 0,
        ]);
    }

    public function test_a_shipped_order_of_another_warehouse_cannot_be_deleted(): void
    {
        // Shipped and cancelled orders restock nothing, so the restock's
        // warehouse check never ran and the delete went through.
        $shipped = $this->order('shipped', $this->warehouseB->id);
        $cancelled = $this->order('cancelled', $this->warehouseB->id);
        Sanctum::actingAs($this->restricted, ['*']);

        $this->deleteJson("/api/v1/orders/{$shipped->id}")->assertForbidden();
        $this->deleteJson("/api/v1/orders/{$cancelled->id}")->assertForbidden();

        $this->assertNotSoftDeleted($shipped);
        $this->assertNotSoftDeleted($cancelled);
    }

    public function test_orders_of_the_users_warehouse_or_of_none_can_be_deleted(): void
    {
        $own = $this->order('shipped', $this->warehouseA->id);
        $unbound = $this->order('cancelled', null);
        Sanctum::actingAs($this->restricted, ['*']);

        $this->deleteJson("/api/v1/orders/{$own->id}")->assertOk();
        $this->deleteJson("/api/v1/orders/{$unbound->id}")->assertOk();

        $this->assertSoftDeleted($own);
        $this->assertSoftDeleted($unbound);
    }

    public function test_deleting_keeps_the_order_lines_and_their_shipment_lines(): void
    {
        // The REST delete used to hard-delete the lines, which cascaded to
        // the shipment lines and batch allocations and unlinked sold serials;
        // the web delete keeps them with the soft-deleted order.
        $order = $this->order('shipped', $this->warehouseA->id);
        $line = $order->items()->create([
            'product_id' => $this->productA->id,
            'product_name' => $this->productA->name,
            'sku' => $this->productA->sku,
            'quantity' => 2,
            'unit_price' => 10,
            'subtotal' => 20,
            'tax' => 0,
            'total' => 20,
        ]);
        $shipment = Shipment::create(['organization_id' => $this->organization->id, 'order_id' => $order->id, 'status' => 'delivered', 'carrier' => 'manual']);
        ShipmentItem::create(['shipment_id' => $shipment->id, 'order_item_id' => $line->id, 'quantity' => 2]);
        Sanctum::actingAs($this->admin, ['*']);

        $this->deleteJson("/api/v1/orders/{$order->id}")->assertOk();

        $this->assertSoftDeleted($order);
        $this->assertDatabaseHas('order_items', ['id' => $line->id]);
        $this->assertDatabaseHas('shipment_items', ['shipment_id' => $shipment->id, 'order_item_id' => $line->id]);
    }
}
