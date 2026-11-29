<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Models\Auth\Organization;
use App\Models\Auth\OrganizationInvitation;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Organizations\MemberManagementService;
use App\Services\Organizations\OrganizationInvitationService;
use App\Services\Organizations\OrganizationMembershipService;
use App\Services\WarehouseAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

/**
 * Ways an invitation or a new membership could give more access than the
 * person granting it meant, or had.
 */
final class InvitationAccessTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    private Organization $client;

    private Organization $operator;

    private User $admin;

    private OrganizationInvitationService $invitations;

    private MemberManagementService $members;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        Mail::fake();
        $this->client = $this->organization('Client');
        $this->operator = $this->organization('Operator');
        $this->admin = $this->homeUser($this->client, 'admin', 'Alice');
        $this->invitations = app(OrganizationInvitationService::class);
        $this->members = app(MemberManagementService::class);
    }

    private function warehouse(): Warehouse
    {
        return Warehouse::factory()->create(['organization_id' => $this->client->id]);
    }

    /** A member manager in the client organization limited to one warehouse. */
    private function restrictedManager(Warehouse $warehouse, array $permissions = ['manage_members']): User
    {
        $manager = $this->homeUser($this->client, 'member', 'Dana');
        $this->grantInOrganization($manager, $this->client, $permissions);
        $warehouse->users()->attach($manager);

        return $manager;
    }

    private function isClientMember(User $user): bool
    {
        return app(OrganizationMembershipService::class)->isMember($user, $this->client->id);
    }

    public function test_an_email_changed_by_an_administrator_cannot_claim_an_invitation_in_the_app(): void
    {
        $mallory = $this->homeUser($this->operator, 'admin', 'Mallory');
        $puppet = $this->homeUser($this->operator, 'member', 'Puppet');
        $puppet->markEmailAsVerified();
        $this->actingAs($mallory)->put(route('users.update', $puppet), [
            'name' => 'Puppet', 'email' => 'bob@bigco.test', 'role' => 'member',
        ])->assertSessionHasNoErrors();
        $this->assertSame('bob@bigco.test', $puppet->fresh()->email);
        $this->app['auth']->forgetGuards();
        $invitation = $this->invitations->invite($this->admin, 'bob@bigco.test', 'Bob', 'admin');

        $this->actingAs($puppet->fresh())->post(route('account.invitations.accept', $invitation))
            ->assertSessionHasErrors('invitation');

        $this->assertFalse($puppet->fresh()->hasVerifiedEmail());
        $this->assertFalse($this->isClientMember($puppet));
    }

    public function test_an_update_that_only_changes_the_case_of_an_email_keeps_it_verified(): void
    {
        $user = $this->homeUser($this->client, 'member');
        $user->markEmailAsVerified();

        $user->update(['email' => strtoupper($user->email)]);

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_an_email_verified_in_the_same_change_stays_verified(): void
    {
        $user = $this->homeUser($this->client, 'member');
        $user->markEmailAsVerified();

        $user->forceFill(['email' => 'new@user.test', 'email_verified_at' => now()->addMinute()])->save();

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    #[TestWith([null])]
    #[TestWith([[]])]
    public function test_a_restricted_manager_cannot_invite_someone_into_every_warehouse(?array $warehouseIds): void
    {
        $manager = $this->restrictedManager($this->warehouse(), ['manage_members', 'manage_warehouse_users']);

        try {
            $this->invitations->invite($manager, 'second@delegate.test', null, 'member', [], $warehouseIds);
            $this->fail('The invitation grants access to every warehouse.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('warehouse_ids', $e->errors());
        }
        $this->assertDatabaseCount('organization_invitations', 0);
    }

    public function test_a_restricted_manager_can_invite_into_their_own_warehouse(): void
    {
        $warehouse = $this->warehouse();
        $manager = $this->restrictedManager($warehouse, ['manage_members', 'manage_warehouse_users']);

        $this->invitations->invite($manager, 'second@delegate.test', null, 'member', [], [$warehouse->id]);

        $this->assertDatabaseCount('organization_invitations', 1);
    }

    public function test_a_restricted_manager_can_invite_when_unassigned_people_see_no_warehouse(): void
    {
        $manager = $this->restrictedManager($this->warehouse());
        app(WarehouseAccessService::class)->setOrganizationRestrictsToAssigned($this->client->id, true);

        $this->invitations->invite($manager, 'second@delegate.test', null, 'member');

        $this->assertDatabaseCount('organization_invitations', 1);
    }

    public function test_acceptance_is_refused_when_the_inviter_has_since_been_restricted(): void
    {
        $manager = $this->homeUser($this->client, 'member', 'Dana');
        $this->grantInOrganization($manager, $this->client, ['manage_members']);
        $invitation = $this->invitations->invite($manager, 'new@hire.test', null, 'member');
        $this->warehouse()->users()->attach($manager);

        try {
            $this->invitations->acceptAsNew($invitation, 'New', 'A-strong-password42!');
            $this->fail('The invitation grants more than its sender has.');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('users', ['email' => 'new@hire.test']);
        }
    }

    #[TestWith([null])]
    #[TestWith([[]])]
    public function test_a_restricted_manager_cannot_add_someone_to_every_warehouse(?array $warehouseIds): void
    {
        $manager = $this->restrictedManager($this->warehouse(), ['manage_members', 'manage_warehouse_users']);
        $this->addMember($this->operator, $manager, 'admin');
        $colleague = $this->homeUser($this->operator, 'member');

        try {
            $this->members->add($manager, $colleague, 'member', [], $warehouseIds);
            $this->fail('The new member can access every warehouse.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('warehouse_ids', $e->errors());
        }
        $this->assertFalse($this->isClientMember($colleague));
    }

    public function test_an_invitation_whose_warehouses_were_all_deleted_cannot_be_accepted(): void
    {
        $warehouse = $this->warehouse();
        $this->warehouse();
        $invitation = $this->invitations->invite($this->admin, 'lee@example.test', 'Lee', 'member', [], [$warehouse->id]);
        $warehouse->delete();

        try {
            $this->invitations->acceptAsNew($invitation, 'Lee', 'A-strong-password42!');
            $this->fail('The invitation now grants every warehouse.');
        } catch (ValidationException $e) {
            $this->assertSame(__('Ask for a new invitation.'), $e->errors()['invitation'][0]);
        }
        $this->assertDatabaseMissing('users', ['email' => 'lee@example.test']);
    }

    public function test_adding_a_member_directly_revokes_only_their_pending_invitation_here(): void
    {
        $this->addMember($this->operator, $this->admin, 'admin');
        $colleague = $this->homeUser($this->operator, 'member', 'Casey');
        $invitation = $this->invitations->invite($this->admin, $colleague->email, null, 'admin');
        $elsewhere = $this->organization('Elsewhere');
        $other = $this->invitations->invite($this->homeUser($elsewhere), $colleague->email, null, 'member');

        $this->members->add($this->admin, $colleague, 'member');

        $this->assertNotNull($invitation->fresh()->revoked_at);
        $this->assertNull($other->fresh()->revoked_at);
    }

    public function test_withdrawing_a_member_revokes_an_invitation_that_would_let_them_back(): void
    {
        $colleague = $this->homeUser($this->operator, 'member', 'Casey');
        $colleague->markEmailAsVerified();
        $this->addMember($this->client, $colleague);
        $invitation = OrganizationInvitation::query()->forceCreate([
            'organization_id' => $this->client->id, 'email' => strtolower($colleague->email), 'role' => 'admin',
            'role_ids' => [], 'invited_by' => $this->admin->id,
            'token_hash' => hash('sha256', 'stale'), 'expires_at' => now()->addDay(),
        ]);

        $this->members->remove($this->admin, $colleague);

        $this->assertNotNull($invitation->fresh()->revoked_at);
        $this->actingAs($colleague->fresh())->post(route('account.invitations.accept', $invitation))->assertNotFound();
        $this->assertFalse($this->isClientMember($colleague));
    }

    public function test_accepting_an_invitation_marks_it_accepted_not_revoked(): void
    {
        $colleague = $this->homeUser($this->operator, 'member', 'Casey');
        $invitation = $this->invitations->invite($this->admin, $colleague->email, null, 'member');

        $this->invitations->acceptAsExisting($invitation, $colleague);

        $this->assertNotNull($invitation->fresh()->accepted_at);
        $this->assertNull($invitation->fresh()->revoked_at);
    }

    public function test_resending_an_invitation_is_rate_limited(): void
    {
        $invitation = $this->invitations->invite($this->admin, 'lee@example.test', null, 'member');

        $statuses = collect(range(1, 21))->map(fn () => $this->actingAs($this->admin)
            ->post(route('organization.invitations.resend', $invitation))->getStatusCode());

        $this->assertSame(302, $statuses->first());
        $this->assertSame(429, $statuses->last());
    }

    public function test_searching_for_colleagues_does_not_use_up_the_invitation_limit(): void
    {
        for ($i = 0; $i < 21; $i++) {
            $this->actingAs($this->admin)->getJson(route('organization.members.addable', ['search' => 'a']))->assertOk();
        }

        $this->actingAs($this->admin)->post(route('organization.invitations.store'), ['email' => 'lee@example.test', 'role' => 'member'])
            ->assertRedirect();

        $this->assertDatabaseCount('organization_invitations', 1);
    }
}
