<?php

declare(strict_types=1);

namespace Tests\Feature\Warehouses;

use App\Enums\SecurityEvent;
use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\User;
use App\Services\WarehouseAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WarehouseAccessSettingTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
    }

    public function test_setting_is_off_by_default_and_shown_on_the_warehouse_list(): void
    {
        $this->actingAs($this->admin)
            ->get(route('warehouses.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('restrictToAssigned', false));
    }

    public function test_admin_can_turn_on_restriction_for_unassigned_users(): void
    {
        $this->actingAs($this->admin)
            ->post(route('warehouses.access-policy'), ['restrict_to_assigned' => true])
            ->assertRedirect();

        $access = app(WarehouseAccessService::class);
        $this->assertTrue($access->organizationRestrictsToAssigned($this->organization->id));
        $this->assertSame([], $access->accessibleWarehouseIds($this->unassigned));

        $this->actingAs($this->unassigned)
            ->get(route('locations.index'))
            ->assertOk()
            ->assertDontSee('Alpha Shelf')
            ->assertDontSee('Bravo Shelf');

        $this->actingAs($this->admin)
            ->post(route('warehouses.access-policy'), ['restrict_to_assigned' => false])
            ->assertRedirect();

        $this->assertNull($access->accessibleWarehouseIds($this->unassigned));
    }

    public function test_changing_the_setting_requires_manage_warehouse_users(): void
    {
        $this->actingAs($this->restricted)
            ->post(route('warehouses.access-policy'), ['restrict_to_assigned' => true])
            ->assertForbidden();

        $this->assertFalse(app(WarehouseAccessService::class)->organizationRestrictsToAssigned($this->organization->id));
    }

    public function test_a_warehouse_restricted_user_cannot_change_the_setting(): void
    {
        $access = app(WarehouseAccessService::class);
        $access->setOrganizationRestrictsToAssigned($this->organization->id, true);
        $this->restricted->roles()->attach($this->warehouseManagerRole()->id);

        $this->actingAs($this->restricted)
            ->post(route('warehouses.access-policy'), ['restrict_to_assigned' => false])
            ->assertForbidden();

        $this->assertTrue($access->organizationRestrictsToAssigned($this->organization->id));
        $this->assertSame([], $access->accessibleWarehouseIds($this->unassigned));
        $this->assertSame(0, $this->policyChanges()->count());
    }

    public function test_an_unassigned_user_who_sees_every_warehouse_only_while_the_policy_is_off_cannot_turn_it_on(): void
    {
        // No assignments and no access_all_warehouses: unrestricted today only
        // because the policy is off, so turning it on would lock them and every
        // other unassigned member out.
        $member = User::factory()->forOrganization($this->organization->id)->create(['name' => 'Unassigned Manager']);
        $member->roles()->attach($this->warehouseManagerRole()->id);

        $access = app(WarehouseAccessService::class);
        $this->assertTrue($member->fresh()->hasPermission('manage_warehouse_users'));
        $this->assertFalse($access->isRestricted($member->fresh()));

        $this->actingAs($member)
            ->get(route('warehouses.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canChangeAccessPolicy', false));

        $this->actingAs($member)
            ->post(route('warehouses.access-policy'), ['restrict_to_assigned' => true])
            ->assertForbidden();

        $this->assertFalse($access->organizationRestrictsToAssigned($this->organization->id));
        $this->assertSame(0, $this->policyChanges()->count());
    }

    public function test_the_setting_is_offered_only_to_users_who_may_change_it(): void
    {
        $this->restricted->roles()->attach($this->warehouseManagerRole()->id);

        $this->actingAs($this->restricted)
            ->get(route('warehouses.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canChangeAccessPolicy', false));

        $this->actingAs($this->admin)
            ->get(route('warehouses.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canChangeAccessPolicy', true));
    }

    public function test_a_user_with_access_to_all_warehouses_can_change_the_setting(): void
    {
        $manager = User::factory()->forOrganization($this->organization->id)->create(['name' => 'Warehouse Lead']);
        $manager->roles()->attach($this->warehouseManagerRole(['access_all_warehouses'])->id);
        // An assignment does not narrow a holder of access_all_warehouses.
        $this->warehouseA->users()->attach($manager->id);

        $this->actingAs($manager)
            ->post(route('warehouses.access-policy'), ['restrict_to_assigned' => true])
            ->assertRedirect();

        $this->assertTrue(app(WarehouseAccessService::class)->organizationRestrictsToAssigned($this->organization->id));
    }

    public function test_a_policy_change_is_recorded_as_a_security_event(): void
    {
        $this->actingAs($this->admin)
            ->post(route('warehouses.access-policy'), ['restrict_to_assigned' => true])
            ->assertRedirect();

        $logs = $this->policyChanges()->get();
        $this->assertCount(1, $logs);
        $this->assertSame($this->organization->id, $logs[0]->organization_id);
        $this->assertSame($this->admin->id, $logs[0]->user_id);
        $this->assertEqualsCanonicalizing(['from' => false, 'to' => true], Arr::except($logs[0]->properties, ['actor_id', 'actor_email', 'actor_name']));

        // Saving the same value again changes nothing and records nothing.
        $this->actingAs($this->admin)
            ->post(route('warehouses.access-policy'), ['restrict_to_assigned' => true])
            ->assertRedirect();

        $this->assertSame(1, $this->policyChanges()->count());
    }

    /**
     * @param  array<int, string>  $extra
     */
    private function warehouseManagerRole(array $extra = []): Role
    {
        return Role::create([
            'name' => 'Warehouse Manager',
            'slug' => 'warehouse-manager-'.uniqid(),
            'organization_id' => $this->organization->id,
            'is_system' => false,
            'permissions' => array_merge(['view_warehouses', 'manage_warehouse_users'], $extra),
        ]);
    }

    private function policyChanges()
    {
        return ActivityLog::where('category', SecurityEvent::CATEGORY)
            ->where('action', 'warehouse.access_policy_changed');
    }
}
