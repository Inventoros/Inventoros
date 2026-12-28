<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Auth\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * A token minted through the API never outlives the token that minted it,
 * and tokens issued by POST /api/v1/login expire.
 */
class TokenExpiryTest extends TestCase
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
    private function mint(string $callerToken, array $body): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($callerToken)->postJson('/api/v1/tokens', $body);
    }

    private function tokenRow(string $plainText): PersonalAccessToken
    {
        return PersonalAccessToken::findToken($plainText);
    }

    public function test_a_minted_token_never_outlives_the_token_that_minted_it(): void
    {
        $this->freezeSecond();
        $parent = $this->admin->createToken('integration', ['*'], now()->addDays(30));

        $child = $this->mint($parent->plainTextToken, ['name' => 'sync'])->assertCreated()->json('token');

        $childRow = $this->tokenRow($child);
        $this->assertNotNull($childRow->expires_at);
        $this->assertTrue($childRow->expires_at->lessThanOrEqualTo($parent->accessToken->expires_at));

        $this->travel(31)->days();
        $this->app['auth']->forgetGuards();
        $this->withToken($child)->getJson('/api/v1/user')->assertUnauthorized();
    }

    public function test_a_longer_requested_expiry_is_capped_at_the_calling_token(): void
    {
        $this->freezeSecond();
        $parent = $this->admin->createToken('integration', ['*'], now()->addDays(30));

        $child = $this->mint($parent->plainTextToken, ['name' => 'sync', 'expires_in_days' => 365])
            ->assertCreated()->json('token');

        $this->assertEquals(now()->addDays(30), $this->tokenRow($child)->expires_at);
    }

    public function test_a_shorter_requested_expiry_is_kept(): void
    {
        $this->freezeSecond();
        $parent = $this->admin->createToken('integration', ['*'], now()->addDays(365));

        $child = $this->mint($parent->plainTextToken, ['name' => 'sync', 'expires_in_days' => 30])
            ->assertCreated()->json('token');

        $this->assertEquals(now()->addDays(30), $this->tokenRow($child)->expires_at);
    }

    public function test_a_token_minted_from_a_token_without_expiry_gets_the_default_expiry(): void
    {
        $this->freezeSecond();
        $parent = $this->admin->createToken('old')->plainTextToken;

        $response = $this->mint($parent, ['name' => 'sync'])->assertCreated();

        $this->assertEquals(now()->addDays(90), $this->tokenRow($response->json('token'))->expires_at);
        $response->assertJsonPath('expires_at', now()->addDays(90)->toIso8601String());
    }

    public function test_a_token_minted_from_a_token_without_expiry_gets_the_requested_expiry(): void
    {
        $this->freezeSecond();
        $parent = $this->admin->createToken('old')->plainTextToken;

        $child = $this->mint($parent, ['name' => 'sync', 'expires_in_days' => 365])->assertCreated()->json('token');

        $this->assertEquals(now()->addDays(365), $this->tokenRow($child)->expires_at);
    }

    public function test_a_token_minted_without_a_bearer_token_gets_the_default_expiry(): void
    {
        $this->freezeSecond();
        Sanctum::actingAs($this->admin);

        $child = $this->postJson('/api/v1/tokens', ['name' => 'sync'])->assertCreated()->json('token');

        $this->assertEquals(now()->addDays(90), $this->tokenRow($child)->expires_at);
    }

    public function test_an_empty_or_missing_expiry_gets_the_default_expiry(): void
    {
        $this->freezeSecond();
        $parent = $this->admin->createToken('old')->plainTextToken;

        foreach ([['expires_in_days' => null], ['expires_in_days' => ''], []] as $expiry) {
            $response = $this->mint($parent, ['name' => 'sync'] + $expiry)->assertCreated();

            $this->assertEquals(now()->addDays(90), $this->tokenRow($response->json('token'))->expires_at, json_encode($expiry));
            $response->assertJsonPath('expires_at', now()->addDays(90)->toIso8601String());
        }
    }

    public function test_an_expiry_outside_the_list_is_refused_and_mints_nothing(): void
    {
        $parent = $this->admin->createToken('old')->plainTextToken;

        $this->mint($parent, ['name' => 'sync', 'expires_in_days' => 60])
            ->assertStatus(422)->assertJsonValidationErrors(['expires_in_days']);

        $this->assertSame(1, $this->admin->tokens()->count());
    }

    public function test_only_the_offered_expiries_are_accepted(): void
    {
        $parent = $this->admin->createToken('old')->plainTextToken;

        foreach ([0, 7, 3650, 'never'] as $days) {
            $this->mint($parent, ['name' => 'sync', 'expires_in_days' => $days])
                ->assertStatus(422)->assertJsonValidationErrors(['expires_in_days']);
        }

        $this->assertSame(1, $this->admin->tokens()->count());
    }

    public function test_a_login_token_expires_after_the_default_thirty_days(): void
    {
        $this->freezeSecond();

        $response = $this->postJson('/api/v1/login', [
            'email' => $this->admin->email,
            'password' => 'password',
        ])->assertOk();

        $token = $response->json('token');
        $this->assertEquals(now()->addDays(30), $this->tokenRow($token)->expires_at);
        $response->assertJsonPath('expires_at', now()->addDays(30)->toIso8601String());

        $this->travel(31)->days();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/user')->assertUnauthorized();
    }

    public function test_the_login_token_lifetime_is_configurable(): void
    {
        $this->freezeSecond();
        config(['auth.api_login_token_days' => 7]);

        $token = $this->postJson('/api/v1/login', [
            'email' => $this->admin->email,
            'password' => 'password',
        ])->assertOk()->json('token');

        $this->assertEquals(now()->addDays(7), $this->tokenRow($token)->expires_at);
    }

    public function test_tokens_issued_before_the_change_keep_working_without_expiry(): void
    {
        $old = $this->admin->createToken('before-upgrade')->plainTextToken;

        $this->travel(400)->days();
        $this->app['auth']->forgetGuards();
        $this->withToken($old)->getJson('/api/v1/user')->assertOk();
        $this->assertNull($this->tokenRow($old)->expires_at);
    }
}
