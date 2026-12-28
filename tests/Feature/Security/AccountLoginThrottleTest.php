<?php

namespace Tests\Feature\Security;

use App\Domains\Organizations\Services\AccountLoginLimiter;
use App\Domains\Organizations\Services\KnownSignInDevice;
use App\Models\Auth\Organization;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Wrong passwords at sign-in are limited per account as well as per client
 * address, so a client that can pick its address (forwarded headers through
 * a trusted proxy, or simply many addresses) cannot guess one account's
 * password without limit.
 */
class AccountLoginThrottleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private int $address = 0;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');
        config(['trustedproxy.proxies' => 'private_ranges']);

        $organization = Organization::create(['name' => 'Org', 'email' => 'org@example.com']);
        $this->user = User::create([
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'password' => Hash::make('password'),
            'organization_id' => $organization->id,
            'role' => 'admin',
        ]);
    }

    /** Each request comes from a new forwarded address through a LAN proxy. */
    private function fromNewAddress(): static
    {
        $this->address++;

        return $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
            ->withHeader('X-Forwarded-For', '10.1.'.intdiv($this->address, 250).'.'.($this->address % 250 + 1));
    }

    private function webLogin(string $email, string $password): TestResponse
    {
        auth()->logout();

        return $this->fromNewAddress()->from('/login')->post('/login', ['email' => $email, 'password' => $password]);
    }

    private function apiLogin(string $email, string $password): TestResponse
    {
        return $this->fromNewAddress()->postJson('/api/v1/login', ['email' => $email, 'password' => $password]);
    }

    public function test_web_sign_in_is_throttled_per_account_whatever_the_address(): void
    {
        for ($i = 0; $i < AccountLoginLimiter::MAX_FAILURES; $i++) {
            $this->webLogin('owner@example.com', 'wrong-'.$i)->assertSessionHasErrors('email');
        }

        $this->webLogin('owner@example.com', 'password')->assertSessionHasErrors('email');
        $this->assertGuest();

        // Five more attempts with the right password are still refused.
        for ($i = 0; $i < 5; $i++) {
            $this->webLogin('Owner@Example.com', 'password')->assertSessionHasErrors('email');
            $this->assertGuest();
        }
    }

    public function test_api_sign_in_is_throttled_per_account_whatever_the_address(): void
    {
        for ($i = 0; $i < AccountLoginLimiter::MAX_FAILURES; $i++) {
            $this->apiLogin('owner@example.com', 'wrong-'.$i)->assertStatus(422);
        }

        $this->apiLogin('owner@example.com', 'password')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonMissingPath('token');

        $this->assertSame(0, $this->user->tokens()->count());
    }

    public function test_web_and_api_share_the_budget(): void
    {
        for ($i = 0; $i < AccountLoginLimiter::MAX_FAILURES / 2; $i++) {
            $this->webLogin('owner@example.com', 'wrong')->assertSessionHasErrors('email');
            $this->apiLogin('owner@example.com', 'wrong')->assertStatus(422);
        }

        $this->webLogin('owner@example.com', 'password')->assertSessionHasErrors('email');
        $this->apiLogin('owner@example.com', 'password')->assertStatus(429);
    }

    public function test_the_lock_lifts_after_an_hour(): void
    {
        for ($i = 0; $i < AccountLoginLimiter::MAX_FAILURES; $i++) {
            $this->webLogin('owner@example.com', 'wrong');
        }

        $this->travel(AccountLoginLimiter::DECAY_SECONDS + 1)->seconds();

        $this->webLogin('owner@example.com', 'password')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_a_successful_sign_in_below_the_limit_clears_the_count(): void
    {
        for ($i = 0; $i < AccountLoginLimiter::MAX_FAILURES - 1; $i++) {
            $this->webLogin('owner@example.com', 'wrong');
        }
        $this->webLogin('owner@example.com', 'password')->assertSessionHasNoErrors();

        for ($i = 0; $i < AccountLoginLimiter::MAX_FAILURES - 1; $i++) {
            $this->webLogin('owner@example.com', 'wrong');
        }
        $this->webLogin('owner@example.com', 'password')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_other_accounts_are_not_affected(): void
    {
        User::create([
            'name' => 'Other', 'email' => 'other@example.com', 'password' => Hash::make('password'),
            'organization_id' => $this->user->organization_id, 'role' => 'member',
        ]);

        for ($i = 0; $i < AccountLoginLimiter::MAX_FAILURES; $i++) {
            $this->webLogin('owner@example.com', 'wrong');
        }

        $this->webLogin('other@example.com', 'password')->assertSessionHasNoErrors();
        $this->apiLogin('other@example.com', 'password')->assertOk()->assertJsonPath('token_type', 'Bearer');
    }

    public function test_an_unknown_email_is_throttled_the_same_way(): void
    {
        for ($i = 0; $i < AccountLoginLimiter::MAX_FAILURES; $i++) {
            $this->apiLogin('nobody@example.com', 'wrong')->assertStatus(422);
        }

        $this->apiLogin('nobody@example.com', 'wrong')->assertStatus(429);
    }

    public function test_the_per_address_limit_still_applies(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);

        for ($i = 0; $i < 5; $i++) {
            $this->from('/login')->post('/login', ['email' => 'owner@example.com', 'password' => 'wrong']);
        }

        $this->from('/login')->post('/login', ['email' => 'owner@example.com', 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    // ── Keeping the owner able to sign in ────────────────────────────

    private function lockOut(string $email = 'owner@example.com'): void
    {
        for ($i = 0; $i < AccountLoginLimiter::MAX_FAILURES; $i++) {
            $this->apiLogin($email, 'wrong-'.$i)->assertStatus(422);
        }
    }

    /** Sign in once on the web and return the known-device cookie the browser was given. */
    private function deviceCookieAfterSigningIn(string $email): string
    {
        $name = app(KnownSignInDevice::class)->cookieName($email);
        $response = $this->webLogin($email, 'password')->assertSessionHasNoErrors();
        $cookie = $response->getCookie($name);

        $this->assertNotNull($cookie, 'A successful sign-in sets the known-device cookie.');
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertGreaterThan(now()->addDays(90)->getTimestamp(), $cookie->getExpiresTime());
        auth()->logout();

        return (string) $cookie->getValue();
    }

    private function webLoginWithDeviceCookie(string $email, string $password, string $cookieName, string $value): TestResponse
    {
        auth()->logout();

        return $this->fromNewAddress()->withCookie($cookieName, $value)->from('/login')
            ->post('/login', ['email' => $email, 'password' => $password]);
    }

    public function test_a_browser_that_signed_in_before_is_not_held_by_the_account_limit(): void
    {
        $device = $this->deviceCookieAfterSigningIn('owner@example.com');
        $this->lockOut();

        $this->webLoginWithDeviceCookie('owner@example.com', 'password', app(KnownSignInDevice::class)->cookieName('owner@example.com'), $device)
            ->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($this->user);
    }

    public function test_without_the_cookie_the_locked_account_is_still_refused(): void
    {
        $this->deviceCookieAfterSigningIn('owner@example.com');
        $this->lockOut();

        $this->webLogin('owner@example.com', 'password')->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_another_users_device_cookie_does_not_exempt(): void
    {
        User::create([
            'name' => 'Attacker', 'email' => 'attacker@example.com', 'password' => Hash::make('password'),
            'organization_id' => $this->user->organization_id, 'role' => 'member',
        ]);
        $theirs = $this->deviceCookieAfterSigningIn('attacker@example.com');
        $this->lockOut();

        // Their own cookie, renamed to the owner's cookie name.
        $this->webLoginWithDeviceCookie('owner@example.com', 'password', app(KnownSignInDevice::class)->cookieName('owner@example.com'), $theirs)
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_a_device_cookie_stops_working_when_the_password_changes(): void
    {
        $device = $this->deviceCookieAfterSigningIn('owner@example.com');
        $this->user->forceFill(['password' => Hash::make('password')])->save();
        $this->lockOut();

        $this->webLoginWithDeviceCookie('owner@example.com', 'password', app(KnownSignInDevice::class)->cookieName('owner@example.com'), $device)
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_the_api_is_still_limited_with_a_device_cookie(): void
    {
        $device = $this->deviceCookieAfterSigningIn('owner@example.com');
        $this->lockOut();

        $this->fromNewAddress()->withCookie(app(KnownSignInDevice::class)->cookieName('owner@example.com'), $device)
            ->postJson('/api/v1/login', ['email' => 'owner@example.com', 'password' => 'password'])
            ->assertStatus(429);
    }

    public function test_completing_a_password_reset_clears_the_account_limit(): void
    {
        Notification::fake();
        $this->lockOut();

        $this->post('/reset-password', [
            'token' => Password::createToken($this->user),
            'email' => 'owner@example.com',
            'password' => 'a-new-long-passphrase',
            'password_confirmation' => 'a-new-long-passphrase',
        ])->assertSessionHasNoErrors();

        $this->webLogin('owner@example.com', 'a-new-long-passphrase')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_an_operator_can_clear_the_account_limit(): void
    {
        $this->lockOut('Owner@Example.com');

        $this->artisan('inventoros:unlock-sign-in', ['email' => 'owner@example.com'])
            ->expectsOutputToContain('owner@example.com')
            ->assertSuccessful();

        $this->webLogin('owner@example.com', 'password')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user);
    }
}
