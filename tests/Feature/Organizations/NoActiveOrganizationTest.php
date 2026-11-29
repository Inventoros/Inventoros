<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Models\User;
use App\Services\Organizations\OrganizationInvitationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

final class NoActiveOrganizationTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    private function nextRequest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withCookie(config('session.cookie'), session()->getId());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_an_account_without_an_active_organization_can_accept_and_reach_its_new_dashboard(bool $disabledHome): void
    {
        $this->markInstalled();
        Mail::fake();
        $client = $this->organization('Client');
        $inviter = $this->homeUser($client);
        $home = $disabledHome ? $this->organization('Former home') : null;
        $user = User::factory()->create(['organization_id' => $home?->id, 'role' => 'member']);
        $home?->update(['is_active' => false]);
        $service = app(OrganizationInvitationService::class);
        $invitation = $service->invite($inviter, $user->email, null, 'member');
        $service->invite($inviter, 'someone-else@example.test', null, 'member');

        $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])->assertRedirectToRoute('dashboard');
        $this->nextRequest()->get(route('dashboard'))->assertRedirectToRoute('organizations.none');
        $this->nextRequest()->get(route('organizations.none'))->assertOk()->assertInertia(fn ($page) => $page
            ->component('Organizations/None')->where('auth.organization', null)->has('auth.organizations', 0)
            ->where('auth.pendingInvitations', ['count' => 1, 'items' => [['id' => $invitation->id, 'organization' => 'Client']]]));
        $this->nextRequest()->post(route('account.invitations.accept', $invitation))->assertRedirectToRoute('dashboard');
        $this->nextRequest()->get(route('dashboard'))->assertOk()->assertInertia(fn ($page) => $page
            ->where('auth.organization.id', $client->id)->where('auth.pendingInvitations.count', 0));
        $this->assertSame($home?->id, $user->fresh()->homeOrganizationId());
        $this->nextRequest()->get(route('organizations.none'))->assertRedirectToRoute('dashboard');
    }

    public function test_unverified_addresses_do_not_disclose_invitations_and_an_empty_account_can_sign_out(): void
    {
        $this->markInstalled();
        Mail::fake();
        $user = User::factory()->unverified()->create(['organization_id' => null]);
        $inviter = $this->homeUser($this->organization('Client'));
        app(OrganizationInvitationService::class)->invite($inviter, $user->email, null, 'member');

        $this->actingAs($user)->get(route('organizations.none'))->assertOk()->assertInertia(fn ($page) => $page
            ->component('Organizations/None')->where('auth.pendingInvitations', ['count' => 0, 'items' => []]));
        $this->post(route('logout'))->assertRedirect();
        $this->assertGuest();
    }
}
