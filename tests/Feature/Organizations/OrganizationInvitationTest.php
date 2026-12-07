<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Mail\OrganizationInvitationEmail;
use App\Models\Auth\Organization;
use App\Models\Auth\OrganizationInvitation;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Organizations\ActiveOrganization;
use App\Services\Organizations\OrganizationInvitationService;
use App\Services\Organizations\OrganizationMembershipService;
use App\Support\ApplicationUrl;
use App\Support\RoleAssignmentGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

final class OrganizationInvitationTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    private Organization $organization;

    private User $admin;

    private OrganizationInvitationService $invitations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        Mail::fake();
        $this->organization = $this->organization('North Depot');
        $this->admin = $this->homeUser($this->organization);
        $this->invitations = app(OrganizationInvitationService::class);
    }

    private function mail(): OrganizationInvitationEmail
    {
        return Mail::queued(OrganizationInvitationEmail::class)->last();
    }

    private function signedPost(string $route, OrganizationInvitation $invitation): string
    {
        $token = basename(parse_url($this->mail()->acceptUrl, PHP_URL_PATH));

        return ApplicationUrl::temporarySignedRoute($route, $invitation->expires_at, ['token' => $token]);
    }

    private function registration(): array
    {
        return ['name' => 'Lee', 'password' => 'A-strong-password42!', 'password_confirmation' => 'A-strong-password42!'];
    }

    public function test_a_new_recipient_accepts_from_the_email_and_signs_in_with_the_invited_access(): void
    {
        $this->freezeSecond();
        config(['organizations.invitation_expires_days' => 3, 'auth.registration_enabled' => false]);
        $role = $this->grantInOrganization($this->admin, $this->organization, ['view_products']);
        $warehouse = Warehouse::factory()->create(['organization_id' => $this->organization->id]);
        $removed = Warehouse::factory()->create(['organization_id' => $this->organization->id]);
        $invitation = $this->invitations->invite($this->admin, ' Lee@Example.test ', 'Lee', 'manager', [$role->id], [$warehouse->id, $removed->id]);
        $this->assertDatabaseMissing('users', ['email' => 'lee@example.test']);
        $this->assertTrue($invitation->expires_at->equalTo(now()->addDays(3)));
        $this->assertDatabaseCount('notifications', 0);
        $removed->delete();

        $mail = $this->mail();
        $this->assertTrue($mail->hasTo('lee@example.test'));
        $mail->assertHasSubject('You are invited to join North Depot.');
        $mail->assertHasReplyTo($this->organization->email, 'North Depot');
        $mail->assertSeeInHtml($mail->acceptUrl);
        $mail->assertSeeInText($mail->acceptUrl);
        $token = basename(parse_url($mail->acceptUrl, PHP_URL_PATH));
        $this->assertSame(64, strlen($token));
        $this->assertSame(hash('sha256', $token), $invitation->token_hash);
        $this->assertArrayNotHasKey('token_hash', $invitation->toArray());

        $landing = $this->get($mail->acceptUrl)->assertOk()->assertInertia(fn ($p) => $p
            ->component('Auth/AcceptInvitation')->where('step', 'choose')->missing('accountExists'));
        $form = $this->get($landing->inertiaProps('action'))->assertOk()->assertInertia(fn ($p) => $p
            ->where('step', 'register')->where('name', 'Lee')->where('email', 'lee@example.test'));
        $this->post($form->inertiaProps('action'), $this->registration())->assertRedirectToRoute('dashboard');

        $user = User::where('email', 'lee@example.test')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertTrue(Hash::check($this->registration()['password'], $user->password));
        $this->assertSame('manager', $user->role);
        $this->assertSame($this->organization->id, $user->homeOrganizationId());
        $this->assertDatabaseHas('role_user', ['organization_id' => $this->organization->id, 'user_id' => $user->id, 'role_id' => $role->id]);
        $this->assertDatabaseHas('warehouse_user', ['user_id' => $user->id, 'warehouse_id' => $warehouse->id]);
        $this->assertDatabaseMissing('warehouse_user', ['user_id' => $user->id, 'warehouse_id' => $removed->id]);
        $this->assertDatabaseHas('activity_logs', ['organization_id' => $this->organization->id, 'action' => 'user.created', 'subject_id' => $user->id, 'user_id' => $this->admin->id]);
        $this->assertSame($user->id, $invitation->refresh()->accepted_user_id);
        $this->get($mail->acceptUrl)->assertNotFound();
    }

    public function test_an_existing_account_is_only_distinguished_after_the_recipient_chooses_and_signs_in(): void
    {
        $home = $this->organization('Other');
        $user = $this->homeUser($home);
        $user->markEmailAsVerified();
        $new = $this->invitations->invite($this->admin, 'new@example.test', null, 'member');
        $newPage = $this->get($this->mail()->acceptUrl)->assertOk();
        $existing = $this->invitations->invite($this->admin, strtoupper($user->email), null, 'member');
        $url = $this->mail()->acceptUrl;
        $existingPage = $this->get($url)->assertOk();

        $this->assertSame(array_keys($new->toArray()), array_keys($existing->toArray()));
        $this->assertSame(array_keys($newPage->inertiaProps()), array_keys($existingPage->inertiaProps()));
        $this->assertSame('choose', $existingPage->inertiaProps('step'));
        $this->assertNull($existing->accepted_user_id);
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseMissing('organization_user', ['organization_id' => $this->organization->id, 'user_id' => $user->id]);
        $this->assertDatabaseHas('notifications', ['organization_id' => $home->id, 'user_id' => $user->id, 'type' => 'organization_invitation']);
        $this->assertDatabaseMissing('notifications', ['organization_id' => $this->organization->id]);
        $this->get($existingPage->inertiaProps('action'))->assertRedirectToRoute('login');
        $this->post($this->signedPost('invitations.register', $existing), $this->registration())
            ->assertSessionHasErrors('invitation');
        $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])->assertRedirect($url);
        $form = $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->where('step', 'accept'));
        $this->post($form->inertiaProps('action'))->assertRedirectToRoute('dashboard');
        $this->assertSame($home->id, $user->fresh()->homeOrganizationId());
        $this->assertDatabaseHas('organization_user', ['user_id' => $user->id, 'organization_id' => $this->organization->id, 'role' => 'member']);
        $this->assertDatabaseHas('activity_logs', ['organization_id' => $this->organization->id, 'action' => 'membership.added', 'user_id' => $this->admin->id]);
        $this->post($form->inertiaProps('action'))->assertNotFound();
    }

    public function test_resend_and_reinvite_rotate_the_token_on_one_pending_row(): void
    {
        $invitation = $this->invitations->invite($this->admin, 'lee@example.test', null, 'member');
        $first = $this->mail()->acceptUrl;
        $resent = $this->invitations->resend($this->admin, $invitation);
        $second = $this->mail()->acceptUrl;
        $this->assertNotSame($first, $second);
        $this->get($first)->assertNotFound();
        $this->get($second)->assertOk();

        $updated = $this->invitations->invite($this->admin, 'LEE@example.test', 'Lee', 'manager');
        $this->assertSame($resent->id, $updated->id);
        $this->assertSame('manager', $updated->role);
        $this->assertDatabaseCount('organization_invitations', 1);
        $this->get($second)->assertNotFound();
        $this->get($this->mail()->acceptUrl)->assertOk();
    }

    public function test_token_mail_uses_the_system_transport_even_when_the_inviting_organization_configures_its_own(): void
    {
        foreach (['email.provider' => 'sendgrid', 'email.sendgrid.api_key' => 'test'] as $key => $value) {
            Setting::create(['organization_id' => $this->organization->id, 'key' => $key, 'value' => $value]);
        }
        config(['app.url' => 'https://inventory.example.test']);
        $this->invitations->invite($this->admin, 'lee@example.test', null, 'member');
        $mail = $this->mail()->build();
        $this->assertSame(config('mail.default'), $mail->mailer);
        $this->assertStringStartsWith('https://inventory.example.test/invitations/', $mail->acceptUrl);
        $this->assertTrue($mail->hasReplyTo($this->organization->email, 'North Depot'));
    }

    public function test_sign_in_returns_to_the_invitation_after_a_second_factor(): void
    {
        $user = $this->homeUser($this->organization('Other'));
        $user->update(['two_factor_enabled' => true, 'two_factor_recovery_codes' => encrypt(json_encode(['my-recovery-code']))]);
        $this->invitations->invite($this->admin, $user->email, null, 'member');
        $url = $this->mail()->acceptUrl;
        $this->get($url)->assertOk();
        $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])->assertRedirect($url);
        $this->get($url)->assertRedirectToRoute('two-factor.challenge');
        $this->post(route('two-factor.challenge.verify'), ['recovery_code' => 'my-recovery-code'])->assertRedirect($url);
        $this->get($url)->assertInertia(fn ($p) => $p->where('step', 'accept'));
    }

    #[TestWith(['resend'])]
    #[TestWith(['revoke'])]
    public function test_a_manager_cannot_change_another_organizations_invitation(string $operation): void
    {
        $invitation = $this->invitations->invite($this->admin, 'lee@example.test', null, 'member');
        $other = $this->homeUser($this->organization('Other'));
        $this->expectException(NotFoundHttpException::class);
        $this->invitations->{$operation}($other, $invitation);
    }

    #[TestWith(['resend'])]
    #[TestWith(['revoke'])]
    public function test_a_delegated_manager_cannot_change_an_invitation_granting_more_than_they_could(string $operation): void
    {
        $invitation = $this->invitations->invite($this->admin, 'lee@example.test', null, 'admin');
        $manager = $this->homeUser($this->organization, 'manager');
        $this->grantInOrganization($manager, $this->organization, ['manage_members']);
        try {
            $this->invitations->{$operation}($manager, $invitation);
            $this->fail('Expected the change to be refused.');
        } catch (AuthorizationException) {
            $this->assertNull($invitation->fresh()->revoked_at);
            $this->assertSame($invitation->token_hash, $invitation->fresh()->token_hash);
        }
    }

    public function test_a_delegated_manager_can_revoke_an_invitation_they_could_send(): void
    {
        $invitation = $this->invitations->invite($this->admin, 'lee@example.test', null, 'member');
        $manager = $this->homeUser($this->organization, 'manager');
        $this->grantInOrganization($manager, $this->organization, ['manage_members']);
        $this->invitations->revoke($manager, $invitation);
        $this->assertNotNull($invitation->fresh()->revoked_at);
    }

    public function test_a_restricted_manager_cannot_grant_access_to_an_unassigned_warehouse(): void
    {
        $actor = $this->homeUser($this->organization, 'manager');
        $this->grantInOrganization($actor, $this->organization, ['manage_members', 'manage_warehouse_users']);
        $assigned = Warehouse::factory()->create(['organization_id' => $this->organization->id]);
        $other = Warehouse::factory()->create(['organization_id' => $this->organization->id]);
        $actor->warehouses()->attach($assigned->id);
        $this->expectException(AuthorizationException::class);
        $this->invitations->invite($actor, 'lee@example.test', null, 'member', [], [$other->id]);
    }

    public function test_a_scoped_admin_token_cannot_grant_admin_via_an_invitation(): void
    {
        $token = $this->admin->createToken('staffing', ['manage_members'])->accessToken;
        $this->admin->withAccessToken($token);
        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage(RoleAssignmentGuard::SCOPED_TOKEN_MESSAGE);
        $this->invitations->invite($this->admin, 'lee@example.test', null, 'admin');
    }

    public function test_unknown_expired_and_revoked_links_all_return_not_found(): void
    {
        $invitation = $this->invitations->invite($this->admin, 'lee@example.test', null, 'member');
        $url = $this->mail()->acceptUrl;
        $wrong = ApplicationUrl::temporarySignedRoute('invitations.show', $invitation->expires_at, ['token' => str_repeat('a', 64)]);
        $this->get($wrong)->assertNotFound();
        $this->get(strtok($url, '?'))->assertNotFound();
        $this->travelTo($invitation->expires_at, function () use ($url): void {
            $this->get($url)->assertNotFound();
            $this->assertSame(0, OrganizationInvitation::pending()->count());
        });
        $this->invitations->revoke($this->admin, $invitation);
        $this->get($url)->assertNotFound();
        $this->assertNotNull($invitation->fresh()->revoked_at);
    }

    public function test_an_invitation_cannot_be_accepted_or_declined_by_another_account(): void
    {
        $recipient = $this->homeUser($this->organization('Other'));
        $invitation = $this->invitations->invite($this->admin, $recipient->email, null, 'admin');
        $this->actingAs($this->admin);
        $this->get($this->mail()->acceptUrl)->assertInertia(fn ($p) => $p->where('step', 'wrongAccount'));
        $this->post($this->signedPost('invitations.accept', $invitation))->assertNotFound();
        $this->post(route('account.invitations.accept', $invitation))->assertNotFound();
        $this->post(route('account.invitations.decline', $invitation))->assertNotFound();
        $this->assertTrue($this->invitations->pendingFor($this->admin)->isEmpty());
        $this->assertSame([$invitation->id], $this->invitations->pendingFor($recipient)->modelKeys());
    }

    #[TestWith(['lost permission'])]
    #[TestWith(['demoted'])]
    #[TestWith(['withdrawn'])]
    #[TestWith(['deleted'])]
    public function test_acceptance_rechecks_the_original_inviter_in_the_inviting_organization(string $change): void
    {
        $homeAdmin = $this->homeUser($this->organization('Home'));
        $role = $change === 'lost permission' ? 'manager' : 'admin';
        $this->addMember($this->organization, $homeAdmin, $role);
        $delegation = $this->grantInOrganization($homeAdmin, $this->organization, ['manage_members']);
        $inviter = app(ActiveOrganization::class)->userIn($homeAdmin->id, $this->organization->id);
        $invitation = $this->invitations->invite($inviter, 'new@example.test', null, $role === 'admin' ? 'admin' : 'member');
        $memberships = app(OrganizationMembershipService::class);
        match ($change) {
            'lost permission' => $delegation->update(['permissions' => []]),
            'demoted' => $memberships->changeRole($this->organization, $homeAdmin, 'manager'),
            'withdrawn' => $memberships->remove($this->organization, $homeAdmin),
            'deleted' => $homeAdmin->delete(),
        };
        $this->post($this->signedPost('invitations.register', $invitation), $this->registration())
            ->assertSessionHasErrors(['invitation' => 'Ask for a new invitation.']);
        $this->assertDatabaseMissing('users', ['email' => 'new@example.test']);
        $this->assertNull($invitation->fresh()->accepted_at);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'invitation.accepted']);
    }

    #[TestWith([false, 'member'])]
    #[TestWith([true, 'admin'])]
    public function test_inviting_requires_manage_members_and_authority_to_grant_the_role(bool $delegated, string $role): void
    {
        $manager = $this->homeUser($this->organization, 'manager');
        if ($delegated) {
            $this->grantInOrganization($manager, $this->organization, ['manage_members']);
        }
        try {
            $this->invitations->invite($manager, 'new@example.test', null, $role);
            $this->fail('Expected the invitation grant to be refused.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('organization_invitations', 0);
            Mail::assertNothingQueued();
        }
    }

    public function test_a_custom_role_that_gained_permissions_blocks_existing_account_acceptance(): void
    {
        $manager = $this->homeUser($this->organization, 'manager');
        $this->grantInOrganization($manager, $this->organization, ['manage_members']);
        $role = Role::create(['organization_id' => $this->organization->id, 'name' => 'Receiving', 'permissions' => []]);
        $user = $this->homeUser($this->organization('Home'));
        $invitation = $this->invitations->invite($manager, $user->email, null, 'member', [$role->id]);
        $role->grantPermission('view_orders');

        $this->actingAs($user)->post($this->signedPost('invitations.accept', $invitation))
            ->assertSessionHasErrors(['invitation' => 'Ask for a new invitation.']);
        $this->assertDatabaseMissing('organization_user', ['organization_id' => $this->organization->id, 'user_id' => $user->id]);
        $this->assertDatabaseMissing('role_user', ['role_id' => $role->id, 'user_id' => $user->id]);
        $this->assertNull($invitation->fresh()->accepted_at);
    }

    public function test_an_existing_member_cannot_be_invited_or_reassigned_by_accepting_an_old_invitation(): void
    {
        $user = $this->homeUser($this->organization('Home'));
        $invitation = $this->invitations->invite($this->admin, $user->email, null, 'admin');
        $this->addMember($this->organization, $user);
        $this->actingAs($user)->post($this->signedPost('invitations.accept', $invitation))->assertNotFound();
        $this->assertSame('member', app(OrganizationMembershipService::class)->roleIn($user, $this->organization->id));
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('This person is already a member of this organization.');
        $this->invitations->invite($this->admin, $user->email, null, 'admin');
    }

    public function test_in_app_accept_and_decline_audit_the_inviting_organization_and_fire_hooks_after_commit(): void
    {
        $user = $this->homeUser($this->organization('Home'));
        $user->markEmailAsVerified();
        $seen = [];
        foreach (['sent', 'accepted', 'revoked'] as $event) {
            add_action('organization_invitation_'.$event, function (OrganizationInvitation $invitation, User $actor) use (&$seen, $event) {
                $seen[] = [$event, $invitation->id, $actor->id];
            });
        }
        DB::beginTransaction();
        $this->invitations->invite($this->admin, $user->email, null, 'manager');
        DB::rollBack();
        $this->assertSame([], $seen);
        Mail::assertNothingQueued();
        $this->assertDatabaseCount('notifications', 0);

        $first = $this->invitations->invite($this->admin, $user->email, null, 'manager');
        $this->actingAs($user)->post(route('account.invitations.decline', $first))->assertSessionHas('success');
        $second = $this->invitations->invite($this->admin, $user->email, null, 'member');
        $this->post(route('account.invitations.accept', $second))->assertSessionHas('success');
        $this->assertTrue($this->invitations->pendingFor($user)->isEmpty());
        $this->assertSame([
            ['sent', $first->id, $this->admin->id], ['revoked', $first->id, $user->id],
            ['sent', $second->id, $this->admin->id], ['accepted', $second->id, $user->id],
        ], $seen);
        foreach ($seen as [$event, $id, $actor]) {
            $this->assertDatabaseHas('activity_logs', ['action' => 'invitation.'.$event, 'subject_id' => $id,
                'user_id' => $actor, 'organization_id' => $this->organization->id, 'category' => 'security']);
        }
    }

    public function test_an_unverified_account_needs_the_emailed_link_to_act_on_an_invitation(): void
    {
        $user = $this->homeUser($this->organization('Home'));
        $invitation = $this->invitations->invite($this->admin, $user->email, null, 'member');
        $this->actingAs($user)->post(route('account.invitations.accept', $invitation))->assertSessionHasErrors('invitation');
        $this->post(route('account.invitations.decline', $invitation))->assertSessionHasErrors('invitation');
        $this->assertNull($invitation->fresh()->revoked_at);
        $form = $this->get($this->mail()->acceptUrl)->assertOk();
        $this->post($form->inertiaProps('declineUrl'))->assertRedirectToRoute('dashboard');
        $this->assertNotNull($invitation->fresh()->revoked_at);
    }
}
