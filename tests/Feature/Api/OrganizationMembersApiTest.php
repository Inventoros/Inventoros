<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Auth\Organization;
use App\Models\Auth\OrganizationInvitation;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Organizations\ActiveOrganization;
use App\Support\RoleAssignmentGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

final class OrganizationMembersApiTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    private const MEMBERS = '/api/v1/organization/members';

    private const INVITATIONS = '/api/v1/organization/invitations';

    private Organization $home;

    private Organization $client;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        $this->home = $this->organization('Operator');
        $this->client = $this->organization('Client');
        $this->admin = $this->homeUser($this->home);
        $this->addMember($this->client, $this->admin, 'admin');
    }

    private function token(User $user, Organization $organization, array $abilities = ['*']): string
    {
        return app(ActiveOrganization::class)->userIn($user, $organization->id)
            ->createToken('staff', $abilities)->plainTextToken;
    }

    private function api(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    public function test_member_lookup_uses_the_token_organization_even_after_a_browser_switch(): void
    {
        $local = $this->homeUser($this->home, 'member', 'Local');
        $foreign = $this->homeUser($this->client, 'member', 'Foreign');
        $token = $this->token($this->admin, $this->home);
        $this->actingAs($this->admin)->post(route('organizations.switch'), ['organization_id' => $this->client->id])->assertRedirect();

        $this->api($token)->getJson(self::MEMBERS)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonFragment(['email' => $local->email])->assertJsonMissing(['email' => $foreign->email]);
        $this->api($token)->patchJson(self::MEMBERS.'/'.$foreign->id, [])->assertNotFound();
        $this->api($token)->deleteJson(self::MEMBERS.'/'.$foreign->id)->assertNotFound();
    }

    public function test_adding_and_editing_a_colleague_grants_access_only_in_the_token_organization(): void
    {
        $token = $this->token($this->admin, $this->client);
        $colleague = $this->homeUser($this->home, 'member');
        $role = $this->grantInOrganization($this->admin, $this->client, ['view_orders']);
        $warehouse = Warehouse::factory()->create(['organization_id' => $this->client->id]);
        $unmanaged = $this->organization('Unmanaged');
        $this->addMember($unmanaged, $this->admin);
        $stranger = $this->homeUser($unmanaged, 'member');
        $this->api($token)->postJson(self::MEMBERS, ['user_id' => $stranger->id, 'role' => 'member'])
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');

        $this->api($token)->postJson(self::MEMBERS, [
            'user_id' => $colleague->id, 'role' => 'member', 'role_ids' => [$role->id], 'warehouse_ids' => [$warehouse->id],
        ])->assertCreated()->assertJsonPath('data.organization_id', $this->client->id)->assertJsonPath('data.user_id', $colleague->id);
        $this->api($token)->getJson(self::MEMBERS.'?search='.$colleague->email)->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.kind', 'added')
            ->assertJsonPath('data.0.roles.0.id', $role->id)->assertJsonPath('data.0.warehouses.0.id', $warehouse->id);
        $this->api($token)->patchJson(self::MEMBERS.'/'.$colleague->id, ['role' => 'manager', 'role_ids' => []])->assertOk();
        $this->assertDatabaseHas('organization_user', ['organization_id' => $this->client->id, 'user_id' => $colleague->id, 'role' => 'manager']);
        $this->assertDatabaseMissing('role_user', ['user_id' => $colleague->id, 'role_id' => $role->id]);
        $this->assertDatabaseHas('warehouse_user', ['user_id' => $colleague->id, 'warehouse_id' => $warehouse->id]);
        $this->assertSame('member', $colleague->fresh()->role);
    }

    public function test_every_endpoint_requires_manage_members_in_both_the_role_and_the_token(): void
    {
        $delegate = $this->homeUser($this->home, 'admin');
        $this->addMember($this->client, $delegate, 'member');
        $withoutRole = $this->token($delegate, $this->client, ['manage_members']);
        $withoutAbility = $this->token($this->admin, $this->client, ['view_users']);

        foreach ([$withoutRole, $withoutAbility] as $token) {
            foreach ([
                ['GET', self::MEMBERS], ['POST', self::MEMBERS],
                ['PATCH', self::MEMBERS.'/'.$delegate->id], ['DELETE', self::MEMBERS.'/'.$delegate->id],
                ['GET', self::INVITATIONS], ['POST', self::INVITATIONS], ['DELETE', self::INVITATIONS.'/1'],
            ] as [$method, $path]) {
                $this->api($token)->json($method, $path)->assertForbidden();
            }
        }

        $this->grantInOrganization($delegate, $this->client, ['manage_members']);
        $this->api($withoutRole)->getJson(self::MEMBERS)->assertOk();
    }

    #[TestWith(['admin'])]
    #[TestWith(['manager'])]
    public function test_a_scoped_token_cannot_grant_a_privileged_role(string $role): void
    {
        $token = $this->token($this->admin, $this->client, ['manage_members']);
        $colleague = $this->homeUser($this->home, 'member');

        $this->api($token)->postJson(self::MEMBERS, ['user_id' => $colleague->id, 'role' => $role])
            ->assertUnprocessable()->assertJsonPath('errors.role.0', RoleAssignmentGuard::SCOPED_TOKEN_MESSAGE);
        $this->api($token)->postJson(self::INVITATIONS, ['email' => $colleague->email, 'role' => $role])
            ->assertForbidden()->assertJsonPath('message', RoleAssignmentGuard::SCOPED_TOKEN_MESSAGE);
        $this->api($token)->postJson(self::MEMBERS, ['user_id' => $colleague->id, 'role' => 'member'])->assertCreated();
        $this->api($token)->patchJson(self::MEMBERS.'/'.$colleague->id, ['role' => $role, 'role_ids' => []])
            ->assertUnprocessable()->assertJsonPath('errors.role.0', RoleAssignmentGuard::SCOPED_TOKEN_MESSAGE);
        $this->assertDatabaseHas('organization_user', ['organization_id' => $this->client->id, 'user_id' => $colleague->id, 'role' => 'member']);
        $this->assertDatabaseCount('organization_invitations', 0);
    }

    public function test_withdrawal_immediately_revokes_only_the_members_tokens_for_that_organization(): void
    {
        $guest = $this->homeUser($this->home, 'member');
        $this->addMember($this->client, $guest);
        $clientToken = $this->token($guest, $this->client);
        $homeToken = $this->token($guest, $this->home);
        $this->api($clientToken)->getJson('/api/v1/user')->assertOk();

        $this->api($this->token($this->admin, $this->client))->deleteJson(self::MEMBERS.'/'.$guest->id)->assertOk();

        $this->api($clientToken)->getJson('/api/v1/user')->assertUnauthorized();
        $this->api($homeToken)->getJson('/api/v1/user')->assertOk()->assertJsonPath('organization_id', $this->home->id);
    }

    public function test_invitation_creation_is_private_and_only_local_pending_invitations_can_be_listed_or_revoked(): void
    {
        Mail::fake();
        $token = $this->token($this->admin, $this->client);
        $existing = $this->homeUser($this->home, 'member');
        foreach (['new@example.test', $existing->email] as $email) {
            $this->api($token)->postJson(self::INVITATIONS, ['email' => $email, 'role' => 'member'])
                ->assertCreated()->assertExactJson(['message' => 'Invitation sent.']);
        }
        $this->assertDatabaseMissing('users', ['email' => 'new@example.test']);
        $this->assertDatabaseMissing('organization_user', ['user_id' => $existing->id, 'organization_id' => $this->client->id]);
        $pending = $this->api($token)->getJson(self::INVITATIONS.'?per_page=1')->assertOk()
            ->assertJsonPath('meta.total', 2)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', $existing->email)->assertJsonMissingPath('data.0.token_hash')->json('data.0.id');

        $otherToken = $this->token($this->admin, $this->home);
        $this->api($otherToken)->getJson(self::INVITATIONS)->assertOk()->assertJsonCount(0, 'data');
        $this->api($otherToken)->deleteJson(self::INVITATIONS.'/'.$pending)->assertNotFound();
        $this->api($token)->deleteJson(self::INVITATIONS.'/'.$pending)->assertOk();
        $this->assertNotNull(OrganizationInvitation::findOrFail($pending)->revoked_at);
        $this->api($token)->deleteJson(self::INVITATIONS.'/'.$pending)->assertNotFound();
        $this->api($token)->getJson(self::INVITATIONS)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'new@example.test');
    }
}
