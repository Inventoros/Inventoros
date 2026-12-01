<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Domains\Organizations\Mail\OrganizationInvitationEmail;
use App\Domains\Organizations\Mail\UserActivityAlertEmail;
use App\Models\Auth\Organization;
use App\Models\Auth\OrganizationInvitation;
use App\Models\Role;
use App\Models\User;
use App\Services\Organizations\MemberManagementService;
use App\Services\Organizations\OrganizationInvitationService;
use App\Services\Organizations\OrganizationMembershipService;
use App\Services\UserActivityAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

/**
 * An invitation ends with the account it was for, and administrators hear
 * about people who join through Members as they do through Users.
 */
final class InvitationLifecycleTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    private Organization $acme;

    private User $admin;

    private User $watcher;

    private OrganizationInvitationService $invitations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        Mail::fake();
        $this->acme = $this->organization('Acme');
        $this->admin = $this->homeUser($this->acme, 'admin', 'Alice');
        $this->watcher = $this->homeUser($this->acme, 'admin', 'Wanda');
        $this->watcher->update(['notification_preferences' => ['user_activity_alerts' => true]]);
        $this->invitations = app(OrganizationInvitationService::class);
    }

    private function invite(string $email, string $role = 'member'): OrganizationInvitation
    {
        return $this->invitations->invite($this->admin, $email, null, $role);
    }

    private function account(string $email): User
    {
        return User::create([
            'name' => 'Xan', 'email' => $email, 'password' => 'password',
            'organization_id' => $this->acme->id, 'role' => 'member',
        ]);
    }

    /** @return string[] */
    private function alerts(): array
    {
        return Mail::queued(UserActivityAlertEmail::class, fn (UserActivityAlertEmail $mail) => $mail->hasTo($this->watcher->email))
            ->map(fn (UserActivityAlertEmail $mail) => $mail->data['type'].' '.$mail->data['subject_name'])
            ->values()->all();
    }

    public function test_creating_the_account_on_the_users_screen_ends_its_invitation(): void
    {
        $invitation = $this->invite('x@y.test', 'admin');

        $this->actingAs($this->admin)->post(route('users.store'), [
            'name' => 'Xan', 'email' => 'x@y.test', 'role' => 'member',
            'password' => 'Str0ng-Pass!word1', 'password_confirmation' => 'Str0ng-Pass!word1',
        ])->assertSessionHasNoErrors();

        $this->assertNotNull($invitation->fresh()->revoked_at);
    }

    public function test_deleting_an_account_ends_invitations_to_its_address(): void
    {
        $user = $this->account('old@y.test');
        $invitation = $this->invite('new@y.test', 'admin');
        $user->update(['email' => 'New@y.test']);

        $user->delete();

        $this->assertNotNull($invitation->fresh()->revoked_at);
    }

    public function test_deleting_an_account_ends_invitations_where_it_was_an_added_member(): void
    {
        $other = $this->organization('Other');
        $user = $this->account('old@y.test');
        $this->addMember($other, $user);
        $invitation = $this->invitations->invite($this->homeUser($other, 'admin', 'Olga'), 'new@y.test', null, 'admin');
        $user->update(['email' => 'new@y.test']);

        $user->delete();

        $this->assertNotNull($invitation->fresh()->revoked_at);
    }

    public function test_deleting_an_account_keeps_invitations_from_organizations_it_never_joined(): void
    {
        $other = $this->organization('Other');
        $user = $this->account('x@y.test');
        $invitation = $this->invitations->invite($this->homeUser($other, 'admin', 'Olga'), 'x@y.test', null, 'member');

        $user->delete();

        $this->assertNull($invitation->fresh()->revoked_at);
    }

    public function test_accepting_as_a_new_account_is_recorded_as_accepted_not_revoked(): void
    {
        $invitation = $this->invite('x@y.test');

        $user = $this->invitations->acceptAsNew($invitation, 'Xan', 'Str0ng-Pass!word1');

        $this->assertNull($invitation->fresh()->revoked_at);
        $this->assertSame($user->id, $invitation->fresh()->accepted_user_id);
    }

    public function test_an_unverified_address_is_not_told_about_invitations(): void
    {
        $squatter = $this->homeUser($this->organization('Other'), 'member', 'Mal');
        $squatter->update(['email' => 'ceo@acme.test']);

        $this->invite('ceo@acme.test');

        $this->assertDatabaseMissing('notifications', ['user_id' => $squatter->id, 'type' => 'organization_invitation']);
        Mail::assertQueued(OrganizationInvitationEmail::class, fn ($mail) => $mail->hasTo('ceo@acme.test'));
    }

    public function test_administrators_are_alerted_when_an_invitation_creates_an_account(): void
    {
        $this->invitations->acceptAsNew($this->invite('x@y.test'), 'Xan', 'Str0ng-Pass!word1');

        $this->assertSame([UserActivityAlertService::TYPE_USER_CREATED.' Xan'], $this->alerts());
    }

    public function test_administrators_are_alerted_once_when_someone_is_added_and_once_when_promoted(): void
    {
        $guest = $this->homeUser($this->organization('Other'), 'member', 'Gus');

        app(OrganizationMembershipService::class)->add($this->acme, $guest, 'member', $this->admin);
        $this->assertSame([UserActivityAlertService::TYPE_USER_CREATED.' Gus'], $this->alerts());

        app(MemberManagementService::class)->update($this->admin, $guest, 'admin', [], null);
        $this->assertSame([
            UserActivityAlertService::TYPE_USER_CREATED.' Gus',
            UserActivityAlertService::TYPE_PROMOTED_TO_ADMIN.' Gus',
        ], $this->alerts());
    }

    public function test_administrators_are_alerted_when_a_member_is_given_the_administrator_role(): void
    {
        $guest = $this->homeUser($this->organization('Other'), 'member', 'Gus');
        $this->addMember($this->acme, $guest);
        $role = Role::firstOrCreate(['slug' => 'system-administrator', 'is_system' => true], ['name' => 'Administrator', 'permissions' => []]);

        app(OrganizationMembershipService::class)->syncAccess($this->acme, $guest, [$role->id], null, $this->admin);

        $this->assertContains(UserActivityAlertService::TYPE_PROMOTED_TO_ADMIN.' Gus', $this->alerts());
    }
}
