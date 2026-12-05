<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\Supplier;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\Purchasing\PurchaseOrderItem;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CheckReorderPointsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $organization;
    protected Organization $otherOrganization;
    protected User $admin;
    protected Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        $this->organization = Organization::create([
            'name' => 'Test Organization',
            'email' => 'test@organization.com',
            'phone' => '123-456-7890',
            'address' => '123 Test St',
            'currency' => 'USD',
            'timezone' => 'UTC',
        ]);

        $this->otherOrganization = Organization::create([
            'name' => 'Other Organization',
            'email' => 'other@organization.com',
            'phone' => '987-654-3210',
            'address' => '456 Other St',
            'currency' => 'USD',
            'timezone' => 'UTC',
        ]);

        Role::firstOrCreate(
            ['slug' => 'system-administrator'],
            [
                'name' => 'Administrator',
                'description' => 'Full system access',
                'is_system' => true,
                'permissions' => ['view_products', 'create_products', 'edit_products', 'delete_products'],
            ]
        );

        $this->admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
            'role' => 'admin',
        ]);

        $this->supplier = Supplier::create([
            'organization_id' => $this->organization->id,
            'name' => 'Test Supplier',
            'code' => 'SUP-0001',
            'email' => 'supplier@test.com',
            'is_active' => true,
        ]);
    }

    #[Test]
    public function it_creates_purchase_orders_when_stock_is_below_reorder_point(): void
    {
        $product = Product::create([
            'organization_id' => $this->organization->id,
            'name' => 'Low Stock Product',
            'sku' => 'LSP-001',
            'price' => 10.00,
            'stock' => 5,
            'min_stock' => 10,
            'reorder_point' => 10,
            'reorder_quantity' => 50,
            'is_active' => true,
        ]);

        // Attach supplier as primary
        $product->suppliers()->attach($this->supplier->id, [
            'cost_price' => 5.00,
            'is_primary' => true,
        ]);

        $this->artisan('inventory:check-reorder-points')
            ->assertExitCode(0);

        // Should have created a PO
        $po = PurchaseOrder::where('organization_id', $this->organization->id)
            ->where('supplier_id', $this->supplier->id)
            ->where('status', 'draft')
            ->first();

        $this->assertNotNull($po);
        $this->assertStringContainsString('Auto-generated reorder', $po->notes);

        // Should have the product as an item
        $item = $po->items()->where('product_id', $product->id)->first();
        $this->assertNotNull($item);
        $this->assertEquals(50, $item->quantity_ordered);
    }

    #[Test]
    public function it_skips_products_with_existing_pending_purchase_orders(): void
    {
        $product = Product::create([
            'organization_id' => $this->organization->id,
            'name' => 'Already Ordered Product',
            'sku' => 'AOP-001',
            'price' => 10.00,
            'stock' => 3,
            'min_stock' => 10,
            'reorder_point' => 10,
            'reorder_quantity' => 50,
            'is_active' => true,
        ]);

        $product->suppliers()->attach($this->supplier->id, [
            'cost_price' => 5.00,
            'is_primary' => true,
        ]);

        // Create an existing draft PO with this product
        $existingPO = PurchaseOrder::create([
            'organization_id' => $this->organization->id,
            'supplier_id' => $this->supplier->id,
            'po_number' => PurchaseOrder::generatePONumber($this->organization->id),
            'status' => 'draft',
            'subtotal' => 250.00,
            'tax' => 0,
            'shipping' => 0,
            'total' => 250.00,
            'order_date' => now(),
        ]);

        PurchaseOrderItem::create([
            'purchase_order_id' => $existingPO->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'quantity_ordered' => 50,
            'quantity_received' => 0,
            'unit_cost' => 5.00,
            'subtotal' => 250.00,
            'tax' => 0,
            'total' => 250.00,
        ]);

        $this->artisan('inventory:check-reorder-points')
            ->assertExitCode(0);

        // Should NOT have created a new PO
        $poCount = PurchaseOrder::where('organization_id', $this->organization->id)->count();
        $this->assertEquals(1, $poCount);
    }

    #[Test]
    public function it_also_skips_products_with_sent_purchase_orders(): void
    {
        $product = Product::create([
            'organization_id' => $this->organization->id,
            'name' => 'Sent Order Product',
            'sku' => 'SOP-001',
            'price' => 10.00,
            'stock' => 3,
            'min_stock' => 10,
            'reorder_point' => 10,
            'reorder_quantity' => 50,
            'is_active' => true,
        ]);

        $product->suppliers()->attach($this->supplier->id, [
            'cost_price' => 5.00,
            'is_primary' => true,
        ]);

        // Create an existing sent PO with this product
        $existingPO = PurchaseOrder::create([
            'organization_id' => $this->organization->id,
            'supplier_id' => $this->supplier->id,
            'po_number' => PurchaseOrder::generatePONumber($this->organization->id),
            'status' => 'sent',
            'subtotal' => 250.00,
            'tax' => 0,
            'shipping' => 0,
            'total' => 250.00,
            'order_date' => now(),
        ]);

        PurchaseOrderItem::create([
            'purchase_order_id' => $existingPO->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'quantity_ordered' => 50,
            'quantity_received' => 0,
            'unit_cost' => 5.00,
            'subtotal' => 250.00,
            'tax' => 0,
            'total' => 250.00,
        ]);

        $this->artisan('inventory:check-reorder-points')
            ->assertExitCode(0);

        // Should NOT have created a new PO
        $poCount = PurchaseOrder::where('organization_id', $this->organization->id)->count();
        $this->assertEquals(1, $poCount);
    }

    #[Test]
    public function it_respects_organization_scoping(): void
    {
        // Product in org 1 - needs reorder
        $product1 = Product::create([
            'organization_id' => $this->organization->id,
            'name' => 'Org1 Product',
            'sku' => 'O1P-001',
            'price' => 10.00,
            'stock' => 3,
            'min_stock' => 10,
            'reorder_point' => 10,
            'reorder_quantity' => 50,
            'is_active' => true,
        ]);

        $product1->suppliers()->attach($this->supplier->id, [
            'cost_price' => 5.00,
            'is_primary' => true,
        ]);

        // Product in org 2 - needs reorder
        $otherSupplier = Supplier::create([
            'organization_id' => $this->otherOrganization->id,
            'name' => 'Other Supplier',
            'code' => 'SUP-0002',
            'email' => 'other-supplier@test.com',
            'is_active' => true,
        ]);

        $product2 = Product::create([
            'organization_id' => $this->otherOrganization->id,
            'name' => 'Org2 Product',
            'sku' => 'O2P-001',
            'price' => 20.00,
            'stock' => 2,
            'min_stock' => 10,
            'reorder_point' => 10,
            'reorder_quantity' => 100,
            'is_active' => true,
        ]);

        $product2->suppliers()->attach($otherSupplier->id, [
            'cost_price' => 10.00,
            'is_primary' => true,
        ]);

        $this->artisan('inventory:check-reorder-points')
            ->assertExitCode(0);

        // Org 1 PO should be scoped to org 1
        $org1POs = PurchaseOrder::where('organization_id', $this->organization->id)->get();
        $this->assertCount(1, $org1POs);
        $this->assertEquals($this->supplier->id, $org1POs->first()->supplier_id);

        // Org 2 PO should be scoped to org 2
        $org2POs = PurchaseOrder::where('organization_id', $this->otherOrganization->id)->get();
        $this->assertCount(1, $org2POs);
        $this->assertEquals($otherSupplier->id, $org2POs->first()->supplier_id);

        // Items should be correct per org
        $org1Item = $org1POs->first()->items()->first();
        $this->assertEquals($product1->id, $org1Item->product_id);
        $this->assertEquals(50, $org1Item->quantity_ordered);

        $org2Item = $org2POs->first()->items()->first();
        $this->assertEquals($product2->id, $org2Item->product_id);
        $this->assertEquals(100, $org2Item->quantity_ordered);
    }

    #[Test]
    public function it_skips_products_without_supplier(): void
    {
        Product::create([
            'organization_id' => $this->organization->id,
            'name' => 'No Supplier Product',
            'sku' => 'NSP-001',
            'price' => 10.00,
            'stock' => 3,
            'min_stock' => 10,
            'reorder_point' => 10,
            'reorder_quantity' => 50,
            'is_active' => true,
        ]);

        $this->artisan('inventory:check-reorder-points')
            ->assertExitCode(0);

        // No PO should be created
        $this->assertEquals(0, PurchaseOrder::count());
    }

    #[Test]
    public function it_skips_products_with_null_reorder_point(): void
    {
        $product = Product::create([
            'organization_id' => $this->organization->id,
            'name' => 'No Reorder Product',
            'sku' => 'NRP-001',
            'price' => 10.00,
            'stock' => 3,
            'min_stock' => 10,
            'reorder_point' => null,
            'reorder_quantity' => null,
            'is_active' => true,
        ]);

        $product->suppliers()->attach($this->supplier->id, [
            'cost_price' => 5.00,
            'is_primary' => true,
        ]);

        $this->artisan('inventory:check-reorder-points')
            ->assertExitCode(0);

        $this->assertEquals(0, PurchaseOrder::count());
    }

    #[Test]
    public function it_skips_products_with_zero_reorder_quantity(): void
    {
        $product = Product::create([
            'organization_id' => $this->organization->id,
            'name' => 'Zero Qty Product',
            'sku' => 'ZQP-001',
            'price' => 10.00,
            'stock' => 3,
            'min_stock' => 10,
            'reorder_point' => 10,
            'reorder_quantity' => 0,
            'is_active' => true,
        ]);

        $product->suppliers()->attach($this->supplier->id, [
            'cost_price' => 5.00,
            'is_primary' => true,
        ]);

        $this->artisan('inventory:check-reorder-points')
            ->assertExitCode(0);

        $this->assertEquals(0, PurchaseOrder::count());
    }

    #[Test]
    public function it_groups_products_by_supplier_into_single_po(): void
    {
        $product1 = Product::create([
            'organization_id' => $this->organization->id,
            'name' => 'Product A',
            'sku' => 'PA-001',
            'price' => 10.00,
            'stock' => 3,
            'min_stock' => 10,
            'reorder_point' => 10,
            'reorder_quantity' => 50,
            'is_active' => true,
        ]);

        $product2 = Product::create([
            'organization_id' => $this->organization->id,
            'name' => 'Product B',
            'sku' => 'PB-001',
            'price' => 20.00,
            'stock' => 1,
            'min_stock' => 5,
            'reorder_point' => 5,
            'reorder_quantity' => 30,
            'is_active' => true,
        ]);

        // Both products have the same primary supplier
        $product1->suppliers()->attach($this->supplier->id, [
            'cost_price' => 5.00,
            'is_primary' => true,
        ]);
        $product2->suppliers()->attach($this->supplier->id, [
            'cost_price' => 10.00,
            'is_primary' => true,
        ]);

        $this->artisan('inventory:check-reorder-points')
            ->assertExitCode(0);

        // Should create only ONE PO for the supplier
        $pos = PurchaseOrder::where('organization_id', $this->organization->id)->get();
        $this->assertCount(1, $pos);

        // PO should have 2 items
        $items = $pos->first()->items;
        $this->assertCount(2, $items);
    }

    #[Test]
    public function it_creates_separate_pos_for_different_suppliers(): void
    {
        $supplier2 = Supplier::create([
            'organization_id' => $this->organization->id,
            'name' => 'Second Supplier',
            'code' => 'SUP-0003',
            'email' => 'supplier2@test.com',
            'is_active' => true,
        ]);

        $product1 = Product::create([
            'organization_id' => $this->organization->id,
            'name' => 'Product A',
            'sku' => 'PA-001',
            'price' => 10.00,
            'stock' => 3,
            'min_stock' => 10,
            'reorder_point' => 10,
            'reorder_quantity' => 50,
            'is_active' => true,
        ]);

        $product2 = Product::create([
            'organization_id' => $this->organization->id,
            'name' => 'Product B',
            'sku' => 'PB-001',
            'price' => 20.00,
            'stock' => 1,
            'min_stock' => 5,
            'reorder_point' => 5,
            'reorder_quantity' => 30,
            'is_active' => true,
        ]);

        $product1->suppliers()->attach($this->supplier->id, [
            'cost_price' => 5.00,
            'is_primary' => true,
        ]);
        $product2->suppliers()->attach($supplier2->id, [
            'cost_price' => 10.00,
            'is_primary' => true,
        ]);

        $this->artisan('inventory:check-reorder-points')
            ->assertExitCode(0);

        // Should create 2 POs (one per supplier)
        $pos = PurchaseOrder::where('organization_id', $this->organization->id)->get();
        $this->assertCount(2, $pos);
    }

    #[Test]
    public function it_does_not_create_po_when_stock_is_above_reorder_point(): void
    {
        $product = Product::create([
            'organization_id' => $this->organization->id,
            'name' => 'Well Stocked Product',
            'sku' => 'WSP-001',
            'price' => 10.00,
            'stock' => 100,
            'min_stock' => 10,
            'reorder_point' => 10,
            'reorder_quantity' => 50,
            'is_active' => true,
        ]);

        $product->suppliers()->attach($this->supplier->id, [
            'cost_price' => 5.00,
            'is_primary' => true,
        ]);

        $this->artisan('inventory:check-reorder-points')
            ->assertExitCode(0);

        $this->assertEquals(0, PurchaseOrder::count());
    }

    #[Test]
    public function it_logs_activity_for_auto_created_purchase_orders(): void
    {
        $product = Product::create([
            'organization_id' => $this->organization->id,
            'name' => 'Log Test Product',
            'sku' => 'LTP-001',
            'price' => 10.00,
            'stock' => 3,
            'min_stock' => 10,
            'reorder_point' => 10,
            'reorder_quantity' => 50,
            'is_active' => true,
        ]);

        $product->suppliers()->attach($this->supplier->id, [
            'cost_price' => 5.00,
            'is_primary' => true,
        ]);

        $this->artisan('inventory:check-reorder-points')
            ->assertExitCode(0);

        // Should have logged activity
        $log = ActivityLog::where('organization_id', $this->organization->id)
            ->where('action', 'auto_reorder')
            ->first();

        $this->assertNotNull($log);
        $this->assertStringContainsString('Auto-generated', $log->description);
    }

    public function test_suppliers_linked_through_the_product_form_produce_draft_purchase_orders(): void
    {
        // End to end: the supplier link is created the way a user creates it
        // (product edit form -> ProductService), not by attaching the pivot.
        $product = Product::create([
            'organization_id' => $this->organization->id,
            'name' => 'Linked Product',
            'sku' => 'LINK-001',
            'price' => 10.00,
            'currency' => 'USD',
            'stock' => 2,
            'min_stock' => 5,
            'reorder_point' => 5,
            'reorder_quantity' => 10,
            'is_active' => true,
        ]);
        $backup = Supplier::create([
            'organization_id' => $this->organization->id,
            'name' => 'Backup Supplier',
            'code' => 'SUP-0009',
            'is_active' => true,
        ]);

        $this->actingAs($this->admin)->put(route('products.update', $product), [
            'name' => 'Linked Product', 'sku' => 'LINK-001', 'price' => 10, 'stock' => 2, 'min_stock' => 5,
            'reorder_point' => 5, 'reorder_quantity' => 10,
            'suppliers' => [
                ['supplier_id' => $backup->id, 'cost_price' => 9.00, 'is_primary' => false],
                ['supplier_id' => $this->supplier->id, 'supplier_sku' => 'TS-LINK', 'cost_price' => 4.25, 'minimum_order_quantity' => 24, 'is_primary' => true],
            ],
        ])->assertSessionHasNoErrors();

        $this->artisan('inventory:check-reorder-points')->assertExitCode(0);

        $po = PurchaseOrder::sole();
        $this->assertSame(PurchaseOrder::STATUS_DRAFT, $po->status);
        $this->assertSame($this->supplier->id, $po->supplier_id);

        $item = $po->items()->sole();
        $this->assertSame($product->id, $item->product_id);
        // Reorder quantity 10 is below the supplier's minimum order of 24.
        $this->assertSame(24, $item->quantity_ordered);
        $this->assertEquals(4.25, (float) $item->unit_cost);
        $this->assertSame('TS-LINK', $item->supplier_sku);
        $this->assertEquals(102.0, (float) $po->total);
    }

    #[Test]
    public function it_skips_run_when_lock_is_already_held(): void
    {
        $product = Product::create([
            'organization_id' => $this->organization->id,
            'name' => 'Low Stock Product',
            'sku' => 'LOCK-001',
            'price' => 10.00,
            'stock' => 5,
            'min_stock' => 10,
            'reorder_point' => 10,
            'reorder_quantity' => 50,
            'is_active' => true,
        ]);
        $product->suppliers()->attach($this->supplier->id, [
            'cost_price' => 5.00,
            'is_primary' => true,
        ]);

        // Simulate a concurrent run holding the cache lock.
        $blocker = Cache::lock('inventory:check-reorder-points', 600);
        $this->assertTrue($blocker->get(), 'Expected to acquire the blocker lock');

        try {
            $this->artisan('inventory:check-reorder-points')
                ->expectsOutputToContain('Another reorder check is already running')
                ->assertExitCode(0);

            // No PO should have been created because the command short-circuited.
            $this->assertSame(0, PurchaseOrder::count());
        } finally {
            $blocker->release();
        }
    }

    #[Test]
    public function it_does_not_buy_inactive_products(): void
    {
        $this->dueProduct($this->organization, $this->supplier, ['sku' => 'OFF', 'is_active' => false]);
        $active = $this->dueProduct($this->organization, $this->supplier, ['sku' => 'ON']);

        $this->artisan('inventory:check-reorder-points')->assertExitCode(0);

        $this->assertSame([$active->id], PurchaseOrderItem::pluck('product_id')->all());
    }

    #[Test]
    public function it_does_not_run_for_inactive_organizations(): void
    {
        $supplier = Supplier::create(['organization_id' => $this->otherOrganization->id, 'name' => 'Other supplier', 'is_active' => true]);
        $this->dueProduct($this->otherOrganization, $supplier);
        $this->otherOrganization->update(['is_active' => false]);
        $this->dueProduct($this->organization, $this->supplier);

        $this->artisan('inventory:check-reorder-points')->assertExitCode(0);

        $this->assertSame([$this->organization->id], PurchaseOrder::pluck('organization_id')->all());
    }

    #[Test]
    public function the_dashboard_does_not_suggest_reordering_inactive_products(): void
    {
        $this->dueProduct($this->organization, $this->supplier, ['sku' => 'OFF', 'is_active' => false]);
        $active = $this->dueProduct($this->organization, $this->supplier, ['sku' => 'ON']);

        $this->withoutVite()->actingAs($this->admin)->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->has('reorderSuggestions', 1)
                ->where('reorderSuggestions.0.id', $active->id));
    }

    private function dueProduct(Organization $organization, Supplier $supplier, array $attributes = []): Product
    {
        $product = Product::create($attributes + [
            'organization_id' => $organization->id, 'name' => 'Due', 'sku' => 'DUE-'.uniqid(), 'price' => 10, 'stock' => 0,
            'min_stock' => 0, 'reorder_point' => 5, 'reorder_quantity' => 10, 'is_active' => true,
        ]);
        $product->suppliers()->attach($supplier->id, ['cost_price' => 5, 'is_primary' => true]);

        return $product;
    }
}
