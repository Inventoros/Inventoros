<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Inventory\Supplier;
use App\Models\Inventory\WorkOrder;
use App\Models\Order\Order;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\Documents\DocumentPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The date printed on a purchase order or an invoice is the organization's
 * day, not the server's.
 */
final class DocumentPdfDateTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');
        // Auckland is 13 hours ahead of UTC on 31 December.
        $this->org = Organization::create(['name' => 'Kiwi', 'email' => 'k@kiwi.test', 'currency' => 'NZD', 'timezone' => 'Pacific/Auckland']);
        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@kiwi.test', 'password' => bcrypt('password'),
            'organization_id' => $this->org->id, 'role' => 'admin',
        ]);
        $this->travelTo(Carbon::parse('2026-12-31 20:00:00', 'UTC'));
    }

    public function test_a_purchase_order_is_dated_on_the_organizations_day(): void
    {
        $supplier = Supplier::create(['organization_id' => $this->org->id, 'name' => 'Acme', 'is_active' => true]);
        $po = PurchaseOrder::create([
            'organization_id' => $this->org->id, 'supplier_id' => $supplier->id, 'created_by' => $this->admin->id,
            'po_number' => 'PO-1', 'status' => PurchaseOrder::STATUS_DRAFT, 'order_date' => '2027-01-01',
            'subtotal' => 0, 'tax' => 0, 'shipping' => 0, 'total' => 0, 'currency' => 'NZD',
        ]);

        $this->assertSame('January 1, 2027', app(DocumentPdfService::class)->purchaseOrderViewData($po)['generatedDate']);
    }

    public function test_an_invoice_is_dated_on_the_organizations_day(): void
    {
        $order = Order::create([
            'organization_id' => $this->org->id, 'created_by' => $this->admin->id, 'order_number' => 'ORD-1',
            'customer_name' => 'Customer', 'status' => 'pending', 'subtotal' => 0, 'tax' => 0, 'total' => 0,
            'currency' => 'NZD', 'order_date' => '2027-01-01',
        ]);

        $this->assertSame('January 1, 2027', app(DocumentPdfService::class)->orderInvoiceViewData($order)['generatedDate']);
    }

    public function test_purchase_and_work_order_numbers_carry_the_organizations_day(): void
    {
        $this->assertStringStartsWith('PO-20270101-', PurchaseOrder::generatePONumber($this->org->id));
        $this->assertStringStartsWith('WO-20270101-', WorkOrder::generateWorkOrderNumber($this->org->id));
    }
}
