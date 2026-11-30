<?php

declare(strict_types=1);

namespace Tests\Feature\Warehouses;

use App\Imports\UsersImport;
use App\Models\Role;
use App\Models\User;
use App\Services\UserManagementService;
use App\Services\WarehouseAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * A user with no warehouses sees every warehouse, so someone limited to some
 * warehouses must not be able to create an account that sees them all.
 */
final class NewUserWarehouseAccessTest extends TestCase
{
    use RefreshDatabase, WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWarehouseAccess();
        Notification::fake();
        $role = Role::create([
            'name' => 'User manager', 'slug' => 'user-manager', 'organization_id' => $this->organization->id,
            'is_system' => false, 'permissions' => ['view_users', 'create_users', 'import_data'],
        ]);
        $this->restricted->roles()->attach($role->id);
        $this->restricted->unsetRelation('roles');
    }

    private function created(User $actor): User
    {
        return app(UserManagementService::class)->create($actor, [
            'name' => 'New', 'email' => uniqid().'@user.test', 'password' => 'secret-password', 'role' => 'member',
        ]);
    }

    /** @return int[]|null */
    private function access(User $user): ?array
    {
        return app(WarehouseAccessService::class)->accessibleWarehouseIds($user->fresh());
    }

    public function test_a_user_created_by_someone_limited_to_some_warehouses_gets_those(): void
    {
        $expected = $this->access($this->restricted);

        $this->assertNotEmpty($expected);
        $this->assertSame($expected, $this->access($this->created($this->restricted)));
    }

    public function test_a_user_imported_by_someone_limited_to_some_warehouses_gets_those(): void
    {
        $import = new UsersImport($this->restricted, false);
        $import->collection(new Collection([collect(['name' => 'New', 'email' => 'imported@user.test', 'role' => 'member'])]));

        $this->assertSame([], $import->getStats()['errors']);
        $this->assertSame($this->access($this->restricted), $this->access(User::where('email', 'imported@user.test')->sole()));
    }

    public function test_a_user_created_by_someone_who_sees_every_warehouse_is_not_limited(): void
    {
        $this->assertNull($this->access($this->created($this->admin)));
    }

    public function test_no_warehouses_are_assigned_where_unassigned_users_see_none(): void
    {
        app(WarehouseAccessService::class)->setOrganizationRestrictsToAssigned($this->organization->id, true);

        $this->assertSame([], $this->access($this->created($this->restricted)));
    }
}
