<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Organizations\OrganizationMembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

final class SyncAccessTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    public function test_guest_assignments_hook_and_audit_belong_to_the_target_organization(): void
    {
        $a = $this->organization('Alpha');
        $b = $this->organization('Beta');
        $user = $this->homeUser($a, 'member');
        $actor = $this->homeUser($a);
        $this->addMember($b, $user);
        $homeRole = $this->grantInOrganization($user, $a, ['view_orders']);
        $oldRole = $this->grantInOrganization($user, $b, ['view_products']);
        $systemRole = Role::create(['name' => 'Global', 'slug' => 'global', 'is_system' => true]);
        $user->roles()->attach($systemRole->id);
        $homeWarehouse = Warehouse::factory()->create(['organization_id' => $a->id]);
        $oldWarehouse = Warehouse::factory()->create(['organization_id' => $b->id]);
        $newWarehouse = Warehouse::factory()->create(['organization_id' => $b->id]);
        $user->warehouses()->attach([$homeWarehouse->id, $oldWarehouse->id]);
        $this->actingAs($actor);
        $seen = [];
        add_action('organization_member_access_changed', function (int $org, User $member, array $changes, User $actor) use (&$seen) {
            $seen[] = [$org, $member->id, $member->organization_id, $changes, $actor->id];
        });

        $service = app(OrganizationMembershipService::class);
        DB::beginTransaction();
        $changes = $service->syncAccess($b, $user, [$systemRole->id], [$newWarehouse->id], $actor);
        $this->assertSame([], $seen);
        DB::commit();

        $this->assertSame([
            'roles' => ['attached' => [$systemRole->id], 'detached' => [$oldRole->id]],
            'warehouses' => ['attached' => [$newWarehouse->id], 'detached' => [$oldWarehouse->id]],
        ], $changes);
        $this->assertSame([[$b->id, $user->id, $b->id, $changes, $actor->id]], $seen);
        $accessLog = ActivityLog::where('action', 'membership.access_changed')->sole();
        $this->assertSame($b->id, $accessLog->organization_id);
        $this->assertSame($actor->id, $accessLog->user_id);
        $this->assertSame($changes, Arr::except($accessLog->properties, ['actor_id', 'actor_email', 'actor_name', 'os_user', 'host']));
        $rolesLog = ActivityLog::where('action', 'user.roles_synced')->sole();
        $this->assertSame($b->id, $rolesLog->organization_id);
        $this->assertSame(['roles_added' => [$systemRole->name], 'roles_removed' => [$oldRole->name]], Arr::except($rolesLog->properties, ['actor_id', 'actor_email', 'actor_name', 'os_user', 'host']));

        // The same global role is held in both organizations. Removing it in B must preserve its pivot in A.
        $service->syncAccess($b, $user, [], [], $actor);
        $this->assertEqualsCanonicalizing([$homeRole->id, $systemRole->id], $user->roles()->pluck('roles.id')->all());
        $this->assertDatabaseMissing('role_user', ['user_id' => $user->id, 'organization_id' => $b->id]);
        $this->assertSame([$homeWarehouse->id], DB::table('warehouse_user')->where('user_id', $user->id)->pluck('warehouse_id')->all());
    }

    public function test_home_access_can_change_and_null_preserves_warehouse_assignments(): void
    {
        $home = $this->organization('Home');
        $user = $this->homeUser($home, 'member');
        $role = $this->grantInOrganization($user, $home, ['view_products']);
        $warehouse = Warehouse::factory()->create(['organization_id' => $home->id]);
        $user->warehouses()->attach($warehouse->id);
        $service = app(OrganizationMembershipService::class);
        $changes = $service->syncAccess($home, $user, [], null);

        $this->assertSame(['attached' => [], 'detached' => [$role->id]], $changes['roles']);
        $this->assertSame(['attached' => [], 'detached' => []], $changes['warehouses']);
        $this->assertDatabaseHas('warehouse_user', ['user_id' => $user->id, 'warehouse_id' => $warehouse->id]);

        DB::beginTransaction();
        $service->syncAccess($home, $user, [], []);
        DB::rollBack();
        $this->assertDatabaseHas('warehouse_user', ['user_id' => $user->id, 'warehouse_id' => $warehouse->id]);
        $service->syncAccess($home, $user, [], [$warehouse->id]);
        $this->assertSame(1, ActivityLog::where('action', 'membership.access_changed')->count());
    }

    public static function invalidAssignments(): array
    {
        return [['role_ids'], ['warehouse_ids'], ['user']];
    }

    #[DataProvider('invalidAssignments')]
    public function test_invalid_assignments_leave_access_and_audit_intact(string $field): void
    {
        $a = $this->organization('Alpha');
        $b = $this->organization('Beta');
        $user = $this->homeUser($a);
        $foreignRole = $this->grantInOrganization($user, $a, ['view_products']);
        $foreignWarehouse = Warehouse::factory()->create(['organization_id' => $a->id]);
        if ($field !== 'user') {
            $this->addMember($b, $user);
            $this->grantInOrganization($user, $b, ['view_orders']);
        }
        $before = DB::table('role_user')->orderBy('id')->pluck('id')->all();
        $seen = [];
        add_action('organization_member_access_changed', function ($organizationId) use (&$seen) {
            $seen[] = $organizationId;
        });

        try {
            app(OrganizationMembershipService::class)->syncAccess($b, $user,
                $field === 'role_ids' ? [$foreignRole->id] : [],
                $field === 'warehouse_ids' ? [$foreignWarehouse->id] : []);
            $this->fail("Expected validation to reject {$field}.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }

        $this->assertSame($before, DB::table('role_user')->orderBy('id')->pluck('id')->all());
        $this->assertDatabaseCount('warehouse_user', 0);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'membership.access_changed']);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'user.roles_synced']);
        $this->assertSame([], $seen);
    }
}
