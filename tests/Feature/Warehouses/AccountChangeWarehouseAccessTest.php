<?php

declare(strict_types=1);

namespace Tests\Feature\Warehouses;

use App\Models\Role;
use App\Models\User;
use App\Services\WarehouseAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Whoever sets an account's email or password can sign in as it, so someone
 * limited to some warehouses must not do that to a colleague who sees more.
 */
final class AccountChangeWarehouseAccessTest extends TestCase
{
    use RefreshDatabase, WarehouseAccessFixture;

    private const PASSWORD = ['password' => 'Str0ng-Pass!word1', 'password_confirmation' => 'Str0ng-Pass!word1'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWarehouseAccess();
        $role = Role::create([
            'name' => 'User manager', 'slug' => 'user-manager', 'organization_id' => $this->organization->id,
            'is_system' => false, 'permissions' => ['view_users', 'edit_users'],
        ]);
        $this->restricted->roles()->attach($role->id);
        $this->restricted->unsetRelation('roles');
    }

    private function colleague(array $warehouses = []): User
    {
        $user = User::factory()->forOrganization($this->organization->id)->create(['role' => 'member']);
        $user->warehouses()->sync($warehouses);

        return $user;
    }

    private function change(User $actor, User $target, array $data): TestResponse
    {
        return $this->actingAs($actor->fresh())->put(route('users.update', $target), $data + [
            'name' => 'Renamed', 'email' => $target->email, 'role' => 'member',
        ]);
    }

    public function test_they_cannot_change_the_email_or_password_of_someone_who_sees_every_warehouse(): void
    {
        $target = $this->colleague();

        $this->change($this->restricted, $target, self::PASSWORD)->assertForbidden();
        $this->change($this->restricted, $target, ['email' => 'mine@user.test'])->assertForbidden();

        $this->assertFalse(Hash::check(self::PASSWORD['password'], $target->fresh()->password));
        $this->assertNotSame('mine@user.test', $target->fresh()->email);
    }

    public function test_they_cannot_change_the_password_of_someone_with_another_warehouse(): void
    {
        $this->change($this->restricted, $this->colleague([$this->warehouseB->id]), self::PASSWORD)->assertForbidden();
        $this->change($this->restricted, $this->colleague([$this->warehouseA->id, $this->warehouseB->id]), self::PASSWORD)->assertForbidden();
    }

    public function test_they_may_still_rename_that_colleague(): void
    {
        $target = $this->colleague();

        $this->change($this->restricted, $target, [])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('Renamed', $target->fresh()->name);
    }

    public function test_they_may_change_the_password_of_someone_in_their_own_warehouses(): void
    {
        $target = $this->colleague([$this->warehouseA->id]);

        $this->change($this->restricted, $target, self::PASSWORD)->assertSessionHasNoErrors()->assertRedirect();

        $this->assertTrue(Hash::check(self::PASSWORD['password'], $target->fresh()->password));
    }

    public function test_they_may_change_the_password_of_someone_unassigned_where_that_means_none(): void
    {
        app(WarehouseAccessService::class)->setOrganizationRestrictsToAssigned($this->organization->id, true);

        $this->change($this->restricted, $this->colleague(), self::PASSWORD)->assertSessionHasNoErrors()->assertRedirect();
    }

    public function test_someone_who_sees_every_warehouse_is_not_held_back(): void
    {
        $this->change($this->admin, $this->colleague(), self::PASSWORD)->assertSessionHasNoErrors()->assertRedirect();
    }
}
