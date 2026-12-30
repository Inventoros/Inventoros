<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Domains\Organizations\Models\PersonalAccessToken;
use App\Domains\Organizations\Services\OrganizationMembershipService;
use App\Domains\Organizations\Services\UserManagementService;
use App\Models\Auth\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * A token minted through POST /api/v1/tokens remembers the token that
 * minted it, and goes when that token is revoked: by DELETE /tokens/{id},
 * by logout, from Settings, or with its user. Nothing else goes with it.
 */
class MintedTokenRevocationTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        $this->org = $this->makeOrganization('Acme');
        $this->admin = $this->makeAdmin($this->org);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function mint(string $callerToken, array $body = []): string
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($callerToken)
            ->postJson('/api/v1/tokens', $body + ['name' => 'integration'])
            ->assertCreated()
            ->json('token');
    }

    private function asToken(string $plainText): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($plainText)->getJson('/api/v1/user');
    }

    private function row(string $plainText): ?PersonalAccessToken
    {
        return PersonalAccessToken::findToken($plainText);
    }

    public function test_revoking_the_parent_through_the_api_revokes_the_minted_token(): void
    {
        $parent = $this->admin->createToken('temporary', ['*']);
        $child = $this->mint($parent->plainTextToken);
        $this->asToken($child)->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($parent->plainTextToken)
            ->deleteJson('/api/v1/tokens/'.$parent->accessToken->id)
            ->assertOk();

        $this->asToken($child)->assertUnauthorized();
        $this->assertNull($this->row($child));
    }

    public function test_logging_out_with_the_parent_revokes_the_minted_token(): void
    {
        $parent = $this->admin->createToken('temporary', ['*']);
        $child = $this->mint($parent->plainTextToken);

        $this->app['auth']->forgetGuards();
        $this->withToken($parent->plainTextToken)->postJson('/api/v1/logout')->assertOk();

        $this->asToken($child)->assertUnauthorized();
    }

    public function test_revoking_the_parent_revokes_tokens_minted_from_its_minted_tokens(): void
    {
        $parent = $this->admin->createToken('temporary', ['*']);
        $child = $this->mint($parent->plainTextToken);
        $grandchild = $this->mint($child);

        $this->admin->tokens()->whereKey($parent->accessToken->id)->sole()->delete();

        $this->asToken($child)->assertUnauthorized();
        $this->asToken($grandchild)->assertUnauthorized();
    }

    /**
     * Ids of personal access tokens deleted while $action runs, in order,
     * one entry per delete statement.
     *
     * @return list<list<int>>
     */
    private function tokenDeletes(callable $action): array
    {
        $deletes = [];
        DB::listen(function ($query) use (&$deletes) {
            if (preg_match('/^delete from\s+["`]?personal_access_tokens["`]?/i', $query->sql) === 1) {
                $deletes[] = array_map('intval', $query->bindings);
            }
        });

        $action();

        return $deletes;
    }

    /**
     * A chain of tokens each minted from the one before, root first.
     *
     * @return list<int>
     */
    private function chain(User $user, int $length, ?int $organizationId = null): array
    {
        $ids = [];
        $parent = null;

        for ($i = 0; $i < $length; $i++) {
            $token = $user->createToken('link '.$i, ['*'])->accessToken;
            $token->forceFill(array_filter([
                'parent_token_id' => $parent,
                'organization_id' => $organizationId,
            ], fn ($value) => $value !== null))->save();
            $ids[] = $parent = (int) $token->id;
        }

        return $ids;
    }

    public function test_minted_tokens_go_one_at_a_time_before_the_token_that_minted_them(): void
    {
        $parent = $this->admin->createToken('temporary', ['*']);
        $child = $this->mint($parent->plainTextToken);
        $grandchild = $this->mint($child);

        $ids = [(int) $this->row($child)->id, (int) $this->row($grandchild)->id];
        $this->assertEqualsCanonicalizing($ids, $parent->accessToken->mintedTokenIds());

        // No delete may leave the foreign key a row to cascade to: SQLite
        // installs may not enforce it, and MySQL stops after 15 levels.
        $deletes = $this->tokenDeletes(fn () => $this->admin->tokens()->whereKey($parent->accessToken->id)->sole()->delete());

        $this->assertSame([[$ids[1]], [$ids[0]], [(int) $parent->accessToken->id]], $deletes);
        $this->assertNull($this->row($child));
        $this->assertNull($this->row($grandchild));
    }

    public function test_revoking_the_root_of_a_chain_deeper_than_mysql_cascades_revokes_all_of_it(): void
    {
        $root = $this->admin->createToken('leaked', ['*']);
        $chain = $this->chain($this->admin, 17);
        PersonalAccessToken::query()->whereKey($chain[0])->update(['parent_token_id' => $root->accessToken->id]);

        $deletes = $this->tokenDeletes(function () use ($root) {
            $this->app['auth']->forgetGuards();
            $this->withToken($root->plainTextToken)
                ->deleteJson('/api/v1/tokens/'.$root->accessToken->id)
                ->assertOk();
        });

        // Deepest first, one token per statement, the root last.
        $this->assertSame(array_map(fn (int $id) => [$id], [...array_reverse($chain), (int) $root->accessToken->id]), $deletes);
        $this->assertSame(0, $this->admin->tokens()->count());
    }

    public function test_a_password_reset_revokes_a_deep_chain(): void
    {
        $member = $this->makeAdmin($this->org);
        $this->chain($member, 17);
        $other = $this->admin->createToken('someone else', ['*']);

        $this->post(route('password.store'), [
            'token' => Password::createToken($member),
            'email' => $member->email,
            'password' => 'a-new-Passw0rd!x',
            'password_confirmation' => 'a-new-Passw0rd!x',
        ])->assertSessionHasNoErrors();

        $this->assertSame(0, $member->tokens()->count());
        $this->assertNotNull($this->row($other->plainTextToken));
    }

    public function test_an_administrator_setting_a_password_revokes_a_deep_chain(): void
    {
        $member = $this->makeMember($this->org, ['view_orders']);
        $this->chain($member, 17);

        app(UserManagementService::class)->update($this->admin, $member, [
            'name' => $member->name, 'email' => $member->email, 'role' => 'member', 'password' => 'a-new-Passw0rd!x',
        ]);

        $this->assertSame(0, $member->tokens()->count());
    }

    public function test_removing_a_member_revokes_a_deep_chain_in_that_organization_only(): void
    {
        $other = $this->makeOrganization('Other');
        $other->forceFill(['is_active' => true])->save();
        $member = $this->makeAdmin($this->org);
        app(OrganizationMembershipService::class)->add($other, $member, 'member', $this->admin);
        $chain = $this->chain($member, 17, (int) $other->id);
        $home = $member->createToken('home', ['*'])->accessToken;

        $deletes = $this->tokenDeletes(fn () => app(OrganizationMembershipService::class)->remove($other, $member, $this->admin));

        $this->assertSame(array_map(fn (int $id) => [$id], array_reverse($chain)), $deletes);
        $this->assertSame([(int) $home->id], $member->tokens()->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_revoking_tokens_listed_with_their_parents_still_goes_deepest_first(): void
    {
        $chain = $this->chain($this->admin, 4);

        $deletes = $this->tokenDeletes(fn () => PersonalAccessToken::revokeWithMinted([$chain[0], $chain[2], $chain[1]]));

        $this->assertSame(array_map(fn (int $id) => [$id], array_reverse($chain)), $deletes);
    }

    public function test_the_minted_token_records_its_parent_from_the_calling_token_only(): void
    {
        $parent = $this->admin->createToken('temporary', ['*']);
        $other = $this->admin->createToken('other', ['*']);

        $child = $this->mint($parent->plainTextToken, ['parent_token_id' => $other->accessToken->id]);

        $this->assertSame($parent->accessToken->id, $this->row($child)->parent_token_id);
        $this->assertNull($parent->accessToken->fresh()->parent_token_id);
    }

    public function test_revoking_a_minted_token_leaves_its_parent_and_siblings(): void
    {
        $parent = $this->admin->createToken('temporary', ['*']);
        $first = $this->mint($parent->plainTextToken);
        $second = $this->mint($parent->plainTextToken);

        $this->app['auth']->forgetGuards();
        $this->withToken($first)->postJson('/api/v1/logout')->assertOk();

        $this->asToken($parent->plainTextToken)->assertOk();
        $this->asToken($second)->assertOk();
    }

    public function test_other_tokens_of_the_user_survive_the_parents_revocation(): void
    {
        $parent = $this->admin->createToken('temporary', ['*']);
        $this->mint($parent->plainTextToken);

        // Made in Settings (a session, so no parent) and one minted elsewhere.
        $this->actingAs($this->admin)->post(route('settings.api-tokens.store'), [
            'name' => 'Accounting', 'abilities' => ['view_orders'], 'current_password' => 'password',
        ])->assertSessionHasNoErrors();
        $settingsToken = session('newApiToken');
        $this->assertNull($this->row($settingsToken)->parent_token_id);
        $unrelatedParent = $this->admin->createToken('long-lived', ['*']);
        $unrelatedChild = $this->mint($unrelatedParent->plainTextToken);

        $this->app['auth']->forgetGuards();
        $this->withToken($parent->plainTextToken)->postJson('/api/v1/logout')->assertOk();

        $this->asToken($settingsToken)->assertOk();
        $this->asToken($unrelatedParent->plainTextToken)->assertOk();
        $this->asToken($unrelatedChild)->assertOk();
    }

    public function test_revoking_the_parent_in_settings_revokes_the_minted_token(): void
    {
        $parent = $this->admin->createToken('temporary', ['*']);
        $child = $this->mint($parent->plainTextToken);

        $this->actingAs($this->admin)
            ->delete(route('settings.api-tokens.destroy', $parent->accessToken->id))
            ->assertRedirect(route('settings.api-tokens.index'));

        $this->asToken($child)->assertUnauthorized();
    }

    public function test_settings_shows_where_a_token_came_from_and_how_many_go_with_it(): void
    {
        $parent = $this->admin->createToken('temporary', ['*']);
        $child = $this->mint($parent->plainTextToken, ['name' => 'sync']);
        $this->mint($child, ['name' => 'nightly']);
        $this->admin->createToken('standalone', ['*']);

        $this->actingAs($this->admin)->get(route('settings.api-tokens.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('tokens', fn ($tokens) => collect($tokens)->mapWithKeys(fn ($token) => [
                    $token['name'] => [$token['minted_from'], $token['minted_count']],
                ])->sortKeys()->all() === [
                    'nightly' => ['sync', 0],
                    'standalone' => [null, 0],
                    'sync' => ['temporary', 1],
                    'temporary' => [null, 2],
                ]));
    }

    public function test_a_password_reset_by_an_administrator_still_revokes_every_token(): void
    {
        $member = $this->makeMember($this->org, ['view_orders']);
        $parent = $member->createToken('temporary', ['view_orders']);
        $child = $this->mint($parent->plainTextToken);

        $member->tokens()->get()->each->delete();

        $this->asToken($child)->assertUnauthorized();
        $this->assertSame(0, $member->tokens()->count());
    }

    public function test_deleting_the_user_leaves_no_minted_token_working(): void
    {
        $member = $this->makeAdmin($this->org);
        $parent = $member->createToken('temporary', ['*']);
        $child = $this->mint($parent->plainTextToken);

        $member->delete();

        $this->asToken($child)->assertUnauthorized();
    }

    public function test_a_user_deleted_in_their_own_request_is_logged_without_an_actor(): void
    {
        $member = $this->makeAdmin($this->org);
        $this->actingAs($member);

        $member->delete();

        $this->assertDatabaseHas('activity_logs', [
            'subject_type' => $member->getMorphClass(),
            'subject_id' => $member->getKey(),
            'action' => 'deleted',
            'user_id' => null,
        ]);
    }

    public function test_tokens_from_before_the_upgrade_have_no_parent(): void
    {
        $this->assertTrue(Schema::hasColumn('personal_access_tokens', 'parent_token_id'));

        $token = $this->admin->createToken('legacy', ['*']);

        $this->assertNull($token->accessToken->fresh()->parent_token_id);
    }
}
