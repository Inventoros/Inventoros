<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

final class MembersPageTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
    }

    public function test_members_page_provides_local_access_options_and_row_action_permissions(): void
    {
        $org = $this->organization('Client');
        $other = $this->organization('Operator');
        $manager = $this->homeUser($org, 'member', 'Alice');
        $role = $this->grantInOrganization($manager, $org, ['manage_members']);
        $home = $this->homeUser($org, 'member', 'Bea');
        $guest = $this->homeUser($other, 'member', 'Chen');
        $protected = $this->homeUser($other, 'admin', 'Dana');
        $this->addMember($org, $guest);
        $this->addMember($org, $protected);
        $outsider = $this->homeUser($other, 'member', 'Eli');
        $this->grantInOrganization($outsider, $other, ['view_users']);
        $this->grantInOrganization($protected, $org, ['delete_users']);
        $warehouse = Warehouse::factory()->create(['organization_id' => $org->id]);
        $warehouse->users()->attach([$manager->id, $guest->id]);
        add_page_component('organization.members.index', 'member-actions', [
            'plugin' => 'staffing', 'component' => 'MemberActions', 'permission' => 'manage_members',
        ]);

        $this->actingAs($manager)->get(route('organization.members.index'))
            ->assertDontSee($outsider->email)
            ->assertInertia(fn (Assert $page) => $page->component('Admin/Members/Index')
                ->where('filters', ['search' => null])
                ->where('members.total', 4)->has('members.data', 4)
                ->where('members.data.0.id', $manager->id)->where('members.data.0.can', ['edit' => false, 'remove' => false])
                ->where('members.data.1.id', $home->id)->where('members.data.1.kind', 'home')
                ->where('members.data.1.can', ['edit' => true, 'remove' => false])
                ->where('members.data.2.id', $guest->id)->where('members.data.2.email', $guest->email)
                ->where('members.data.2.kind', 'added')->where('members.data.2.home_organization.name', $other->name)
                ->where('members.data.2.role', 'member')->has('members.data.2.roles', 0)
                ->where('members.data.2.warehouses.0.id', $warehouse->id)->has('members.data.2.joined_at')
                ->where('members.data.2.can', ['edit' => true, 'remove' => true])
                ->where('members.data.3.id', $protected->id)->where('members.data.3.can', ['edit' => false, 'remove' => false])
                ->where('baseRoles', ['member'])->has('roles', 1)->where('roles.0.id', $role->id)
                ->has('warehouses', 1)->has('pendingInvitations', 0)
                ->has('pluginComponents.header')->has('pluginComponents.footer')
                ->where('pluginComponents.memberActions.0.component', 'MemberActions'));
    }

    public function test_users_note_counts_added_members_independently_of_home_user_filters(): void
    {
        $org = $this->organization('Client');
        $other = $this->organization('Operator');
        $actor = $this->homeUser($org);
        $this->homeUser($other);
        $this->actingAs($actor)->get(route('users.index'))
            ->assertInertia(fn (Assert $page) => $page->where('addedMemberCount', 0));

        $this->addMember($org, $this->homeUser($other, 'member', 'Colleague'));
        $this->get(route('users.index', ['search' => 'Colleague']))
            ->assertInertia(fn (Assert $page) => $page->component('Admin/Users/Index')
                ->where('users.total', 0)->where('addedMemberCount', 1));

        $this->addMember($other, $actor, 'admin');
        $this->addMember($other, $this->homeUser($org, 'member'));
        $this->post(route('organizations.switch'), ['organization_id' => $other->id])->assertRedirectToRoute('dashboard');
        $this->get(route('users.index'))
            ->assertInertia(fn (Assert $page) => $page->where('addedMemberCount', 2));
    }

    public function test_account_details_count_other_organizations_without_disclosing_their_names(): void
    {
        $org = $this->organization('Client');
        $actor = $this->homeUser($org);
        $home = $this->homeUser($org, 'member');
        $this->actingAs($actor)->get(route('users.show', $home))
            ->assertInertia(fn (Assert $page) => $page->where('otherOrganizationCount', 0));

        foreach (['Private client A', 'Private client B'] as $name) {
            $this->addMember($this->organization($name), $home);
        }
        $this->get(route('users.show', $home))
            ->assertDontSee('Private client A')->assertDontSee('Private client B')
            ->assertInertia(fn (Assert $page) => $page->component('Admin/Users/Show')
                ->where('otherOrganizationCount', 2)->missing('user.organization_memberships'));
    }
}
