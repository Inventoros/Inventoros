<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Models\Auth\Organization;
use App\Models\Auth\OrganizationInvitation;
use App\Models\User;
use App\Services\Organizations\OrganizationMembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

/**
 * Mail goes out after the change is saved, so a mail server that is down must
 * not turn a saved change into an error page.
 */
final class MemberMailFailureTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    private const NOT_SENT = 'The invitation was saved, but the email could not be sent. Check the mail settings, then resend it.';

    private Organization $client;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        $this->client = $this->organization('Client');
        $this->admin = $this->homeUser($this->client, 'admin', 'Alice');
        Mail::shouldReceive('to')->andThrow(new RuntimeException('Connection refused'));
    }

    public function test_an_invitation_is_kept_and_the_inviter_is_told_the_email_failed(): void
    {
        $this->actingAs($this->admin)
            ->post(route('organization.invitations.store'), ['email' => 'bob@bigco.test', 'role' => 'member'])
            ->assertRedirect(route('organization.members.index'))
            ->assertSessionHas('warning', self::NOT_SENT)
            ->assertSessionMissing('success');

        $invitation = OrganizationInvitation::where('email', 'bob@bigco.test')->sole();
        $this->actingAs($this->admin)->post(route('organization.invitations.resend', $invitation))
            ->assertRedirect(route('organization.members.index'))
            ->assertSessionHas('warning', self::NOT_SENT);
    }

    public function test_the_api_says_the_email_failed(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $this->postJson('/api/v1/organization/invitations', ['email' => 'bob@bigco.test', 'role' => 'member'])
            ->assertCreated()->assertJsonPath('message', self::NOT_SENT);
        $this->assertDatabaseHas('organization_invitations', ['email' => 'bob@bigco.test']);
    }

    public function test_withdrawing_a_member_succeeds(): void
    {
        $member = $this->homeUser($this->organization('Operator'), 'member', 'Bob');
        $this->addMember($this->client, $member);

        $this->actingAs($this->admin)->delete(route('organization.members.destroy', $member))
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertFalse(app(OrganizationMembershipService::class)->isMember($member, $this->client->id));
    }
}
