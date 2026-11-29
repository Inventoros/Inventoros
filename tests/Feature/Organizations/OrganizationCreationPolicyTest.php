<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Models\User;
use App\Support\OrganizationCreation;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

final class OrganizationCreationPolicyTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    public static function creationModes(): array
    {
        return [
            'installation' => ['installation', 'installation', true, false],
            'administrators' => ['administrators', 'administrators', true, true],
            'off' => ['off', 'off', false, false],
            'unknown' => ['unknown', 'installation', true, false],
        ];
    }

    #[DataProvider('creationModes')]
    public function test_the_creation_mode_determines_which_admins_can_create_organizations(
        string $setting,
        string $expectedMode,
        bool $installationAllowed,
        bool $otherAllowed,
    ): void {
        config(['organizations.creation' => $setting, 'plugins.admin_organization_id' => null]);
        $installationAdmin = $this->homeUser($this->organization('Installation'));
        $otherAdmin = $this->homeUser($this->organization('Other'));

        $this->assertSame($expectedMode, OrganizationCreation::mode());
        $this->assertSame($installationAllowed, OrganizationCreation::allows($installationAdmin));
        $this->assertSame($otherAllowed, OrganizationCreation::allows($otherAdmin));
        $this->assertFalse(OrganizationCreation::allows(null));
    }

    public function test_a_manager_with_manage_organization_cannot_create_organizations(): void
    {
        config(['organizations.creation' => 'administrators']);
        $organization = $this->organization('Installation');
        $manager = $this->homeUser($organization, 'manager');
        $this->grantInOrganization($manager, $organization, ['manage_organization']);

        $this->assertTrue($manager->hasPermission('manage_organization'));
        $this->assertFalse(OrganizationCreation::allows($manager));

        $this->seed(RoleSeeder::class);
        $manager->assignRole('system-administrator');
        $this->assertTrue($manager->isAdmin());
        $this->assertFalse(OrganizationCreation::allows($manager));
    }

    public function test_an_admin_without_an_organization_cannot_create_one(): void
    {
        config(['organizations.creation' => 'administrators']);
        $admin = User::factory()->admin()->create(['organization_id' => null]);

        $this->assertFalse(OrganizationCreation::allows($admin));
    }

    public function test_a_full_access_api_token_cannot_create_organizations(): void
    {
        $admin = $this->homeUser($this->organization('Installation'));
        $token = $admin->createToken('Full access', ['*'])->accessToken;

        foreach (['installation', 'administrators'] as $mode) {
            config(['organizations.creation' => $mode]);
            $this->assertTrue(OrganizationCreation::allows($admin));
            $this->assertFalse(OrganizationCreation::allows($admin->fresh()->withAccessToken($token)));
        }
    }

    #[TestWith(['admin', true])]
    #[TestWith(['member', false])]
    public function test_the_shared_capability_uses_the_active_organization_after_a_switch(string $role, bool $allowedInAdministratorsMode): void
    {
        $this->markInstalled();
        $other = $this->organization('Other');
        $installation = $this->organization('Installation');
        config(['plugins.admin_organization_id' => $installation->id]);
        $admin = $this->homeUser($installation);
        $this->addMember($other, $admin, $role);

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('auth.canCreateOrganizations', true));
        $this->post(route('organizations.switch'), ['organization_id' => $other->id])
            ->assertRedirect(route('dashboard'));

        $this->get(route('dashboard'))->assertOk()->assertInertia(fn ($page) => $page
            ->where('auth.organization.id', $other->id)
            ->where('auth.canCreateOrganizations', false));

        config(['organizations.creation' => 'administrators']);
        $this->get(route('dashboard'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('auth.canCreateOrganizations', $allowedInAdministratorsMode));
    }
}
