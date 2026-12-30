<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\InventorosServer;
use App\Mcp\Tools\EmailOrderInvoiceTool;
use App\Mcp\Tools\SendPurchaseOrderTool;
use App\Models\Auth\Organization;
use App\Models\Customer;
use App\Models\CustomerContact;
use App\Models\Inventory\Supplier;
use App\Models\Order\Order;
use App\Models\Purchasing\PurchaseOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * The MCP send tools refuse a recipient without telling the caller which
 * addresses are on file, and do not name the customer record's address a
 * caller without view_customers could not otherwise read.
 */
final class McpRecipientDisclosureTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->markInstalled();
        $this->org = $this->makeOrganization('Acme');
    }

    private function orderForCustomerRecord(): Order
    {
        $customer = Customer::create(['organization_id' => $this->org->id, 'name' => 'Casey Co', 'email' => 'ar@cust.test']);
        CustomerContact::create(['organization_id' => $this->org->id, 'customer_id' => $customer->id, 'name' => 'CFO', 'email' => 'cfo@cust.test']);

        return Order::withoutGlobalScopes()->create([
            'organization_id' => $this->org->id, 'order_number' => 'ORD-'.uniqid(), 'source' => 'manual',
            'customer_id' => $customer->id, 'customer_name' => 'Casey Co', 'customer_email' => null,
            'status' => 'pending', 'subtotal' => 20, 'tax' => 0, 'shipping' => 0, 'total' => 20,
            'currency' => 'USD', 'order_date' => now(),
        ]);
    }

    public function test_invoice_refusal_does_not_list_customer_addresses(): void
    {
        $order = $this->orderForCustomerRecord();
        $processor = $this->makeMember($this->org, ['view_orders', 'edit_orders']);

        InventorosServer::actingAs($processor)
            ->tool(EmailOrderInvoiceTool::class, ['id' => $order->id, 'to' => 'nobody@example.invalid'])
            ->assertHasErrors()
            ->assertDontSee('cfo@cust.test')
            ->assertDontSee('ar@cust.test');

        Mail::assertNothingQueued();
    }

    public function test_purchase_order_refusal_does_not_list_the_supplier_address(): void
    {
        $supplier = Supplier::create(['organization_id' => $this->org->id, 'name' => 'Bolt', 'email' => 'orders@bolt.test', 'is_active' => true]);
        $po = PurchaseOrder::create([
            'organization_id' => $this->org->id, 'supplier_id' => $supplier->id, 'po_number' => 'PO-D-1',
            'status' => 'sent', 'order_date' => now()->toDateString(), 'subtotal' => 10, 'tax' => 0, 'total' => 10, 'currency' => 'USD',
        ]);
        $po->items()->create([
            'product_id' => $this->makeProduct($this->org)->id, 'product_name' => 'Widget', 'quantity_ordered' => 1, 'quantity_received' => 0,
            'unit_cost' => 10, 'subtotal' => 10, 'tax' => 0, 'total' => 10,
        ]);

        InventorosServer::actingAs($this->makeMember($this->org, ['view_purchase_orders', 'edit_purchase_orders']))
            ->tool(SendPurchaseOrderTool::class, ['id' => $po->id, 'to' => 'nobody@example.invalid'])
            ->assertHasErrors()
            ->assertDontSee('orders@bolt.test');

        Mail::assertNothingQueued();
    }

    public function test_invoice_reply_does_not_name_the_customer_record_address_without_view_customers(): void
    {
        $order = $this->orderForCustomerRecord();

        InventorosServer::actingAs($this->makeMember($this->org, ['view_orders', 'edit_orders']))
            ->tool(EmailOrderInvoiceTool::class, ['id' => $order->id])
            ->assertOk()
            ->assertDontSee('ar@cust.test');
    }

    public function test_invoice_reply_names_the_recipient_with_view_customers(): void
    {
        $order = $this->orderForCustomerRecord();

        InventorosServer::actingAs($this->makeMember($this->org, ['view_orders', 'edit_orders', 'view_customers']))
            ->tool(EmailOrderInvoiceTool::class, ['id' => $order->id])
            ->assertOk()
            ->assertSee('ar@cust.test');
    }
}
