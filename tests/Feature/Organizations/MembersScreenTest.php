<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Models\Auth\Organization;
use App\Models\Auth\OrganizationInvitation;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Organizations\ActiveOrganization;
use App\Services\Organizations\MemberManagementService;
use App\Services\WarehouseAccessService;
use App\Support\RoleAssignmentGuard;
use Closure;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

final class MembersScreenTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    private Organization $org;

    private Organization $other;

    private User $admin;

    private MemberManagementService $members;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        $this->org = $this->organization('Client');
        $this->other = $this->organization('Operator');
        $this->admin = $this->homeUser($this->org, 'admin', 'Alice');
        $this->members = app(MemberManagementService::class);
    }

    private function assertRejected(string $field, Closure $call, ?string $message = null): void
    {
        try {
            $call();
            $this->fail('Expected a validation error for '.$field);
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
            if ($message !== null) {
                $this->assertSame($message, $e->errors()[$field][0]);
            }
        }
    }

    private function warehouse(Organization $org): Warehouse
    {
        return Warehouse::factory()->create(['organization_id' => $org->id]);
    }

    public function test_index_lists_only_active_organization_members_and_their_access_there(): void
    {
        $guest = $this->homeUser($this->other, 'admin', 'Bea');
        $this->addMember($this->org, $guest, 'manager');
        $this->homeUser($this->other, 'member', 'Outsider');
        $role = $this->grantInOrganization($guest, $this->org, ['view_products']);
        $this->grantInOrganization($guest, $this->other, ['view_orders']);
        $warehouse = $this->warehouse($this->org);
        $warehouse->users()->attach($guest);
        $this->warehouse($this->other)->users()->attach($guest);

        $this->actingAs($this->admin)->get(route('organization.members.index'))->assertOk()
            ->assertInertia(fn ($p) => $p->where('members.total', 2)->has('members.data', 2)
                ->where('members.data.0.kind', 'home')->where('members.data.0.id', $this->admin->id)
                ->where('members.data.0.can.edit', false)->where('members.data.0.can.remove', false)
                ->where('members.data.1.kind', 'added')->where('members.data.1.role', 'manager')
                ->where('members.data.1.home_organization.name', $this->other->name)
                ->where('members.data.1.email', $guest->email)->has('members.data.1.joined_at')
                ->has('members.data.1.roles', 1)->where('members.data.1.roles.0.id', $role->id)
                ->has('members.data.1.warehouses', 1)->where('members.data.1.warehouses.0.id', $warehouse->id)
                ->where('members.data.1.can.edit', true)->where('members.data.1.can.remove', true)
                ->has('roles', 1)->has('warehouses', 1));
        $this->get(route('organization.members.index', ['search' => $guest->email]))
            ->assertInertia(fn ($p) => $p->where('members.total', 1)->where('members.data.0.id', $guest->id));
    }

    public function test_permission_is_required_on_every_route_and_in_every_service_entry_point(): void
    {
        $delegate = $this->homeUser($this->other, 'admin');
        $this->addMember($this->org, $delegate);
        $this->actingAs($delegate)->post(route('organizations.switch'), ['organization_id' => $this->org->id])
            ->assertRedirectToRoute('dashboard');
        $actor = app(ActiveOrganization::class)->userIn($delegate, $this->org->id);
        foreach ([
            ['GET', 'organization.members.index'], ['GET', 'organization.members.addable'],
            ['POST', 'organization.members.store'], ['PATCH', 'organization.members.update', $this->admin->id],
            ['DELETE', 'organization.members.destroy', $this->admin->id], ['POST', 'organization.invitations.store'],
        ] as $route) {
            $this->call($route[0], route($route[1], $route[2] ?? []))->assertForbidden();
        }
        foreach ([
            fn () => $this->members->list($actor), fn () => $this->members->addable($actor, ''),
            fn () => $this->members->add($actor, $this->admin, 'member'),
            fn () => $this->members->update($actor, $this->admin, null, [], null),
            fn () => $this->members->remove($actor, $this->admin),
        ] as $call) {
            $this->assertRejected('organization', $call);
        }
    }

    public function test_picker_and_add_share_the_same_eligible_users_including_non_home_colleagues(): void
    {
        $unmanaged = $this->organization('Unmanaged');
        $this->addMember($this->other, $this->admin);
        $this->grantInOrganization($this->admin, $this->other, ['manage_members']);
        $this->addMember($unmanaged, $this->admin, 'manager');
        $stranger = $this->homeUser($unmanaged, 'member', 'Stranger');
        $colleague = $this->homeUser($unmanaged, 'member', 'Colleague');
        $this->addMember($this->other, $colleague);
        $homeColleague = $this->homeUser($this->other, 'member', 'Home');
        $disabled = $this->organization('Disabled');
        $this->addMember($disabled, $this->admin, 'admin');
        $this->homeUser($disabled, 'member');
        $disabled->update(['is_active' => false]);
        $role = $this->grantInOrganization($this->admin, $this->org, ['view_orders']);
        $warehouse = $this->warehouse($this->org);

        $this->actingAs($this->admin)->getJson(route('organization.members.addable'))->assertOk()
            ->assertJsonCount(2, 'users')->assertJsonPath('users.0.id', $colleague->id)->assertJsonPath('users.1.id', $homeColleague->id);
        $this->getJson(route('organization.members.addable', ['search' => $stranger->email]))->assertExactJson(['users' => []]);
        $unavailable = $this->postJson(route('organization.members.store'), ['user_id' => $stranger->id, 'role' => 'member'])
            ->assertUnprocessable()->assertJsonValidationErrors('user_id')->json('errors');
        $this->postJson(route('organization.members.store'), ['user_id' => 999999, 'role' => 'member'])
            ->assertUnprocessable()->assertJsonPath('errors', $unavailable);
        $this->assertRejected('user_id', fn () => $this->members->add($this->admin, $stranger, 'member'));

        $this->post(route('organization.members.store'), ['user_id' => $colleague->id, 'role' => 'manager',
            'role_ids' => [$role->id], 'warehouse_ids' => [$warehouse->id]])->assertRedirectToRoute('organization.members.index');
        $this->assertDatabaseHas('organization_user', ['user_id' => $colleague->id, 'organization_id' => $this->org->id, 'role' => 'manager']);
        $this->assertDatabaseHas('role_user', ['user_id' => $colleague->id, 'organization_id' => $this->org->id, 'role_id' => $role->id]);
        $this->assertDatabaseHas('warehouse_user', ['user_id' => $colleague->id, 'warehouse_id' => $warehouse->id]);
        $this->getJson(route('organization.members.addable', ['search' => $colleague->email]))->assertExactJson(['users' => []]);
        $this->assertRejected('user_id', fn () => $this->members->add($this->admin, $colleague, 'admin'));
    }

    public function test_service_rejects_ungrantable_roles_on_add_and_update(): void
    {
        $manager = $this->homeUser($this->org, 'manager');
        $this->grantInOrganization($manager, $this->org, ['manage_members']);
        $this->addMember($this->other, $manager, 'admin');
        $target = $this->homeUser($this->other, 'member');
        $powerful = $this->grantInOrganization($this->admin, $this->org, ['delete_users']);
        $foreign = $this->grantInOrganization($manager, $this->other, []);
        $this->seed(RoleSeeder::class);
        $systemManager = Role::systemBySlug('system-manager');
        $existing = $this->homeUser($this->other, 'member');
        $this->addMember($this->org, $existing);

        foreach ([['admin', []], ['manager', []], ['member', [$powerful->id]], ['member', [$systemManager->id]], ['member', [$foreign->id]]] as [$role, $ids]) {
            $field = $ids === [] ? 'role' : 'role_ids';
            $this->assertRejected($field, fn () => $this->members->add($manager, $target, $role, $ids));
            $this->assertRejected($field, fn () => $this->members->update($manager, $existing, $role, $ids, null));
        }
        $this->assertDatabaseMissing('organization_user', ['organization_id' => $this->org->id, 'user_id' => $target->id]);
        $this->assertDatabaseHas('organization_user', ['organization_id' => $this->org->id, 'user_id' => $existing->id, 'role' => 'member']);
    }

    public function test_picker_search_is_applied_before_the_twenty_result_limit(): void
    {
        $this->addMember($this->other, $this->admin, 'admin');
        for ($i = 0; $i < 20; $i++) {
            $this->homeUser($this->other, 'member', 'Colleague'.$i);
        }
        $last = $this->homeUser($this->other, 'member', 'Zoe');
        $this->assertCount(20, $this->members->addable($this->admin, ''));
        $this->assertSame([$last->id], $this->members->addable($this->admin, $last->email)->pluck('id')->all());
    }

    public function test_a_switched_admin_changes_only_the_guest_membership_and_invalid_grants_roll_back(): void
    {
        $this->addMember($this->other, $this->admin, 'admin');
        $guest = $this->homeUser($this->org, 'member');
        $this->addMember($this->other, $guest);
        $role = $this->grantInOrganization($this->admin, $this->other, []);
        $warehouse = $this->warehouse($this->other);
        $this->actingAs($this->admin)->post(route('organizations.switch'), ['organization_id' => $this->other->id])
            ->assertRedirectToRoute('dashboard');

        $this->patch(route('organization.members.update', $guest), [
            'role' => 'manager', 'role_ids' => [$role->id], 'warehouse_ids' => [$warehouse->id],
        ])->assertRedirectToRoute('organization.members.index')->assertSessionHasNoErrors();
        $this->patchJson(route('organization.members.update', $guest), [
            'role' => 'admin', 'role_ids' => [999999], 'warehouse_ids' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors('role_ids');

        $this->assertDatabaseHas('organization_user', ['user_id' => $guest->id, 'organization_id' => $this->other->id, 'role' => 'manager']);
        $this->assertDatabaseHas('role_user', ['user_id' => $guest->id, 'organization_id' => $this->other->id, 'role_id' => $role->id]);
        $this->assertDatabaseHas('warehouse_user', ['user_id' => $guest->id, 'warehouse_id' => $warehouse->id]);
        $this->assertSame('member', $guest->fresh()->role);
        $this->assertSame($this->org->id, $guest->fresh()->organization_id);
    }

    #[TestWith(['home'])]
    #[TestWith(['active'])]
    #[TestWith(['third'])]
    public function test_a_delegate_cannot_edit_or_remove_an_admin_in_any_of_the_members_organizations(string $where): void
    {
        $manager = $this->homeUser($this->org, 'manager');
        $this->grantInOrganization($manager, $this->org, ['manage_members']);
        $target = $this->homeUser($this->other, $where === 'home' ? 'admin' : 'member', 'Zoe');
        $this->addMember($this->org, $target, $where === 'active' ? 'admin' : 'member');
        if ($where === 'third') {
            $this->addMember($this->organization('Third'), $target, 'admin');
        }

        $this->assertRejected('member', fn () => $this->members->update($manager, $target, null, [], null));
        $this->assertRejected('member', fn () => $this->members->remove($manager, $target));
        $this->assertSame(['edit' => false, 'remove' => false], $this->members->list($manager, $target->email)->items()[0]['can']);
    }

    public function test_self_edits_and_withdrawals_are_refused_even_for_an_added_administrator(): void
    {
        $this->addMember($this->other, $this->admin, 'admin');
        $actor = app(ActiveOrganization::class)->userIn($this->admin, $this->other->id);
        $this->assertRejected('member', fn () => $this->members->update($actor, $this->admin, 'member', [], []));
        $this->assertRejected('member', fn () => $this->members->remove($actor, $this->admin));
    }

    public function test_home_members_can_receive_roles_and_warehouses_but_cannot_be_demoted_or_withdrawn(): void
    {
        $home = $this->homeUser($this->org, 'manager');
        $role = $this->grantInOrganization($this->admin, $this->org, []);
        $warehouse = $this->warehouse($this->org);
        $this->assertRejected('organization', fn () => $this->members->update($this->admin, $home, 'member', [], null));
        $this->assertRejected('organization', fn () => $this->members->remove($this->admin, $home));
        $this->actingAs($this->admin)->patch(route('organization.members.update', $home),
            ['role_ids' => [$role->id], 'warehouse_ids' => [$warehouse->id]])->assertSessionHasNoErrors()->assertRedirectToRoute('organization.members.index');
        $this->assertSame('manager', $home->fresh()->role);
        $this->assertDatabaseHas('role_user', ['user_id' => $home->id, 'organization_id' => $this->org->id, 'role_id' => $role->id]);
        $this->assertDatabaseHas('warehouse_user', ['user_id' => $home->id, 'warehouse_id' => $warehouse->id]);
    }

    public function test_service_preserves_the_last_base_administrator(): void
    {
        $this->seed(RoleSeeder::class);
        // The system Administrator role authorizes the actor, but only a base
        // admin counts towards the membership service's last-admin invariant.
        $this->admin->update(['role' => 'member']);
        $this->admin->assignRole('system-administrator');
        $last = $this->homeUser($this->other, 'member');
        $this->addMember($this->org, $last, 'admin');
        $message = 'Cannot remove the last administrator of the organization.';
        $this->assertRejected('role', fn () => $this->members->update($this->admin, $last, 'manager', [], null), $message);
        $this->assertRejected('role', fn () => $this->members->remove($this->admin, $last), $message);
        $this->assertFalse($this->members->list($this->admin, $last->email)->items()[0]['can']['remove']);
    }

    public function test_warehouse_changes_require_delegation_and_live_accessible_warehouses_on_add_and_update(): void
    {
        $delegate = $this->homeUser($this->org, 'member');
        $this->grantInOrganization($delegate, $this->org, ['manage_members']);
        $this->addMember($this->other, $delegate, 'admin');
        $guest = $this->homeUser($this->other, 'member');
        $home = $this->homeUser($this->org, 'member');
        $allowed = $this->warehouse($this->org);
        $hidden = $this->warehouse($this->org);
        $foreign = $this->warehouse($this->other);
        $deleted = $this->warehouse($this->org);
        $deleted->delete();
        $allowed->users()->attach($delegate);
        $hidden->users()->attach($home);

        $this->assertRejected('warehouse_ids', fn () => $this->members->add($delegate, $guest, 'member', [], [$allowed->id]));
        $this->assertRejected('warehouse_ids', fn () => $this->members->update($delegate, $home, null, [], []));
        $this->grantInOrganization($delegate, $this->org, ['manage_warehouse_users']);
        foreach ([$hidden, $foreign, $deleted] as $invalid) {
            $this->assertRejected('warehouse_ids', fn () => $this->members->add($delegate, $guest, 'member', [], [$invalid->id]));
            $this->assertRejected('warehouse_ids', fn () => $this->members->update($delegate, $home, null, [], [$invalid->id]));
        }
        $this->assertRejected('warehouse_ids', fn () => $this->members->update($this->admin, $home, null, [], [$foreign->id]));
        $this->members->update($delegate, $home, null, [], [$allowed->id]);
        $this->members->add($delegate, $guest, 'member', [], [$allowed->id]);
        $this->assertDatabaseHas('warehouse_user', ['warehouse_id' => $hidden->id, 'user_id' => $home->id]);
        $this->assertDatabaseHas('warehouse_user', ['warehouse_id' => $allowed->id, 'user_id' => $home->id]);
        $this->assertDatabaseHas('warehouse_user', ['warehouse_id' => $allowed->id, 'user_id' => $guest->id]);
    }

    public function test_a_restricted_manager_cannot_remove_their_own_last_assignment_or_widen_a_colleagues_access(): void
    {
        $delegate = $this->homeUser($this->org, 'member');
        $this->grantInOrganization($delegate, $this->org, ['manage_members', 'manage_warehouse_users']);
        $guest = $this->homeUser($this->other, 'member');
        $this->addMember($this->org, $guest);
        $warehouse = $this->warehouse($this->org);
        $warehouse->users()->attach([$delegate->id, $guest->id]);
        $this->assertRejected('member', fn () => $this->members->update($delegate, $delegate, null, [], []));
        $this->assertRejected('warehouse_ids', fn () => $this->members->update($delegate, $guest, null, [], []));
        $this->members->update($delegate, $guest, null, [], null);
        $this->assertDatabaseHas('warehouse_user', ['warehouse_id' => $warehouse->id, 'user_id' => $guest->id]);
        app(WarehouseAccessService::class)->setOrganizationRestrictsToAssigned($this->org->id, true);
        $this->members->update($delegate, $guest, null, [], []);
        $this->assertDatabaseMissing('warehouse_user', ['warehouse_id' => $warehouse->id, 'user_id' => $guest->id]);
        $this->assertDatabaseHas('warehouse_user', ['warehouse_id' => $warehouse->id, 'user_id' => $delegate->id]);
    }

    public function test_token_abilities_are_retained_when_rechecking_the_manager(): void
    {
        $guest = $this->homeUser($this->other, 'member');
        $this->addMember($this->org, $guest);
        $scoped = $this->admin->fresh()->withAccessToken($this->admin->createToken('Members', ['manage_members'])->accessToken);
        $this->assertRejected('role', fn () => $this->members->update($scoped, $guest, 'admin', [], null), RoleAssignmentGuard::SCOPED_TOKEN_MESSAGE);
        $this->assertRejected('warehouse_ids', fn () => $this->members->update($scoped, $guest, null, [], []));
        $reader = $this->admin->fresh()->withAccessToken($this->admin->createToken('Reader', ['view_users'])->accessToken);
        $this->assertRejected('organization', fn () => $this->members->list($reader));
    }

    public function test_withdrawal_cleans_up_only_the_active_organizations_membership_roles_warehouses_and_tokens(): void
    {
        $guest = $this->homeUser($this->other, 'member');
        $this->addMember($this->org, $guest, 'manager');
        $localRole = $this->grantInOrganization($guest, $this->org, []);
        $homeRole = $this->grantInOrganization($guest, $this->other, []);
        $localWarehouse = $this->warehouse($this->org);
        $homeWarehouse = $this->warehouse($this->other);
        $localWarehouse->users()->attach($guest);
        $homeWarehouse->users()->attach($guest);
        $localToken = app(ActiveOrganization::class)->userIn($guest, $this->org->id)->createToken('Client')->accessToken;
        $homeToken = $guest->createToken('Home')->accessToken;

        $this->actingAs($this->admin)->delete(route('organization.members.destroy', $guest))->assertRedirectToRoute('organization.members.index');
        foreach ([
            ['organization_user', 'organization_id', $this->org->id, $this->other->id],
            ['role_user', 'role_id', $localRole->id, $homeRole->id],
            ['warehouse_user', 'warehouse_id', $localWarehouse->id, $homeWarehouse->id],
        ] as [$table, $key, $removed, $kept]) {
            $this->assertDatabaseMissing($table, ['user_id' => $guest->id, $key => $removed]);
            $this->assertDatabaseHas($table, ['user_id' => $guest->id, $key => $kept]);
        }
        $this->assertModelMissing($localToken);
        $this->assertModelExists($homeToken);
        $this->assertModelExists($guest);
    }

    #[TestWith(['update'])]
    #[TestWith(['remove'])]
    public function test_a_foreign_target_is_not_found_on_the_route_and_in_the_service(string $action): void
    {
        $outsider = $this->homeUser($this->other);
        $this->actingAs($this->admin);
        $this->expectException(ModelNotFoundException::class);
        if ($action === 'update') {
            $this->patch(route('organization.members.update', $outsider), [])->assertNotFound();
            $this->members->update($this->admin, $outsider, null, [], null);
        } else {
            $this->delete(route('organization.members.destroy', $outsider))->assertNotFound();
            $this->members->remove($this->admin, $outsider);
        }
    }

    public function test_a_write_from_an_old_tab_does_not_edit_the_member(): void
    {
        $guest = $this->homeUser($this->other);
        $this->addMember($this->org, $guest);
        $this->actingAs($this->admin)->withHeader('X-Inventoros-Organization', (string) $this->other->id)
            ->patchJson(route('organization.members.update', $guest), ['role' => 'admin', 'role_ids' => []])
            ->assertConflict()->assertJsonPath('error', 'organization_changed');
        $this->assertDatabaseHas('organization_user', ['user_id' => $guest->id, 'organization_id' => $this->org->id, 'role' => 'member']);
    }

    public function test_invites_have_the_same_sender_response_and_only_local_pending_rows_can_be_managed(): void
    {
        Mail::fake();
        $existing = $this->homeUser($this->other, 'member');
        $this->actingAs($this->admin);
        foreach (['new@example.test', $existing->email] as $email) {
            $this->post(route('organization.invitations.store'), ['email' => $email, 'role' => 'member'])
                ->assertRedirectToRoute('organization.members.index')->assertSessionHas('success', 'Invitation sent.');
        }
        $this->assertDatabaseMissing('users', ['email' => 'new@example.test']);
        $this->assertDatabaseMissing('organization_user', ['user_id' => $existing->id, 'organization_id' => $this->org->id]);
        $invitation = OrganizationInvitation::where('email', $existing->email)->sole();
        $originalHash = $invitation->token_hash;
        $this->get(route('organization.members.index'))->assertInertia(fn ($p) => $p->has('pendingInvitations', 2)
            ->where('pendingInvitations.0.email', $existing->email)->missing('pendingInvitations.0.token_hash')->missing('pendingInvitations.0.accepted_user_id'));
        $this->post(route('organization.invitations.resend', $invitation))->assertRedirectToRoute('organization.members.index');
        $this->assertNotSame($originalHash, $invitation->refresh()->token_hash);

        $this->actingAs($this->homeUser($this->other))->get(route('organization.members.index'))
            ->assertInertia(fn ($p) => $p->has('pendingInvitations', 0));
        $this->post(route('organization.invitations.resend', $invitation))->assertNotFound();
        $this->delete(route('organization.invitations.destroy', $invitation))->assertNotFound();
        $this->actingAs($existing)->post(route('organization.invitations.resend', $invitation))->assertForbidden();
        $this->delete(route('organization.invitations.destroy', $invitation))->assertForbidden();
        $this->actingAs($this->admin)->delete(route('organization.invitations.destroy', $invitation))->assertRedirectToRoute('organization.members.index');
        $this->assertNotNull($invitation->refresh()->revoked_at);
        $this->post(route('organization.invitations.resend', $invitation))->assertNotFound();
        $this->get(route('organization.members.index'))->assertInertia(fn ($p) => $p->has('pendingInvitations', 1));
    }
}
