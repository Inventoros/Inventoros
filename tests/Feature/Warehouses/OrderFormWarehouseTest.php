<?php

declare(strict_types=1);

namespace Tests\Feature\Warehouses;

use App\Domains\Organizations\Models\Role;
use App\Domains\Organizations\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The new-order form offers only the warehouses the user works in, and its
 * default never points at a warehouse they cannot use.
 */
final class OrderFormWarehouseTest extends TestCase
{
    use RefreshDatabase, WarehouseAccessFixture;

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWarehouseAccess();

        $role = Role::create([
            'name' => 'Order Clerk', 'slug' => 'order-clerk-'.uniqid(), 'organization_id' => $this->organization->id,
            'is_system' => false, 'permissions' => ['create_orders', 'view_products'],
        ]);
        $this->clerk = User::factory()->forOrganization($this->organization->id)->create(['name' => 'Alpha Order Clerk']);
        $this->clerk->roles()->attach($role->id);
        $this->warehouseA->users()->attach($this->clerk->id);
    }

    public function test_a_restricted_user_sees_only_their_warehouses(): void
    {
        $this->actingAs($this->clerk)->get(route('orders.create'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Orders/Create')
                ->has('warehouses', 1)
                ->where('warehouses.0.id', $this->warehouseA->id)
                ->where('defaultWarehouseId', $this->warehouseA->id));
    }

    public function test_a_session_warehouse_the_user_cannot_access_is_not_the_default(): void
    {
        $this->warehouseA->update(['is_default' => false]);
        $this->warehouseB->update(['is_default' => true]);

        $this->actingAs($this->clerk)->withSession(['active_warehouse_id' => $this->warehouseB->id])
            ->get(route('orders.create'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('warehouses', 1)
                ->where('defaultWarehouseId', $this->warehouseA->id));
    }

    public function test_an_accessible_session_warehouse_is_the_default(): void
    {
        $this->actingAs($this->admin)->withSession(['active_warehouse_id' => $this->warehouseB->id])
            ->get(route('orders.create'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('warehouses', 2)
                ->where('defaultWarehouseId', $this->warehouseB->id));
    }
}
