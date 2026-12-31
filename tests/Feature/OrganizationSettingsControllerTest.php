<?php

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationSettingsControllerTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $member;

    protected Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        // Mark system as installed
        SystemSetting::set('installed', true, 'boolean');

        // Create test organization
        $this->organization = Organization::create([
            'name' => 'Test Organization',
            'email' => 'test@organization.com',
            'phone' => '123-456-7890',
            'address' => '123 Test St',
            'city' => 'Test City',
            'state' => 'TS',
            'zip' => '12345',
            'country' => 'Test Country',
            'currency' => 'USD',
            'timezone' => 'UTC',
        ]);

        // Create admin user
        $this->admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
        ]);
        $this->admin->forceFill(['role' => 'admin'])->save();

        // Create member user
        $this->member = User::create([
            'name' => 'Member User',
            'email' => 'member@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
        ]);
        $this->member->forceFill(['role' => 'member'])->save();

        // Create system roles if they don't exist
        $this->createSystemRoles();
    }

    protected function createSystemRoles(): void
    {
        // Create basic system roles
        $adminRole = Role::firstOrCreate(
            ['slug' => 'system-administrator'],
            [
                'name' => 'Administrator',
                'description' => 'Full system access',
                'is_system' => true,
                'permissions' => [
                    'view_settings',
                    'manage_organization',
                    'view_products',
                    'view_orders',
                    'view_users',
                    'create_users',
                    'edit_users',
                    'delete_users',
                ],
            ]
        );

        $memberRole = Role::firstOrCreate(
            ['slug' => 'system-member'],
            [
                'name' => 'Member',
                'description' => 'Basic member access',
                'is_system' => true,
                'permissions' => ['view_products', 'view_orders'],
            ]
        );

        // Assign roles to users
        $this->admin->roles()->syncWithoutDetaching([$adminRole->id]);
        $this->member->roles()->syncWithoutDetaching([$memberRole->id]);
    }

    public function test_admin_can_view_organization_settings(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('settings.organization.index'));

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('Settings/Organization/Index')
            ->has('organization')
            ->has('user')
        );
    }

    public function test_member_cannot_view_organization_settings_without_permission(): void
    {
        $response = $this->actingAs($this->member)
            ->get(route('settings.organization.index'));

        // Should be forbidden if the member doesn't have view_settings permission
        $response->assertStatus(403);
    }

    public function test_admin_can_update_general_settings(): void
    {
        $response = $this->actingAs($this->admin)
            ->patch(route('settings.organization.update.general'), [
                'name' => 'Updated Organization',
                'email' => 'updated@organization.com',
                'phone' => '987-654-3210',
                'address' => '456 Updated Ave',
                'city' => 'Updated City',
                'state' => 'UP',
                'zip' => '54321',
                'country' => 'Updated Country',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('success', 'Organization settings updated successfully.');

        $this->assertDatabaseHas('organizations', [
            'id' => $this->organization->id,
            'name' => 'Updated Organization',
            'email' => 'updated@organization.com',
            'phone' => '987-654-3210',
        ]);
    }

    public function test_an_organization_address_longer_than_the_column_holds_is_refused(): void
    {
        $this->actingAs($this->admin)
            ->patch(route('settings.organization.update.general'), [
                'name' => 'Test Organization',
                'address' => str_repeat('a', 70000),
            ])->assertSessionHasErrors('address');

        $this->assertSame('123 Test St', $this->organization->fresh()->address);
    }

    public function test_member_cannot_update_general_settings(): void
    {
        $response = $this->actingAs($this->member)
            ->patch(route('settings.organization.update.general'), [
                'name' => 'Should Not Update',
            ]);

        $response->assertStatus(403);

        $this->assertDatabaseHas('organizations', [
            'id' => $this->organization->id,
            'name' => 'Test Organization', // Should remain unchanged
        ]);
    }

    public function test_admin_can_update_regional_settings(): void
    {
        $response = $this->actingAs($this->admin)
            ->patch(route('settings.organization.update.regional'), [
                'currency' => 'EUR',
                'timezone' => 'Europe/Paris',
                'date_format' => 'd/m/Y',
                'time_format' => 'H:i:s',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('success', 'Regional settings updated successfully.');

        // Refresh the organization and check it was updated
        $this->organization->refresh();
        $this->assertEquals('EUR', $this->organization->currency);
        $this->assertEquals('Europe/Paris', $this->organization->timezone);
    }

    public function test_validation_fails_for_invalid_general_settings(): void
    {
        $response = $this->actingAs($this->admin)
            ->patch(route('settings.organization.update.general'), [
                'name' => '', // Required field
                'email' => 'invalid-email', // Invalid email
            ]);

        $response->assertSessionHasErrors(['name', 'email']);
    }

    public function test_validation_fails_for_invalid_regional_settings(): void
    {
        $response = $this->actingAs($this->admin)
            ->patch(route('settings.organization.update.regional'), [
                'currency' => 'INVALID', // Must be 3 characters max
                'timezone' => '', // Required field
            ]);

        $response->assertSessionHasErrors(['currency', 'timezone']);
    }

    /**
     * Currency and timezone were free text, so a typo ("Europe/Pari",
     * "EURO") was saved and broke money and date formatting. They are now
     * picked from lists and validated against them.
     */
    public function test_regional_settings_offer_currency_and_timezone_lists(): void
    {
        $this->actingAs($this->admin)
            ->get(route('settings.organization.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('currencies', fn ($currencies) => collect($currencies)->pluck('code')->contains('EUR'))
                ->where('timezones', fn ($zones) => collect($zones)->contains('Europe/Paris') && collect($zones)->contains('UTC'))
            );
    }

    public function test_regional_settings_reject_an_unknown_currency_or_timezone(): void
    {
        $this->actingAs($this->admin)
            ->patch(route('settings.organization.update.regional'), [
                'currency' => 'ZZZ',
                'timezone' => 'Europe/Pari',
            ])
            ->assertSessionHasErrors(['currency', 'timezone']);
    }

    public function test_settings_page_receives_explicit_capability_flags(): void
    {
        $this->actingAs($this->admin)
            ->get(route('settings.organization.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Settings/Organization/Index')
                ->where('can.manageOrganization', true)
                ->where('can.viewUsers', true)
                ->where('canManageOrganization', true)
            );
    }

    public function test_viewer_with_view_settings_only_gets_read_only_flags(): void
    {
        $viewerRole = Role::create([
            'name' => 'Settings viewer',
            'slug' => 'settings-viewer',
            'organization_id' => $this->organization->id,
            'permissions' => ['view_settings'],
        ]);
        $this->member->roles()->sync([$viewerRole->id]);

        $this->actingAs($this->member->fresh())
            ->get(route('settings.organization.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('can.manageOrganization', false)
                ->where('can.viewUsers', false)
            );
    }

    public function test_settings_page_does_not_send_the_user_directory(): void
    {
        $viewerRole = Role::create([
            'name' => 'Settings viewer',
            'slug' => 'settings-viewer',
            'organization_id' => $this->organization->id,
            'permissions' => ['view_settings'],
        ]);
        $this->member->roles()->sync([$viewerRole->id]);

        $response = $this->actingAs($this->member->fresh())
            ->get(route('settings.organization.index'));

        $response->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('organization.id', $this->organization->id)
                ->missing('organization.users')
            );
        $this->assertStringNotContainsString('admin@test.com', $response->getContent());
    }

    public function test_non_admin_role_with_manage_organization_can_save_settings_and_portal(): void
    {
        $managerRole = Role::create([
            'name' => 'Org manager',
            'slug' => 'org-manager',
            'organization_id' => $this->organization->id,
            'permissions' => ['view_settings', 'manage_organization'],
        ]);
        $this->member->roles()->sync([$managerRole->id]);
        $member = $this->member->fresh();

        $this->actingAs($member)
            ->patch(route('settings.organization.update.general'), ['name' => 'Renamed Org'])
            ->assertRedirect();
        $this->actingAs($member)
            ->patch(route('settings.organization.update.regional'), ['currency' => 'CAD', 'timezone' => 'America/Toronto'])
            ->assertRedirect();
        $this->actingAs($member)
            ->patch(route('settings.organization.update.portal'), ['portal_enabled' => true])
            ->assertRedirect();

        $this->organization->refresh();
        $this->assertSame('Renamed Org', $this->organization->name);
        $this->assertSame('CAD', $this->organization->currency);
        $this->assertTrue((bool) $this->organization->portal_enabled);
    }

    public function test_the_portal_switch_confirms_in_the_users_language(): void
    {
        $this->admin->forceFill(['notification_preferences' => ['preferences' => ['language' => 'fr']]])->save();

        $this->actingAs($this->admin)
            ->patch(route('settings.organization.update.portal'), ['portal_enabled' => true])
            ->assertSessionHas('success', 'Portail client activé.');

        $this->actingAs($this->admin)
            ->patch(route('settings.organization.update.portal'), ['portal_enabled' => false])
            ->assertSessionHas('success', 'Portail client désactivé.');
    }

    public function test_guest_cannot_access_organization_settings(): void
    {
        $response = $this->get(route('settings.organization.index'));

        $response->assertRedirect(route('login'));
    }
}
