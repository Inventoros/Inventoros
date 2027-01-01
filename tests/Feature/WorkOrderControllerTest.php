<?php

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductCategory;
use App\Models\Inventory\ProductComponent;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\ProductVariant;
use App\Models\Inventory\WorkOrder;
use App\Models\Inventory\WorkOrderItem;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WorkOrderControllerTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $viewer;

    protected Organization $organization;

    protected ProductCategory $category;

    protected ProductLocation $location;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        SystemSetting::set('installed', true, 'boolean');

        $this->organization = Organization::create([
            'name' => 'Test Organization',
            'email' => 'test@organization.com',
            'phone' => '123-456-7890',
            'address' => '123 Test St',
            'currency' => 'USD',
            'timezone' => 'UTC',
        ]);

        $this->category = ProductCategory::create([
            'organization_id' => $this->organization->id,
            'name' => 'Test Category',
            'slug' => 'test-category',
            'is_active' => true,
        ]);

        $this->location = ProductLocation::create([
            'organization_id' => $this->organization->id,
            'name' => 'Warehouse A',
            'code' => 'WH-A',
            'is_active' => true,
        ]);

        $this->admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
            'role' => 'admin',
        ]);

        $this->viewer = User::create([
            'name' => 'Viewer User',
            'email' => 'viewer@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
            'role' => 'viewer',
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
                    'view_orders',
                    'create_orders',
                    'edit_orders',
                    'delete_orders',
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
        $this->viewer->roles()->syncWithoutDetaching([$viewerRole->id]);
    }

    protected function createProduct(array $attributes = []): Product
    {
        return Product::create(array_merge([
            'organization_id' => $this->organization->id,
            'sku' => 'TEST-'.uniqid(),
            'name' => 'Test Product',
            'price' => 99.99,
            'purchase_price' => 50.00,
            'currency' => 'USD',
            'stock' => 100,
            'min_stock' => 10,
            'is_active' => true,
            'category_id' => $this->category->id,
            'location_id' => $this->location->id,
        ], $attributes));
    }

    /**
     * Create an assembly product with components already attached.
     */
    protected function createAssemblyWithComponents(int $assemblyStock = 0, int $componentStockA = 100, int $componentStockB = 100): array
    {
        $assembly = $this->createProduct([
            'name' => 'Assembly Product',
            'type' => 'assembly',
            'stock' => $assemblyStock,
        ]);
        $compA = $this->createProduct(['name' => 'Component A', 'stock' => $componentStockA]);
        $compB = $this->createProduct(['name' => 'Component B', 'stock' => $componentStockB]);

        ProductComponent::create([
            'parent_product_id' => $assembly->id,
            'component_product_id' => $compA->id,
            'quantity' => 2,
            'sort_order' => 0,
        ]);
        ProductComponent::create([
            'parent_product_id' => $assembly->id,
            'component_product_id' => $compB->id,
            'quantity' => 3,
            'sort_order' => 1,
        ]);

        return ['assembly' => $assembly, 'compA' => $compA, 'compB' => $compB];
    }

    // ==================== INDEX TESTS ====================

    public function test_admin_can_view_work_orders_list(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('work-orders.index'));

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('WorkOrders/Index')
            ->has('workOrders')
        );
    }

    // ==================== CREATE FORM TESTS ====================

    public function test_admin_can_view_create_work_order_form(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('work-orders.create'));

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('WorkOrders/Create')
            ->has('assemblyProducts')
        );
    }

    public function test_the_create_form_does_not_query_per_assembly(): void
    {
        $this->assertSame($this->createFormQueries(1), $this->createFormQueries(6));
    }

    /**
     * Queries the create form runs with $count assemblies, each using a
     * variant component and a kit.
     */
    private function createFormQueries(int $count): int
    {
        Product::query()->forceDelete();
        $variantPart = $this->createProduct(['name' => 'Shell', 'has_variants' => true]);
        foreach (['Red', 'Blue'] as $title) {
            ProductVariant::create([
                'organization_id' => $this->organization->id, 'product_id' => $variantPart->id, 'sku' => $variantPart->sku.'-'.$title,
                'title' => $title, 'option_values' => ['Colour' => $title], 'stock' => 5, 'min_stock' => 0, 'is_active' => true,
            ]);
        }
        $kit = $this->createProduct(['name' => 'Screw kit', 'type' => 'kit']);
        ProductComponent::create(['parent_product_id' => $kit->id, 'component_product_id' => $this->createProduct(['name' => 'Screw'])->id, 'quantity' => 4]);

        for ($i = 0; $i < $count; $i++) {
            $assembly = $this->createProduct(['name' => "Assembly {$i}", 'type' => 'assembly']);
            ProductComponent::create(['parent_product_id' => $assembly->id, 'component_product_id' => $variantPart->id, 'quantity' => 1, 'sort_order' => 0]);
            ProductComponent::create(['parent_product_id' => $assembly->id, 'component_product_id' => $kit->id, 'quantity' => 2, 'sort_order' => 1]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->admin)->get(route('work-orders.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('assemblyProducts', $count)
                ->where('assemblyProducts.0.components.0.variants.1.title', 'Blue')
                ->where('assemblyProducts.0.components.1.kit.name', 'Screw kit')
                ->where('assemblyProducts.0.components.1.quantity', 8)
            );
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    }

    // ==================== STORE TESTS ====================

    public function test_admin_can_create_work_order_for_assembly_product(): void
    {
        $data = $this->createAssemblyWithComponents();

        $response = $this->actingAs($this->admin)
            ->post(route('work-orders.store'), [
                'product_id' => $data['assembly']->id,
                'quantity' => 5,
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('success', 'Work order created successfully.');

        $this->assertDatabaseHas('work_orders', [
            'organization_id' => $this->organization->id,
            'product_id' => $data['assembly']->id,
            'quantity' => 5,
            'status' => 'draft',
        ]);

        // Work order items should be auto-populated from BOM
        $workOrder = WorkOrder::where('product_id', $data['assembly']->id)->first();
        $this->assertNotNull($workOrder);
        $this->assertEquals(2, $workOrder->items()->count());

        // Check quantities are multiplied by work order quantity
        $this->assertDatabaseHas('work_order_items', [
            'work_order_id' => $workOrder->id,
            'product_id' => $data['compA']->id,
            'quantity_required' => '10.00', // 2 * 5
        ]);
        $this->assertDatabaseHas('work_order_items', [
            'work_order_id' => $workOrder->id,
            'product_id' => $data['compB']->id,
            'quantity_required' => '15.00', // 3 * 5
        ]);
    }

    public function test_cannot_create_work_order_for_non_assembly_product(): void
    {
        $standard = $this->createProduct(['name' => 'Standard Product', 'type' => 'standard']);

        $response = $this->actingAs($this->admin)
            ->post(route('work-orders.store'), [
                'product_id' => $standard->id,
                'quantity' => 1,
            ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('product_id');
    }

    // ==================== SHOW TESTS ====================

    public function test_can_view_work_order_details(): void
    {
        $data = $this->createAssemblyWithComponents();

        $workOrder = WorkOrder::create([
            'organization_id' => $this->organization->id,
            'product_id' => $data['assembly']->id,
            'created_by' => $this->admin->id,
            'work_order_number' => WorkOrder::generateWorkOrderNumber($this->organization->id),
            'quantity' => 5,
            'status' => 'draft',
        ]);

        $response = $this->actingAs($this->admin)
            ->get(route('work-orders.show', $workOrder));

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('WorkOrders/Show')
            ->has('workOrder')
        );
    }

    // ==================== START TESTS ====================

    public function test_can_start_a_work_order(): void
    {
        $data = $this->createAssemblyWithComponents(0, 100, 100);

        $workOrder = WorkOrder::create([
            'organization_id' => $this->organization->id,
            'product_id' => $data['assembly']->id,
            'created_by' => $this->admin->id,
            'work_order_number' => WorkOrder::generateWorkOrderNumber($this->organization->id),
            'quantity' => 5,
            'status' => 'draft',
        ]);

        WorkOrderItem::create([
            'work_order_id' => $workOrder->id,
            'product_id' => $data['compA']->id,
            'quantity_required' => 10,
            'quantity_consumed' => 0,
        ]);
        WorkOrderItem::create([
            'work_order_id' => $workOrder->id,
            'product_id' => $data['compB']->id,
            'quantity_required' => 15,
            'quantity_consumed' => 0,
        ]);

        $response = $this->actingAs($this->admin)
            ->post(route('work-orders.start', $workOrder));

        $response->assertRedirect(route('work-orders.show', $workOrder));
        $response->assertSessionHas('success', 'Work order started successfully.');

        $workOrder->refresh();
        $this->assertEquals('in_progress', $workOrder->status);
        $this->assertNotNull($workOrder->started_at);
    }

    public function test_cannot_start_work_order_with_insufficient_stock(): void
    {
        $data = $this->createAssemblyWithComponents(0, 5, 100); // compA only has 5, needs 10

        $workOrder = WorkOrder::create([
            'organization_id' => $this->organization->id,
            'product_id' => $data['assembly']->id,
            'created_by' => $this->admin->id,
            'work_order_number' => WorkOrder::generateWorkOrderNumber($this->organization->id),
            'quantity' => 5,
            'status' => 'draft',
        ]);

        WorkOrderItem::create([
            'work_order_id' => $workOrder->id,
            'product_id' => $data['compA']->id,
            'quantity_required' => 10, // needs 10, only 5 available
            'quantity_consumed' => 0,
        ]);
        WorkOrderItem::create([
            'work_order_id' => $workOrder->id,
            'product_id' => $data['compB']->id,
            'quantity_required' => 15,
            'quantity_consumed' => 0,
        ]);

        $response = $this->actingAs($this->admin)
            ->post(route('work-orders.start', $workOrder));

        $response->assertRedirect(route('work-orders.show', $workOrder));
        $response->assertSessionHas('error');

        $workOrder->refresh();
        $this->assertEquals('draft', $workOrder->status);
    }

    public function test_refusals_are_in_the_users_language(): void
    {
        $this->admin->update(['notification_preferences' => ['preferences' => ['language' => 'de']]]);
        $short = $this->makeWorkOrder('draft');
        $short->items()->update(['quantity_required' => 500]);
        $completed = $this->makeWorkOrder('completed');
        $component = $short->items()->first()->product;

        $this->actingAs($this->admin)->post(route('work-orders.start', $completed))
            ->assertSessionHas('error', 'Nur Arbeitsaufträge im Status Entwurf oder ausstehend können gestartet werden.');
        $this->actingAs($this->admin)->post(route('work-orders.start', $short))
            ->assertSessionHas('error', "Nicht genügend Bestand für die Komponente '{$component->name}'. Verfügbar: 100, benötigt: 500.");
    }

    // ==================== COMPLETE TESTS ====================

    public function test_can_complete_a_work_order(): void
    {
        $data = $this->createAssemblyWithComponents(0, 100, 100);

        $workOrder = WorkOrder::create([
            'organization_id' => $this->organization->id,
            'product_id' => $data['assembly']->id,
            'created_by' => $this->admin->id,
            'work_order_number' => WorkOrder::generateWorkOrderNumber($this->organization->id),
            'quantity' => 5,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        WorkOrderItem::create([
            'work_order_id' => $workOrder->id,
            'product_id' => $data['compA']->id,
            'quantity_required' => 10,
            'quantity_consumed' => 0,
        ]);
        WorkOrderItem::create([
            'work_order_id' => $workOrder->id,
            'product_id' => $data['compB']->id,
            'quantity_required' => 15,
            'quantity_consumed' => 0,
        ]);

        $response = $this->actingAs($this->admin)
            ->post(route('work-orders.complete', $workOrder));

        $response->assertRedirect(route('work-orders.show', $workOrder));
        $response->assertSessionHas('success');

        $workOrder->refresh();
        $this->assertEquals('completed', $workOrder->status);
        $this->assertEquals(5, $workOrder->quantity_produced);
        $this->assertNotNull($workOrder->completed_at);

        // Component stock should be decremented
        $data['compA']->refresh();
        $data['compB']->refresh();
        $this->assertEquals(90, $data['compA']->stock); // 100 - 10
        $this->assertEquals(85, $data['compB']->stock); // 100 - 15

        // Assembly stock should be incremented
        $data['assembly']->refresh();
        $this->assertEquals(5, $data['assembly']->stock); // 0 + 5
    }

    public function test_work_order_creation_recovers_from_a_number_collision(): void
    {
        $data = $this->createAssemblyWithComponents();

        // Inject a twin with the same work_order_number on the first insert, so
        // the per-org UNIQUE index trips once; the SequenceNumberRetry wrapper
        // must roll back and retry with a fresh number rather than 500.
        $collided = false;
        WorkOrder::creating(function (WorkOrder $wo) use (&$collided) {
            if ($collided) {
                return;
            }
            $collided = true;
            WorkOrder::withoutEvents(fn () => WorkOrder::create($wo->getAttributes()));
        });

        $this->actingAs($this->admin)
            ->post(route('work-orders.store'), ['product_id' => $data['assembly']->id, 'quantity' => 5])
            ->assertRedirect();

        $this->assertTrue($collided, 'Expected the injected twin to force a UNIQUE collision.');
        $this->assertDatabaseHas('work_orders', ['product_id' => $data['assembly']->id, 'quantity' => 5]);
    }

    public function test_completing_a_work_order_syncs_component_and_assembly_location_bins(): void
    {
        $data = $this->createAssemblyWithComponents(0, 100, 100);

        $workOrder = WorkOrder::create([
            'organization_id' => $this->organization->id,
            'product_id' => $data['assembly']->id,
            'created_by' => $this->admin->id,
            'work_order_number' => WorkOrder::generateWorkOrderNumber($this->organization->id),
            'quantity' => 5,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);
        WorkOrderItem::create([
            'work_order_id' => $workOrder->id, 'product_id' => $data['compA']->id,
            'quantity_required' => 10, 'quantity_consumed' => 0,
        ]);
        WorkOrderItem::create([
            'work_order_id' => $workOrder->id, 'product_id' => $data['compB']->id,
            'quantity_required' => 15, 'quantity_consumed' => 0,
        ]);

        $this->actingAs($this->admin)
            ->post(route('work-orders.complete', $workOrder))
            ->assertRedirect(route('work-orders.show', $workOrder));

        $binAt = fn (Product $p) => (int) ProductLocationStock::where('product_id', $p->id)
            ->where('location_id', $this->location->id)->value('quantity');

        // Components were drawn out of their location bins (lazily seeded at 100),
        // and the assembled units were booked into the assembly's bin.
        $this->assertSame(90, $binAt($data['compA'])); // 100 - 10
        $this->assertSame(85, $binAt($data['compB'])); // 100 - 15
        $this->assertSame(5, $binAt($data['assembly'])); // 0 + 5
    }

    // ==================== CANCEL TESTS ====================

    public function test_can_cancel_a_pending_work_order(): void
    {
        $data = $this->createAssemblyWithComponents();

        $workOrder = WorkOrder::create([
            'organization_id' => $this->organization->id,
            'product_id' => $data['assembly']->id,
            'created_by' => $this->admin->id,
            'work_order_number' => WorkOrder::generateWorkOrderNumber($this->organization->id),
            'quantity' => 5,
            'status' => 'draft',
        ]);

        $response = $this->actingAs($this->admin)
            ->post(route('work-orders.cancel', $workOrder));

        $response->assertRedirect(route('work-orders.show', $workOrder));
        $response->assertSessionHas('success', 'Work order has been cancelled.');

        $workOrder->refresh();
        $this->assertEquals('cancelled', $workOrder->status);
    }

    public function test_can_cancel_in_progress_work_order_and_restore_consumed_stock(): void
    {
        $data = $this->createAssemblyWithComponents(0, 100, 100);

        $workOrder = WorkOrder::create([
            'organization_id' => $this->organization->id,
            'product_id' => $data['assembly']->id,
            'created_by' => $this->admin->id,
            'work_order_number' => WorkOrder::generateWorkOrderNumber($this->organization->id),
            'quantity' => 5,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        // Simulate partially consumed stock
        WorkOrderItem::create([
            'work_order_id' => $workOrder->id,
            'product_id' => $data['compA']->id,
            'quantity_required' => 10,
            'quantity_consumed' => 6,
        ]);
        WorkOrderItem::create([
            'work_order_id' => $workOrder->id,
            'product_id' => $data['compB']->id,
            'quantity_required' => 15,
            'quantity_consumed' => 9,
        ]);

        $response = $this->actingAs($this->admin)
            ->post(route('work-orders.cancel', $workOrder));

        $response->assertRedirect(route('work-orders.show', $workOrder));
        $response->assertSessionHas('success', 'Work order has been cancelled.');

        $workOrder->refresh();
        $this->assertEquals('cancelled', $workOrder->status);

        // Stock should be restored
        $data['compA']->refresh();
        $data['compB']->refresh();
        $this->assertEquals(106, $data['compA']->stock); // 100 + 6 restored
        $this->assertEquals(109, $data['compB']->stock); // 100 + 9 restored

        // quantity_consumed should be reset
        $workOrder->load('items');
        foreach ($workOrder->items as $item) {
            $this->assertEquals('0.00', $item->quantity_consumed);
        }
    }

    // ==================== STATUS TRANSITION TESTS ====================

    public function test_cannot_start_a_completed_work_order(): void
    {
        $data = $this->createAssemblyWithComponents();

        $workOrder = WorkOrder::create([
            'organization_id' => $this->organization->id,
            'product_id' => $data['assembly']->id,
            'created_by' => $this->admin->id,
            'work_order_number' => WorkOrder::generateWorkOrderNumber($this->organization->id),
            'quantity' => 5,
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        $response = $this->actingAs($this->admin)
            ->post(route('work-orders.start', $workOrder));

        $response->assertRedirect(route('work-orders.show', $workOrder));
        $response->assertSessionHas('error');

        $workOrder->refresh();
        $this->assertEquals('completed', $workOrder->status);
    }

    // ==================== AUTO-GENERATE WO NUMBER TESTS ====================

    public function test_work_order_auto_generates_wo_number(): void
    {
        $data = $this->createAssemblyWithComponents();

        $this->actingAs($this->admin)
            ->post(route('work-orders.store'), [
                'product_id' => $data['assembly']->id,
                'quantity' => 1,
            ]);

        $workOrder = WorkOrder::where('organization_id', $this->organization->id)->first();
        $this->assertNotNull($workOrder);
        $this->assertMatchesRegularExpression('/^WO-\d{8}-\d{4}$/', $workOrder->work_order_number);
    }

    // ==================== AUTHORIZATION TESTS ====================

    public function test_unauthorized_user_cannot_access_work_orders(): void
    {
        $response = $this->actingAs($this->viewer)
            ->get(route('work-orders.index'));

        $response->assertStatus(403);
    }

    // ==================== DESTROY TESTS ====================

    protected function makeWorkOrder(string $status, ?int $organizationId = null): WorkOrder
    {
        $data = $this->createAssemblyWithComponents();
        $organizationId ??= $this->organization->id;

        $workOrder = WorkOrder::create([
            'organization_id' => $organizationId,
            'product_id' => $data['assembly']->id,
            'created_by' => $this->admin->id,
            'work_order_number' => WorkOrder::generateWorkOrderNumber($organizationId),
            'quantity' => 2,
            'status' => $status,
        ]);

        WorkOrderItem::create([
            'work_order_id' => $workOrder->id,
            'product_id' => $data['compA']->id,
            'quantity_required' => 4,
            'quantity_consumed' => 0,
        ]);

        return $workOrder;
    }

    public function test_can_delete_a_draft_work_order(): void
    {
        $workOrder = $this->makeWorkOrder('draft');

        $response = $this->actingAs($this->admin)
            ->delete(route('work-orders.destroy', $workOrder));

        $response->assertRedirect(route('work-orders.index'));
        $response->assertSessionHas('success');
        $this->assertDatabaseMissing('work_orders', ['id' => $workOrder->id]);
        $this->assertDatabaseMissing('work_order_items', ['work_order_id' => $workOrder->id]);
    }

    public function test_completion_and_deletion_messages_are_in_the_users_language(): void
    {
        $this->admin->update(['notification_preferences' => ['preferences' => ['language' => 'de']]]);
        $inProgress = $this->makeWorkOrder('in_progress');
        $draft = $this->makeWorkOrder('draft');

        $this->actingAs($this->admin)->post(route('work-orders.complete', $inProgress))
            ->assertSessionHas('success', 'Arbeitsauftrag abgeschlossen. 2 Einheiten produziert.');
        $this->actingAs($this->admin)->delete(route('work-orders.destroy', $draft))
            ->assertSessionHas('success', "Arbeitsauftrag {$draft->work_order_number} gelöscht.");
    }

    public function test_can_delete_a_cancelled_work_order(): void
    {
        $workOrder = $this->makeWorkOrder('cancelled');

        $this->actingAs($this->admin)
            ->delete(route('work-orders.destroy', $workOrder))
            ->assertRedirect(route('work-orders.index'));

        $this->assertDatabaseMissing('work_orders', ['id' => $workOrder->id]);
    }

    public function test_cannot_delete_a_work_order_that_has_moved_stock(): void
    {
        foreach (['pending', 'in_progress', 'completed'] as $status) {
            $workOrder = $this->makeWorkOrder($status);

            $response = $this->actingAs($this->admin)
                ->delete(route('work-orders.destroy', $workOrder));

            $response->assertRedirect(route('work-orders.show', $workOrder));
            $response->assertSessionHas('error');
            $this->assertDatabaseHas('work_orders', ['id' => $workOrder->id]);
        }
    }

    public function test_cannot_delete_another_organizations_work_order(): void
    {
        $other = Organization::create(['name' => 'Other Org', 'email' => 'other@org.com']);
        $workOrder = $this->makeWorkOrder('draft');
        $workOrder->forceFill(['organization_id' => $other->id])->saveQuietly();

        $this->actingAs($this->admin)
            ->delete(route('work-orders.destroy', $workOrder))
            ->assertStatus(403);

        $this->assertDatabaseHas('work_orders', ['id' => $workOrder->id]);
    }

    public function test_user_without_manage_stock_cannot_delete_a_work_order(): void
    {
        $workOrder = $this->makeWorkOrder('draft');

        $this->actingAs($this->viewer)
            ->delete(route('work-orders.destroy', $workOrder))
            ->assertStatus(403);

        $this->assertDatabaseHas('work_orders', ['id' => $workOrder->id]);
    }
}
