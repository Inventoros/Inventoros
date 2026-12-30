<?php

namespace Tests\Feature;

use App\Exceptions\ApprovalException;
use App\Exceptions\InvalidStateException;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductCategory;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\ProductVariant;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockTransfer;
use App\Models\Inventory\StockTransferItem;
use App\Models\Inventory\VariantLocationStock;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\StockTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockTransferControllerTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $stockManager;

    protected User $viewOnlyUser;

    protected Organization $organization;

    protected Product $product;

    protected Product $product2;

    protected ProductCategory $category;

    protected ProductLocation $locationA;

    protected ProductLocation $locationB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        // Mark system as installed
        SystemSetting::set('installed', true, 'boolean');

        // Create test organization
        $this->organization = Organization::create([
            'name' => 'Test Organization',
            'email' => 'test@organization.com',
            'phone' => '123-456-7890',
            'address' => '123 Test St',
            'currency' => 'USD',
            'timezone' => 'UTC',
        ]);

        // Create category
        $this->category = ProductCategory::create([
            'organization_id' => $this->organization->id,
            'name' => 'Test Category',
            'slug' => 'test-category',
            'is_active' => true,
        ]);

        // Create locations
        $this->locationA = ProductLocation::create([
            'organization_id' => $this->organization->id,
            'name' => 'Warehouse A',
            'code' => 'WH-A',
            'is_active' => true,
        ]);

        $this->locationB = ProductLocation::create([
            'organization_id' => $this->organization->id,
            'name' => 'Warehouse B',
            'code' => 'WH-B',
            'is_active' => true,
        ]);

        // Create test products
        $this->product = Product::create([
            'organization_id' => $this->organization->id,
            'sku' => 'TEST-PROD-001',
            'name' => 'Test Product',
            'price' => 99.99,
            'currency' => 'USD',
            'stock' => 100,
            'min_stock' => 10,
            'is_active' => true,
            'category_id' => $this->category->id,
            'location_id' => $this->locationA->id,
        ]);

        $this->product2 = Product::create([
            'organization_id' => $this->organization->id,
            'sku' => 'TEST-PROD-002',
            'name' => 'Test Product 2',
            'price' => 49.99,
            'currency' => 'USD',
            'stock' => 50,
            'min_stock' => 5,
            'is_active' => true,
            'category_id' => $this->category->id,
            'location_id' => $this->locationA->id,
        ]);

        // Create admin user
        $this->admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
            'role' => 'admin',
        ]);

        // Create stock manager
        $this->stockManager = User::create([
            'name' => 'Stock Manager',
            'email' => 'stock@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
            'role' => 'member',
        ]);

        // Create view-only user
        $this->viewOnlyUser = User::create([
            'name' => 'View Only User',
            'email' => 'viewer@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
            'role' => 'member',
        ]);

        $this->createSystemRoles();
    }

    protected function createSystemRoles(): void
    {
        $adminRole = Role::firstOrCreate(
            ['slug' => 'system-administrator'],
            [
                'name' => 'Administrator',
                'description' => 'Full system access',
                'is_system' => true,
                'permissions' => [
                    'view_products',
                    'create_products',
                    'edit_products',
                    'delete_products',
                    'manage_stock',
                    'manage_locations',
                    'transfer_stock',
                ],
            ]
        );

        $stockManagerRole = Role::firstOrCreate(
            ['slug' => 'stock-manager'],
            [
                'name' => 'Stock Manager',
                'description' => 'Stock management access',
                'is_system' => true,
                'permissions' => [
                    'view_products',
                    'manage_stock',
                    'transfer_stock',
                ],
            ]
        );

        $viewerRole = Role::firstOrCreate(
            ['slug' => 'system-viewer'],
            [
                'name' => 'Viewer',
                'description' => 'View only access',
                'is_system' => true,
                'permissions' => ['view_products'],
            ]
        );

        $this->admin->roles()->syncWithoutDetaching([$adminRole->id]);
        $this->stockManager->roles()->syncWithoutDetaching([$stockManagerRole->id]);
        $this->viewOnlyUser->roles()->syncWithoutDetaching([$viewerRole->id]);
    }

    protected function createTransfer(array $overrides = []): StockTransfer
    {
        $transfer = StockTransfer::create(array_merge([
            'organization_id' => $this->organization->id,
            'transfer_number' => StockTransfer::generateTransferNumber($this->organization->id),
            'from_location_id' => $this->locationA->id,
            'to_location_id' => $this->locationB->id,
            'transferred_by' => $this->admin->id,
            'status' => 'pending',
            'notes' => 'Test transfer',
        ], $overrides));

        StockTransferItem::create([
            'stock_transfer_id' => $transfer->id,
            'product_id' => $this->product->id,
            'quantity' => 10,
        ]);

        return $transfer;
    }

    public function test_stale_ship_and_cancel_cannot_reopen_or_erase_a_completed_transfer(): void
    {
        $this->actingAs($this->admin);
        $stale = $this->createTransfer();
        $service = app(StockTransferService::class);
        $service->complete($stale->fresh(), $this->admin);

        foreach (['ship', 'cancel'] as $transition) {
            try {
                $service->{$transition}($stale, $this->admin);
                $this->fail('A stale '.$transition.' must not change a completed transfer.');
            } catch (InvalidStateException) {
                // The state must be checked again under the completion lock.
            }
        }

        $this->assertSame('completed', $stale->fresh()->status);
        $this->assertSame(90, (int) ProductLocationStock::where('product_id', $this->product->id)->where('location_id', $this->locationA->id)->value('quantity'));
        $this->assertSame(10, (int) ProductLocationStock::where('product_id', $this->product->id)->where('location_id', $this->locationB->id)->value('quantity'));
        $this->assertSame(1, StockAdjustment::where('reference_type', StockTransfer::class)->where('reference_id', $stale->id)->count());
    }

    public function test_stale_ship_rechecks_an_approval_hold(): void
    {
        $stale = $this->createTransfer();
        StockTransfer::whereKey($stale->id)->update(['approval_status' => StockTransfer::APPROVAL_PENDING]);

        $this->expectException(ApprovalException::class);
        app(StockTransferService::class)->ship($stale, $this->admin);
    }

    // ==================== INDEX TESTS ====================

    public function test_admin_can_view_stock_transfers_list(): void
    {
        $this->createTransfer();

        $response = $this->actingAs($this->admin)
            ->get(route('stock-transfers.index'));

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('StockTransfers/Index')
            ->has('transfers')
            ->has('filters')
        );
    }

    public function test_stock_manager_can_view_stock_transfers_list(): void
    {
        $this->createTransfer();

        $response = $this->actingAs($this->stockManager)
            ->get(route('stock-transfers.index'));

        $response->assertStatus(200);
    }

    public function test_view_only_user_cannot_view_stock_transfers_list(): void
    {
        $response = $this->actingAs($this->viewOnlyUser)
            ->get(route('stock-transfers.index'));

        $response->assertStatus(403);
    }

    public function test_guest_cannot_view_stock_transfers_list(): void
    {
        $response = $this->get(route('stock-transfers.index'));

        $response->assertRedirect(route('login'));
    }

    // ==================== CREATE TESTS ====================

    public function test_admin_can_view_create_stock_transfer_form(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('stock-transfers.create'));

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('StockTransfers/Create')
            ->has('locations')
            ->has('products')
        );
    }

    public function test_view_only_user_cannot_view_create_stock_transfer_form(): void
    {
        $response = $this->actingAs($this->viewOnlyUser)
            ->get(route('stock-transfers.create'));

        $response->assertStatus(403);
    }

    // ==================== STORE TESTS ====================

    public function test_admin_can_create_stock_transfer(): void
    {
        $data = [
            'from_location_id' => $this->locationA->id,
            'to_location_id' => $this->locationB->id,
            'notes' => 'Moving stock to new warehouse',
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'quantity' => 10,
                    'notes' => 'First batch',
                ],
                [
                    'product_id' => $this->product2->id,
                    'quantity' => 5,
                    'notes' => '',
                ],
            ],
        ];

        $response = $this->actingAs($this->admin)
            ->post(route('stock-transfers.store'), $data);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('stock_transfers', [
            'organization_id' => $this->organization->id,
            'from_location_id' => $this->locationA->id,
            'to_location_id' => $this->locationB->id,
            'status' => 'pending',
        ]);

        $transfer = StockTransfer::latest()->first();
        $this->assertCount(2, $transfer->items);
        $this->assertStringStartsWith('ST-', $transfer->transfer_number);
    }

    public function test_stock_transfer_rejects_same_location(): void
    {
        $data = [
            'from_location_id' => $this->locationA->id,
            'to_location_id' => $this->locationA->id,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'quantity' => 10,
                ],
            ],
        ];

        $response = $this->actingAs($this->admin)
            ->post(route('stock-transfers.store'), $data);

        $response->assertSessionHasErrors(['to_location_id']);
    }

    public function test_stock_transfer_rejects_zero_quantity(): void
    {
        $data = [
            'from_location_id' => $this->locationA->id,
            'to_location_id' => $this->locationB->id,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'quantity' => 0,
                ],
            ],
        ];

        $response = $this->actingAs($this->admin)
            ->post(route('stock-transfers.store'), $data);

        $response->assertSessionHasErrors(['items.0.quantity']);
    }

    public function test_stock_transfer_rejects_negative_quantity(): void
    {
        $data = [
            'from_location_id' => $this->locationA->id,
            'to_location_id' => $this->locationB->id,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'quantity' => -5,
                ],
            ],
        ];

        $response = $this->actingAs($this->admin)
            ->post(route('stock-transfers.store'), $data);

        $response->assertSessionHasErrors(['items.0.quantity']);
    }

    public function test_stock_transfer_requires_at_least_one_item(): void
    {
        $data = [
            'from_location_id' => $this->locationA->id,
            'to_location_id' => $this->locationB->id,
            'items' => [],
        ];

        $response = $this->actingAs($this->admin)
            ->post(route('stock-transfers.store'), $data);

        $response->assertSessionHasErrors(['items']);
    }

    // ==================== SHOW TESTS ====================

    public function test_admin_can_view_stock_transfer(): void
    {
        $transfer = $this->createTransfer();

        $response = $this->actingAs($this->admin)
            ->get(route('stock-transfers.show', $transfer));

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('StockTransfers/Show')
            ->has('transfer')
        );
    }

    public function test_user_cannot_view_stock_transfer_from_different_organization(): void
    {
        $otherOrg = Organization::create([
            'name' => 'Other Organization',
            'email' => 'other@org.com',
        ]);

        $otherLocationA = ProductLocation::create([
            'organization_id' => $otherOrg->id,
            'name' => 'Other WH A',
            'code' => 'OWH-A',
            'is_active' => true,
        ]);

        $otherLocationB = ProductLocation::create([
            'organization_id' => $otherOrg->id,
            'name' => 'Other WH B',
            'code' => 'OWH-B',
            'is_active' => true,
        ]);

        $otherTransfer = StockTransfer::create([
            'organization_id' => $otherOrg->id,
            'transfer_number' => 'ST-20260312-0001',
            'from_location_id' => $otherLocationA->id,
            'to_location_id' => $otherLocationB->id,
            'transferred_by' => $this->admin->id,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($this->admin)
            ->get(route('stock-transfers.show', $otherTransfer));

        $response->assertStatus(403);
    }

    // ==================== COMPLETE TRANSFER TESTS ====================

    public function test_completing_a_transfer_that_empties_the_primary_location_repoints_the_product(): void
    {
        $transfer = $this->createTransfer(); // product at A, transfer A -> B
        $transfer->items()->update(['quantity' => 100]);

        $this->assertSame($this->locationA->id, $this->product->fresh()->location_id);

        $this->actingAs($this->admin)
            ->post(route('stock-transfers.complete', $transfer))
            ->assertRedirect(route('stock-transfers.show', $transfer));

        // Nothing is left at A, so the product now lives at B.
        $this->assertSame($this->locationB->id, $this->product->fresh()->location_id);
    }

    public function test_a_partial_transfer_keeps_the_primary_location(): void
    {
        $transfer = $this->createTransfer();
        $transfer->items()->update(['quantity' => 5]);

        $this->actingAs($this->admin)
            ->post(route('stock-transfers.complete', $transfer))
            ->assertRedirect(route('stock-transfers.show', $transfer));

        $this->assertSame($this->locationA->id, $this->product->fresh()->location_id);
        $this->assertSame(95, $this->binAt($this->locationA));
        $this->assertSame(5, $this->binAt($this->locationB));
    }

    public function test_lines_that_together_empty_the_primary_location_repoint_the_product(): void
    {
        $transfer = $this->createTransfer(); // 10 units
        StockTransferItem::create([
            'stock_transfer_id' => $transfer->id,
            'product_id' => $this->product->id,
            'quantity' => 90,
        ]);

        app(StockTransferService::class)->complete($transfer, $this->admin);

        $this->assertSame($this->locationB->id, $this->product->fresh()->location_id);
    }

    public function test_a_shipped_partial_transfer_keeps_the_primary_location(): void
    {
        $transfer = $this->createTransfer();
        $service = app(StockTransferService::class);

        $service->ship($transfer, $this->admin);
        $service->complete($transfer->fresh(), $this->admin);

        $this->assertSame($this->locationA->id, $this->product->fresh()->location_id);
        $this->assertSame(90, $this->binAt($this->locationA));
        $this->assertSame(10, $this->binAt($this->locationB));
    }

    public function test_a_shipped_transfer_that_empties_the_primary_location_repoints_the_product(): void
    {
        $transfer = $this->createTransfer();
        $transfer->items()->update(['quantity' => 100]);
        $service = app(StockTransferService::class);

        $service->ship($transfer, $this->admin);
        $service->complete($transfer->fresh(), $this->admin);

        $this->assertSame($this->locationB->id, $this->product->fresh()->location_id);
    }

    public function test_a_transfer_from_another_location_never_repoints_the_product(): void
    {
        // Primary is A; all of B's units move back to A, emptying B.
        foreach ([[$this->locationA, 60], [$this->locationB, 40]] as [$location, $quantity]) {
            ProductLocationStock::create([
                'organization_id' => $this->organization->id,
                'product_id' => $this->product->id,
                'location_id' => $location->id,
                'quantity' => $quantity,
            ]);
        }
        $locationC = ProductLocation::create([
            'organization_id' => $this->organization->id,
            'name' => 'Warehouse C',
            'code' => 'WH-C',
            'is_active' => true,
        ]);
        $transfer = $this->createTransfer([
            'from_location_id' => $this->locationB->id,
            'to_location_id' => $locationC->id,
        ]);
        $transfer->items()->update(['quantity' => 40]);

        app(StockTransferService::class)->complete($transfer, $this->admin);

        $this->assertSame(0, $this->binAt($this->locationB));
        $this->assertSame($this->locationA->id, $this->product->fresh()->location_id);
    }

    public function test_a_variant_line_never_repoints_the_product(): void
    {
        $this->product->update(['has_variants' => true, 'stock' => 0]);
        $variant = ProductVariant::create([
            'organization_id' => $this->organization->id,
            'product_id' => $this->product->id,
            'sku' => 'TEST-PROD-001-S',
            'title' => 'S',
            'option_values' => ['Size' => 'S'],
            'stock' => 8,
            'is_active' => true,
        ]);
        VariantLocationStock::query()->updateOrCreate(
            ['product_variant_id' => $variant->id, 'location_id' => $this->locationA->id],
            ['organization_id' => $this->organization->id, 'quantity' => 8],
        );
        $transfer = $this->createTransfer();
        $transfer->items()->update(['product_variant_id' => $variant->id, 'quantity' => 8]);

        app(StockTransferService::class)->complete($transfer, $this->admin);

        $this->assertSame($this->locationA->id, $this->product->fresh()->location_id);
    }

    private function binAt(ProductLocation $location): int
    {
        return (int) ProductLocationStock::where('product_id', $this->product->id)
            ->where('location_id', $location->id)->value('quantity');
    }

    /**
     * A completed transfer showed "Transferred By: -": the page read a key
     * that was never sent, and who completed it was not recorded at all.
     */
    public function test_completing_a_transfer_records_and_shows_who_completed_it(): void
    {
        $transfer = $this->createTransfer();

        $this->actingAs($this->admin)
            ->post(route('stock-transfers.complete', $transfer))
            ->assertRedirect(route('stock-transfers.show', $transfer));

        $this->assertSame($this->admin->id, $transfer->fresh()->completed_by);

        $this->actingAs($this->admin)
            ->get(route('stock-transfers.show', $transfer))
            ->assertInertia(fn ($page) => $page
                ->where('transfer.transferred_by.name', $transfer->transferredBy->name)
                ->where('transfer.completer.name', $this->admin->name));
    }

    public function test_completing_transfer_records_single_audit_adjustment_per_item(): void
    {
        $initialStock = $this->product->stock; // 100

        $transfer = $this->createTransfer(); // transfers 10 units

        $response = $this->actingAs($this->admin)
            ->post(route('stock-transfers.complete', $transfer));

        $response->assertRedirect(route('stock-transfers.show', $transfer));
        $response->assertSessionHas('success');

        $transfer->refresh();
        $this->assertEquals('completed', $transfer->status);
        $this->assertNotNull($transfer->completed_at);

        // Inventoros tracks stock globally on products.stock — there is no
        // per-location stock column. The transfer is paperwork; products.stock
        // must NOT change.
        $this->product->refresh();
        $this->assertEquals($initialStock, $this->product->stock);

        // Previously this wrote two cancelling adjustments (-qty and +qty) on
        // the same product row, which left the ledger reconciling to zero
        // while pretending stock had moved. The fix records one audit row per
        // item with adjustment_quantity = 0.
        $adjustments = StockAdjustment::where('reference_type', StockTransfer::class)
            ->where('reference_id', $transfer->id)
            ->get();

        $this->assertCount(1, $adjustments);
        $entry = $adjustments->first();
        $this->assertEquals('transfer', $entry->type);
        $this->assertEquals(0, $entry->adjustment_quantity);
        $this->assertEquals($initialStock, $entry->quantity_before);
        $this->assertEquals($initialStock, $entry->quantity_after);
        $this->assertStringContainsString('Warehouse A', $entry->reason);
        $this->assertStringContainsString('Warehouse B', $entry->reason);
    }

    public function test_completing_a_transfer_moves_quantity_between_location_bins(): void
    {
        $transfer = $this->createTransfer(); // product at A (stock 100), transfer 10 A -> B

        $this->actingAs($this->admin)
            ->post(route('stock-transfers.complete', $transfer))
            ->assertRedirect(route('stock-transfers.show', $transfer));

        // The total on hand is unchanged — the goods only changed location.
        $this->assertSame(100, $this->product->fresh()->stock);

        // The per-location breakdown now reflects the move: the unbinned product
        // was lazily seeded with its full stock at A, then 10 moved to B.
        $this->assertSame(90, ProductLocationStock::where('product_id', $this->product->id)
            ->where('location_id', $this->locationA->id)->value('quantity'));
        $this->assertSame(10, ProductLocationStock::where('product_id', $this->product->id)
            ->where('location_id', $this->locationB->id)->value('quantity'));
    }

    public function test_transfer_fails_when_source_bin_is_short_even_if_global_stock_suffices(): void
    {
        // Global stock is 100, but only 5 units are actually binned at A (the
        // rest is unassigned). A transfer of 10 from A must fail: you cannot
        // move more than physically sits at the source location.
        ProductLocationStock::create([
            'organization_id' => $this->organization->id,
            'product_id' => $this->product->id,
            'location_id' => $this->locationA->id,
            'quantity' => 5,
        ]);

        $transfer = $this->createTransfer(); // wants to move 10 from A

        $this->actingAs($this->admin)
            ->post(route('stock-transfers.complete', $transfer))
            ->assertRedirect(route('stock-transfers.show', $transfer))
            ->assertSessionHas('error');

        $transfer->refresh();
        $this->assertSame('pending', $transfer->status);

        // Rolled back cleanly: the source bin is untouched and no destination
        // bin was created.
        $this->assertSame(5, ProductLocationStock::where('product_id', $this->product->id)
            ->where('location_id', $this->locationA->id)->value('quantity'));
        $this->assertNull(ProductLocationStock::where('product_id', $this->product->id)
            ->where('location_id', $this->locationB->id)->value('quantity'));
        $this->assertSame(0, StockAdjustment::where('reference_type', StockTransfer::class)
            ->where('reference_id', $transfer->id)->count());
    }

    public function test_completing_transfer_fails_when_source_stock_insufficient(): void
    {
        // Bypass ProductObserver — it fires NotificationService which loads
        // organization email settings via auth(), and the test acting-as
        // user hasn't been set yet at this point.
        Product::withoutEvents(fn () => $this->product->update(['stock' => 3]));

        $transfer = $this->createTransfer(); // wants to transfer 10

        $response = $this->actingAs($this->admin)
            ->post(route('stock-transfers.complete', $transfer));

        $response->assertRedirect(route('stock-transfers.show', $transfer));
        $response->assertSessionHas('error');

        $transfer->refresh();
        $this->assertEquals('pending', $transfer->status);
        $this->assertNull($transfer->completed_at);

        // No partial audit rows from the rolled-back transaction.
        $this->assertSame(
            0,
            StockAdjustment::where('reference_type', StockTransfer::class)
                ->where('reference_id', $transfer->id)
                ->count()
        );
    }

    public function test_cannot_complete_already_completed_transfer(): void
    {
        $transfer = $this->createTransfer(['status' => 'completed', 'completed_at' => now()]);

        $response = $this->actingAs($this->admin)
            ->post(route('stock-transfers.complete', $transfer));

        $response->assertRedirect();
        $response->assertSessionHas('error');
    }

    public function test_cannot_complete_cancelled_transfer(): void
    {
        $transfer = $this->createTransfer(['status' => 'cancelled']);

        $response = $this->actingAs($this->admin)
            ->post(route('stock-transfers.complete', $transfer));

        $response->assertRedirect();
        $response->assertSessionHas('error');
    }

    // ==================== CANCEL TRANSFER TESTS ====================

    public function test_admin_can_cancel_pending_transfer(): void
    {
        $transfer = $this->createTransfer();
        $initialStock = $this->product->stock;

        $response = $this->actingAs($this->admin)
            ->post(route('stock-transfers.cancel', $transfer));

        $response->assertRedirect(route('stock-transfers.show', $transfer));
        $response->assertSessionHas('success');

        $transfer->refresh();
        $this->assertEquals('cancelled', $transfer->status);

        // Stock should not change on cancellation
        $this->product->refresh();
        $this->assertEquals($initialStock, $this->product->stock);
    }

    public function test_a_cancelled_transfer_no_longer_offers_approve_or_reject(): void
    {
        $transfer = $this->createTransfer([
            'transferred_by' => $this->stockManager->id,
            'approval_status' => StockTransfer::APPROVAL_PENDING,
        ]);

        $this->actingAs($this->admin)
            ->get(route('stock-transfers.show', $transfer))
            ->assertInertia(fn ($page) => $page->where('approval.can_decide', true));

        $this->actingAs($this->admin)
            ->post(route('stock-transfers.cancel', $transfer))
            ->assertSessionHas('success');

        $this->actingAs($this->admin)
            ->get(route('stock-transfers.show', $transfer))
            ->assertInertia(fn ($page) => $page->where('approval.can_decide', false));
    }

    public function test_cannot_cancel_completed_transfer(): void
    {
        $transfer = $this->createTransfer(['status' => 'completed', 'completed_at' => now()]);

        $response = $this->actingAs($this->admin)
            ->post(route('stock-transfers.cancel', $transfer));

        $response->assertRedirect();
        $response->assertSessionHas('error');
    }

    // ==================== TRANSFER NUMBER GENERATION ====================

    public function test_transfer_number_is_generated_correctly(): void
    {
        $number = StockTransfer::generateTransferNumber($this->organization->id);

        $this->assertStringStartsWith('ST-', $number);
        $this->assertMatchesRegularExpression('/^ST-\d{8}-\d{4}$/', $number);
    }

    public function test_transfer_numbers_increment(): void
    {
        $transfer1 = $this->createTransfer();
        $transfer2 = $this->createTransfer();

        $num1 = (int) substr($transfer1->transfer_number, -4);
        $num2 = (int) substr($transfer2->transfer_number, -4);

        $this->assertEquals($num1 + 1, $num2);
    }

    // ==================== ORGANIZATION ISOLATION ====================

    public function test_stock_transfers_list_only_shows_organization_transfers(): void
    {
        $this->createTransfer();

        $otherOrg = Organization::create([
            'name' => 'Other Organization',
            'email' => 'other@org.com',
        ]);

        $otherLocA = ProductLocation::create([
            'organization_id' => $otherOrg->id,
            'name' => 'Other A',
            'code' => 'OA',
            'is_active' => true,
        ]);

        $otherLocB = ProductLocation::create([
            'organization_id' => $otherOrg->id,
            'name' => 'Other B',
            'code' => 'OB',
            'is_active' => true,
        ]);

        StockTransfer::create([
            'organization_id' => $otherOrg->id,
            'transfer_number' => 'ST-20260312-9999',
            'from_location_id' => $otherLocA->id,
            'to_location_id' => $otherLocB->id,
            'transferred_by' => $this->admin->id,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($this->admin)
            ->get(route('stock-transfers.index'));

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('StockTransfers/Index')
            ->has('transfers.data', 1)
        );
    }

    // ==================== MODEL RELATIONSHIP TESTS ====================

    public function test_stock_transfer_has_items(): void
    {
        $transfer = $this->createTransfer();
        $transfer->load('items');

        $this->assertCount(1, $transfer->items);
        $this->assertEquals($this->product->id, $transfer->items->first()->product_id);
    }

    public function test_stock_transfer_belongs_to_locations(): void
    {
        $transfer = $this->createTransfer();
        $transfer->load(['fromLocation', 'toLocation']);

        $this->assertEquals($this->locationA->id, $transfer->fromLocation->id);
        $this->assertEquals($this->locationB->id, $transfer->toLocation->id);
    }

    public function test_stock_transfer_belongs_to_user(): void
    {
        $transfer = $this->createTransfer();
        $transfer->load('transferredBy');

        $this->assertEquals($this->admin->id, $transfer->transferredBy->id);
    }
}
