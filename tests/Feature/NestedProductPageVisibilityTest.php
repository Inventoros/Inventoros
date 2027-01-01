<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockTransfer;
use App\Models\Inventory\Supplier;
use App\Models\Order\Order;
use App\Models\Order\ReturnOrder;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * The supplier, purchase order, transfer, stock adjustment and return pages
 * and the stock movement report name their products (id, name, sku) for
 * users without view_products, as the API does (#526).
 */
final class NestedProductPageVisibilityTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private const SECRET = 'PRODUCT-NOTES-SECRET';

    private Organization $org;

    private User $admin;

    private Product $product;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        $this->markInstalled();
        $this->withoutVite();

        $this->org = $this->makeOrganization('Acme');
        $this->admin = $this->makeAdmin($this->org);
        $this->product = $this->makeProduct($this->org, ['stock' => 40, 'purchase_price' => 7.25, 'price' => 20, 'notes' => self::SECRET]);

        $this->actingAs($this->admin);
        $this->order = app(OrderService::class)->create([
            'customer_name' => 'Buyer', 'status' => 'delivered', 'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->product->id, 'quantity' => 4, 'unit_price' => 10]],
        ], $this->admin);
        auth()->forgetGuards();
    }

    private function assertNamed(TestResponse $response, string $path): void
    {
        $response->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where("{$path}.id", $this->product->id)
                ->where("{$path}.sku", $this->product->sku)
                ->missing("{$path}.purchase_price")
                ->missing("{$path}.notes")
                ->missing("{$path}.stock"))
            ->assertDontSee(self::SECRET, false);
    }

    private function purchaseOrder(): PurchaseOrder
    {
        $supplier = Supplier::create(['organization_id' => $this->org->id, 'name' => 'Acme Supply', 'is_active' => true]);
        $supplier->products()->attach($this->product->id, ['cost_price' => 7.25, 'supplier_sku' => 'SUP-1']);
        $po = PurchaseOrder::create([
            'organization_id' => $this->org->id, 'supplier_id' => $supplier->id, 'po_number' => 'PO-NP-1',
            'status' => 'sent', 'order_date' => now()->toDateString(), 'subtotal' => 10, 'tax' => 0, 'total' => 10, 'currency' => 'USD',
        ]);
        $po->items()->create([
            'product_id' => $this->product->id, 'product_name' => $this->product->name, 'quantity_ordered' => 1,
            'quantity_received' => 0, 'unit_cost' => 10, 'subtotal' => 10, 'tax' => 0, 'total' => 10,
        ]);

        return $po;
    }

    public function test_the_supplier_page_names_products_and_keeps_the_supplier_terms(): void
    {
        $supplierId = $this->purchaseOrder()->supplier_id;

        $response = $this->actingAs($this->makeMember($this->org, ['view_suppliers']))->get(route('suppliers.show', $supplierId));
        $this->assertNamed($response, 'supplier.products.0');
        $response->assertInertia(fn (Assert $page) => $page->where('supplier.products.0.pivot.supplier_sku', 'SUP-1'));
    }

    public function test_purchase_order_pages_name_products(): void
    {
        $po = $this->purchaseOrder();
        $user = $this->makeMember($this->org, ['view_purchase_orders', 'receive_purchase_orders']);

        $this->assertNamed($this->actingAs($user)->get(route('purchase-orders.show', $po)), 'purchaseOrder.items.0.product');
        $this->assertNamed($this->actingAs($user)->get(route('purchase-orders.receive', $po)), 'purchaseOrder.items.0.product');
    }

    public function test_stock_adjustment_pages_and_the_movement_report_name_products(): void
    {
        $adjustment = StockAdjustment::where('product_id', $this->product->id)->firstOrFail();
        $user = $this->makeMember($this->org, ['manage_stock', 'view_reports']);

        $this->assertNamed($this->actingAs($user)->get(route('stock-adjustments.index')), 'adjustments.data.0.product');
        $this->assertNamed($this->actingAs($user)->get(route('stock-adjustments.show', $adjustment)), 'adjustment.product');
        $this->assertNamed($this->actingAs($user)->get(route('reports.stock-movement')), 'adjustments.data.0.product');
    }

    public function test_transfer_and_return_pages_name_products(): void
    {
        $from = $this->makeLocation($this->org, 'From');
        $to = $this->makeLocation($this->org, 'To');
        $transfer = StockTransfer::create([
            'organization_id' => $this->org->id, 'transfer_number' => 'ST-NP-1', 'from_location_id' => $from->id,
            'to_location_id' => $to->id, 'transferred_by' => $this->admin->id, 'status' => 'pending',
        ]);
        $transfer->items()->create(['product_id' => $this->product->id, 'quantity' => 1]);
        $return = ReturnOrder::create([
            'organization_id' => $this->org->id, 'order_id' => $this->order->id, 'return_number' => 'RMA-NP-1',
            'type' => 'return', 'status' => 'pending', 'reason' => 'x', 'refund_amount' => 0,
        ]);
        $return->items()->create([
            'order_item_id' => $this->order->items()->firstOrFail()->id, 'product_id' => $this->product->id,
            'quantity' => 1, 'refund_amount' => 0, 'condition' => 'new', 'restock' => true,
        ]);
        $user = $this->makeMember($this->org, ['transfer_stock', 'manage_returns']);

        $this->assertNamed($this->actingAs($user)->get(route('stock-transfers.show', $transfer)), 'transfer.items.0.product');
        $response = $this->actingAs($user)->get(route('returns.show', $return));
        $this->assertNamed($response, 'returnOrder.items.0.product');
        // The order's other lines are not sent with the return at all.
        $response->assertInertia(fn (Assert $page) => $page->missing('returnOrder.order.items'));
        $this->assertNamed($this->actingAs($user)->get(route('returns.create', ['order_id' => $this->order->id])), 'order.items.0.product');
    }

    public function test_products_stay_whole_with_view_products(): void
    {
        $po = $this->purchaseOrder();

        $this->actingAs($this->makeMember($this->org, ['view_purchase_orders', 'view_products']))
            ->get(route('purchase-orders.show', $po))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.items.0.product.notes', self::SECRET));
    }
}
