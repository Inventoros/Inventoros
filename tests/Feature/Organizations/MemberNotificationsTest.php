<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Domains\Organizations\Mail\OrganizationAccessEmail;
use App\Domains\Organizations\Mail\OrganizationInvitationEmail;
use App\Models\Auth\Organization;
use App\Models\Notification;
use App\Models\Setting;
use App\Models\User;
use App\Services\Organizations\MemberManagementService;
use App\Services\Organizations\OrganizationInvitationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

final class MemberNotificationsTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    private Organization $home;

    private Organization $client;

    private User $member;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        Mail::fake();
        $this->home = $this->organization('Operator');
        $this->client = $this->organization('Client');
        $this->member = $this->homeUser($this->home, 'member', 'Jo');
        $this->admin = $this->homeUser($this->client);
        $this->addMember($this->home, $this->admin, 'admin');
    }

    public function test_direct_add_and_withdrawal_each_deliver_one_localized_notice_to_the_member(): void
    {
        $this->member->update(['notification_preferences' => [
            'email_notifications' => false, 'system_notifications' => false, 'user_activity_alerts' => false,
            'preferences' => ['language' => 'fr'],
        ]]);
        Setting::create(['organization_id' => $this->client->id, 'key' => 'email.provider', 'value' => 'phpmail']);

        $this->actingAs($this->admin)->post(route('organization.members.store'), [
            'user_id' => $this->member->id, 'role' => 'member',
        ])->assertSessionHasNoErrors();
        $this->delete(route('organization.members.destroy', $this->member))->assertSessionHasNoErrors();

        Mail::assertQueuedCount(2);
        $this->assertDatabaseCount('notifications', 2);
        foreach (['added' => 'Vous avez désormais accès à Client.', 'withdrawn' => 'Votre accès à Client a été révoqué.'] as $kind => $message) {
            $data = ['organization_id' => $this->client->id, 'kind' => $kind];
            $mail = Mail::queued(OrganizationAccessEmail::class)->where('data.kind', $kind)->sole();
            $this->assertTrue($mail->hasTo($this->member->email));
            $this->assertSame($data, $mail->data);
            $this->assertSame('fr', $mail->locale);
            $mail->assertHasSubject($message);
            $mail->assertHasReplyTo($this->client->email, $this->client->name);
            $mail->assertSeeInHtml($message);
            $mail->assertSeeInText($message);
            $mail->assertSeeInHtml('lang="fr"', false);
            $mail->assertSeeInHtml('Ce message a été envoyé par Client.');
            $mail->assertSeeInText('Ce message a été envoyé par Client.');
            $mail->assertSeeInHtml('Tous droits réservés.');
            $mail->assertSeeInText('Une question ? Répondez à ce message ou écrivez à '.$this->client->email.'.');
            $mail->assertDontSeeInHtml('Manage Email Preferences');
            $this->assertSame('organization_'.$this->client->id, $mail->mailer);

            $notice = Notification::forUser($this->member->id)->forOrganization($this->home->id)
                ->where('type', 'organization_access')->where('message', $message)->sole();
            $this->assertEquals($data, $notice->data);
        }
    }

    #[TestWith(['added'])]
    #[TestWith(['withdrawn'])]
    public function test_rolled_back_access_changes_deliver_nothing(string $kind): void
    {
        $members = app(MemberManagementService::class);
        if ($kind === 'withdrawn') {
            $this->addMember($this->client, $this->member);
        }
        DB::beginTransaction();
        if ($kind === 'withdrawn') {
            $members->remove($this->admin, $this->member);
        } else {
            $members->add($this->admin, $this->member, 'member');
        }
        Mail::assertNothingQueued();
        DB::rollBack();

        Mail::assertNothingQueued();
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_accepting_an_invitation_only_sends_the_invitation_notice(): void
    {
        $this->member->markEmailAsVerified();
        $invitations = app(OrganizationInvitationService::class);
        $invite = $invitations->invite($this->admin, $this->member->email, null, 'member');
        $invitations->acceptAsExisting($invite, $this->member);

        Mail::assertQueuedCount(1);
        Mail::assertQueued(OrganizationInvitationEmail::class, fn ($mail) => $mail->hasTo($this->member->email));
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseHas('notifications', [
            'organization_id' => $this->home->id, 'user_id' => $this->member->id, 'type' => 'organization_invitation',
        ]);
    }

    public function test_account_lists_only_the_users_active_organizations_with_their_local_roles(): void
    {
        $this->addMember($this->client, $this->member, 'manager');
        $disabled = $this->organization('Inactive');
        $this->addMember($disabled, $this->member);
        $disabled->update(['is_active' => false]);
        $this->organization('Unrelated');

        $this->actingAs($this->member)->post(route('organizations.switch'), ['organization_id' => $this->client->id])
            ->assertRedirectToRoute('dashboard');
        $this->get(route('settings.account.index'))->assertInertia(fn ($page) => $page
            ->where('organizations', [
                ['id' => $this->home->id, 'name' => 'Operator', 'role' => 'member', 'home' => true],
                ['id' => $this->client->id, 'name' => 'Client', 'role' => 'manager', 'home' => false],
            ]));
    }

    public function test_leaving_requires_password_confirmation_and_is_logged_in_the_organization_left(): void
    {
        $this->addMember($this->client, $this->member);
        $panel = route('settings.account.index', ['tab' => 'organizations']);
        $leave = route('account.organizations.leave', $this->client);
        $this->actingAs($this->member)->from($panel)->delete($leave)->assertRedirectToRoute('password.confirm');
        $this->assertDatabaseHas('organization_user', ['organization_id' => $this->client->id, 'user_id' => $this->member->id]);
        $this->post(route('password.confirm'), ['password' => 'password'])->assertRedirect($panel);
        $this->delete($leave)->assertRedirect($panel)->assertSessionHas('success');

        $this->assertDatabaseMissing('organization_user', ['organization_id' => $this->client->id, 'user_id' => $this->member->id]);
        $this->assertDatabaseHas('organization_user', ['organization_id' => $this->home->id, 'user_id' => $this->member->id]);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'membership.removed', 'organization_id' => $this->client->id,
            'user_id' => $this->member->id, 'subject_id' => $this->member->id, 'category' => 'security',
        ]);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'membership.removed', 'organization_id' => $this->home->id]);
    }

    public function test_home_and_last_administrator_memberships_are_protected_and_unrelated_organizations_are_hidden(): void
    {
        $soleAdmin = $this->organization('Sole admin');
        $this->addMember($soleAdmin, $this->member, 'admin');
        $this->actingAs($this->member)->withSession(['auth.password_confirmed_at' => time()]);
        $this->delete(route('account.organizations.leave', $this->home))->assertSessionHasErrors('organization');
        $this->delete(route('account.organizations.leave', $soleAdmin))->assertSessionHasErrors('role');
        $this->delete(route('account.organizations.leave', $this->client))->assertNotFound();

        $this->assertDatabaseHas('organization_user', ['user_id' => $this->member->id, 'organization_id' => $this->home->id]);
        $this->assertDatabaseHas('organization_user', ['user_id' => $this->member->id, 'organization_id' => $soleAdmin->id, 'role' => 'admin']);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'membership.removed']);
    }
}
