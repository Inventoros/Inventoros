<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * Settings > API tokens: list, create (abilities limited to the permissions
 * the user holds, plaintext shown once) and revoke the user's own tokens.
 */
class ApiTokenSettingsTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        $this->org = $this->makeOrganization('Acme');
        $this->member = $this->makeMember($this->org, ['view_products', 'view_orders']);
    }

    public function test_page_lists_only_the_users_own_tokens_and_offers_only_held_permissions(): void
    {
        $this->member->createToken('ci-reader', ['view_products']);
        $this->makeAdmin($this->org)->createToken('someone-else', ['*']);

        $this->actingAs($this->member)
            ->get(route('settings.api-tokens.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/ApiTokens/Index')
                ->has('tokens', 1)
                ->where('tokens.0.name', 'ci-reader')
                ->where('tokens.0.abilities', ['view_products'])
                ->has('tokens.0.last_used_at')
                ->has('tokens.0.created_at')
                ->missing('tokens.0.token')
                ->where('availableAbilities', fn ($groups) => collect($groups)->flatten(1)->pluck('value')->sort()->values()->all() === ['view_orders', 'view_products'])
            );
    }

    public function test_creating_a_token_reveals_the_plaintext_once(): void
    {
        $response = $this->actingAs($this->member)
            ->post(route('settings.api-tokens.store'), ['name' => 'Zapier', 'abilities' => ['view_orders'], 'current_password' => 'password']);

        $response->assertRedirect(route('settings.api-tokens.index'))
            ->assertSessionHas('newApiToken');

        $plaintext = session('newApiToken');
        $token = PersonalAccessToken::findToken($plaintext);
        $this->assertNotNull($token);
        $this->assertSame($this->member->id, $token->tokenable_id);
        $this->assertSame(['view_orders'], $token->abilities);
        $this->assertSame('Zapier', $token->name);

        // The plaintext is usable against the API, within its abilities.
        auth()->forgetGuards();
        $this->withToken($plaintext)->getJson('/api/v1/orders')->assertOk();
        $this->withToken($plaintext)->getJson('/api/v1/products')->assertForbidden();

        // The redirected page shows it once; the next page load never does.
        $this->actingAs($this->member)->get(route('settings.api-tokens.index'))
            ->assertInertia(fn (Assert $page) => $page->where('flash.newApiToken', $plaintext));
        $this->actingAs($this->member)->get(route('settings.api-tokens.index'))
            ->assertInertia(fn (Assert $page) => $page->where('flash.newApiToken', null));
    }

    public function test_cannot_grant_a_permission_the_user_does_not_hold(): void
    {
        $this->actingAs($this->member)
            ->post(route('settings.api-tokens.store'), ['name' => 'Escalate', 'abilities' => ['view_orders', 'delete_products']])
            ->assertSessionHasErrors('abilities.1');

        $this->actingAs($this->member)
            ->post(route('settings.api-tokens.store'), ['name' => 'Wildcard', 'abilities' => ['*']])
            ->assertSessionHasErrors('abilities.0');

        $this->actingAs($this->member)
            ->post(route('settings.api-tokens.store'), ['name' => 'Empty', 'abilities' => []])
            ->assertSessionHasErrors('abilities');

        $this->assertSame(0, $this->member->tokens()->count());
    }

    public function test_can_revoke_own_token_but_not_someone_elses(): void
    {
        $mine = $this->member->createToken('mine', ['view_orders'])->accessToken;
        $theirs = $this->makeAdmin($this->org)->createToken('theirs', ['*'])->accessToken;

        $this->actingAs($this->member)
            ->delete(route('settings.api-tokens.destroy', $theirs->id))
            ->assertNotFound();
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $theirs->id]);

        $this->actingAs($this->member)
            ->delete(route('settings.api-tokens.destroy', $mine->id))
            ->assertRedirect(route('settings.api-tokens.index'));
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $mine->id]);
    }

    private function create(array $data): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->member)->post(route('settings.api-tokens.store'), $data + [
            'name' => 'Assistant', 'abilities' => ['view_orders'], 'current_password' => 'password',
        ]);
    }

    public function test_a_token_never_expires_unless_an_expiry_is_chosen(): void
    {
        $this->create([])->assertSessionHasNoErrors();
        $this->create(['expires_in_days' => null])->assertSessionHasNoErrors();

        $this->assertSame([null, null], $this->member->tokens()->pluck('expires_at')->all());
    }

    public function test_a_token_stops_working_when_it_expires(): void
    {
        $this->freezeSecond();
        $this->create(['expires_in_days' => 30])->assertSessionHasNoErrors();
        $plaintext = session('newApiToken');

        $this->assertTrue(now()->addDays(30)->equalTo($this->member->tokens()->sole()->expires_at));
        auth()->forgetGuards();
        $this->withToken($plaintext)->getJson('/api/v1/orders')->assertOk();
        $this->travel(31)->days();
        auth()->forgetGuards();
        $this->withToken($plaintext)->getJson('/api/v1/orders')->assertUnauthorized();
    }

    public function test_only_the_offered_expiries_are_accepted(): void
    {
        $this->create(['expires_in_days' => 31])->assertSessionHasErrors('expires_in_days');
        $this->create(['expires_in_days' => -30])->assertSessionHasErrors('expires_in_days');

        $this->assertSame(0, $this->member->tokens()->count());
    }

    public function test_the_page_gives_the_mcp_address(): void
    {
        $this->actingAs($this->member)->get(route('settings.api-tokens.index'))
            ->assertInertia(fn (Assert $page) => $page->where('mcpUrl', url('/mcp'))->where('expiryDays', [30, 90, 365]));
    }

    public function test_the_form_preselects_ninety_days(): void
    {
        $this->actingAs($this->member)->get(route('settings.api-tokens.index'))
            ->assertInertia(fn (Assert $page) => $page->where('defaultExpiryDays', 90));
    }

    public function test_the_reveal_says_when_the_new_token_expires(): void
    {
        $this->freezeSecond();
        $this->create(['expires_in_days' => 90])
            ->assertSessionHas('newApiTokenExpiresAt', now()->addDays(90)->toIso8601String());

        $this->actingAs($this->member)->get(route('settings.api-tokens.index'))
            ->assertInertia(fn (Assert $page) => $page->where('flash.newApiTokenExpiresAt', now()->addDays(90)->toIso8601String()));

        $this->create(['expires_in_days' => null])->assertSessionHas('newApiToken')->assertSessionMissing('newApiTokenExpiresAt');
    }

    public function test_the_read_only_preset_offers_only_permissions_that_change_nothing(): void
    {
        $member = $this->makeMember($this->org, ['view_products', 'view_orders', 'manage_stock', 'create_orders', 'export_data']);

        $this->actingAs($member)->get(route('settings.api-tokens.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('readOnlyAbilities', fn ($values) => collect($values)->sort()->values()->all() === ['view_orders', 'view_products']));
    }

    public function test_requires_authentication(): void
    {
        $this->get(route('settings.api-tokens.index'))->assertRedirect(route('login'));
    }
}
