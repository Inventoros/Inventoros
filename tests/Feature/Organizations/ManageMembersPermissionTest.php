<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Enums\Permission;
use App\Models\Role;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

final class ManageMembersPermissionTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_01_000001_grant_manage_members_permission.php';

    public function test_the_migration_grants_and_revokes_only_the_administrator_permission(): void
    {
        $this->seed(RoleSeeder::class);
        $administrator = Role::systemBySlug('system-administrator');
        $manager = Role::systemBySlug('system-manager');
        $this->assertContains('manage_members', $administrator->permissions);
        $administrator->update(['permissions' => ['view_users']]);

        $migration = require database_path(self::MIGRATION);
        $migration->up();
        $migration->up();

        $this->assertSame(['view_users', 'manage_members'], $administrator->fresh()->permissions);
        $this->assertSame($manager->permissions, $manager->fresh()->permissions);

        $migration->down();
        $this->assertSame(['view_users'], $administrator->fresh()->permissions);
    }

    public function test_the_migration_leaves_a_custom_role_with_the_administrator_slug_alone(): void
    {
        $custom = Role::create([
            'name' => 'Local administrator',
            'slug' => 'system-administrator',
            'organization_id' => $this->organization('Alpha')->id,
            'is_system' => false,
            'permissions' => ['view_users'],
        ]);

        $migration = require database_path(self::MIGRATION);
        $migration->up();
        $this->assertSame(['view_users'], $custom->fresh()->permissions);

        $custom->update(['permissions' => ['view_users', 'manage_members']]);
        $migration->down();
        $this->assertSame(['view_users', 'manage_members'], $custom->fresh()->permissions);
    }

    public function test_a_base_manager_needs_a_custom_role_to_manage_members(): void
    {
        $this->seed(RoleSeeder::class);
        $organization = $this->organization('Alpha');
        $manager = $this->homeUser($organization, 'manager');

        $this->assertFalse($manager->hasPermission(Permission::MANAGE_MEMBERS));
        $this->grantInOrganization($manager, $organization, ['manage_members']);
        $this->assertTrue($manager->fresh()->hasPermission(Permission::MANAGE_MEMBERS));
    }

    public function test_a_member_with_the_permission_can_create_a_token_scoped_to_manage_members(): void
    {
        $this->markInstalled();
        $organization = $this->organization('Alpha');
        $member = $this->homeUser($organization, 'member');
        $this->grantInOrganization($member, $organization, ['manage_members']);

        $this->actingAs($member)->post(route('settings.api-tokens.store'), [
            'name' => 'Staffing',
            'abilities' => ['manage_members'],
            'current_password' => 'password',
        ])->assertRedirect(route('settings.api-tokens.index'))->assertSessionHasNoErrors();

        $this->assertSame(['manage_members'], $member->tokens()->sole()->abilities);
    }
}
