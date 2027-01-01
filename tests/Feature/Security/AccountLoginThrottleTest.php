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
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * Sign in on the web from a browser holding $cookie (the known-devices
     * cookie value, if any) and return the value the browser now holds.
     */
    private function deviceCookieAfterSigningIn(string $email, ?string $cookie = null): string
    {
        auth()->logout();
        $request = $this->fromNewAddress();
        if ($cookie !== null) {
            $request = $request->withCookie(KnownSignInDevice::COOKIE, $cookie);
        }
        $response = $request->from('/login')->post('/login', ['email' => $email, 'password' => 'password'])->assertSessionHasNoErrors();
        $set = $response->getCookie(KnownSignInDevice::COOKIE);

        $this->assertNotNull($set, 'A successful sign-in sets the known-devices cookie.');
        $this->assertTrue($set->isHttpOnly());
        $this->assertGreaterThan(now()->addDays(90)->getTimestamp(), $set->getExpiresTime());
        $this->assertSame([KnownSignInDevice::COOKIE], array_values(array_filter(
            array_map(fn ($c) => $c->getName(), $response->headers->getCookies()),
            fn (string $name) => str_starts_with($name, 'known_device'),
        )), 'One known-devices cookie, never one per account.');
        auth()->logout();
        // The test application outlives the request: drop what it queued so
        // a later response does not send this browser's cookie again.
        app('cookie')->flushQueuedCookies();

        return (string) $set->getValue();
    }

    private function webLoginWithDeviceCookie(string $email, string $password, string $value): TestResponse
    {
        auth()->logout();

        return $this->fromNewAddress()->withCookie(KnownSignInDevice::COOKIE, $value)->from('/login')
            ->post('/login', ['email' => $email, 'password' => $password]);
    }

    /** @return list<string> account keys in the cookie, newest first */
    private function accountsIn(string $value): array
    {
        return array_map(fn (string $entry) => explode(':', $entry)[0], explode(',', $value));
    }

    public function test_a_browser_that_signed_in_before_is_not_held_by_the_account_limit(): void
    {
        $device = $this->deviceCookieAfterSigningIn('owner@example.com');
        $this->lockOut();

        $this->webLoginWithDeviceCookie('owner@example.com', 'password', $device)->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($this->user);
    }

    public function test_the_email_signs_in_whatever_capitals_are_typed(): void
    {
        // Phones capitalise the first letter. SQLite and PostgreSQL compare
        // text case-sensitively, so the sign-in used to fail there.
        $this->webLogin('Owner@Example.com', 'password')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user);

        $legacy = User::create([
            'name' => 'Legacy', 'email' => 'Legacy@Example.com', 'password' => Hash::make('password'),
            'organization_id' => $this->user->organization_id, 'role' => 'member',
        ]);
        $this->webLogin('legacy@example.com', 'password')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($legacy);
    }

    public function test_a_known_browser_is_recognised_whatever_capitals_are_typed(): void
    {
        $device = $this->deviceCookieAfterSigningIn('owner@example.com');
        $this->lockOut();

        $this->webLoginWithDeviceCookie('OWNER@example.com', 'password', $device)->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($this->user);
    }

    public function test_without_the_cookie_the_locked_account_is_still_refused(): void
    {
        $this->deviceCookieAfterSigningIn('owner@example.com');
        $this->lockOut();

        $this->webLogin('owner@example.com', 'password')->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_another_users_device_token_does_not_exempt(): void
    {
        User::create([
            'name' => 'Attacker', 'email' => 'attacker@example.com', 'password' => Hash::make('password'),
            'organization_id' => $this->user->organization_id, 'role' => 'member',
        ]);
        $theirs = $this->deviceCookieAfterSigningIn('attacker@example.com');
        $this->lockOut();

        // Their own token, filed under the owner's account.
        [, $token] = explode(':', $theirs);
        $forged = app(KnownSignInDevice::class)->accountKey('owner@example.com').':'.$token;

        $this->webLoginWithDeviceCookie('owner@example.com', 'password', $forged)->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_a_device_cookie_stops_working_when_the_password_changes(): void
    {
        $device = $this->deviceCookieAfterSigningIn('owner@example.com');
        $this->user->forceFill(['password' => Hash::make('password')])->save();
        $this->lockOut();

        $this->webLoginWithDeviceCookie('owner@example.com', 'password', $device)->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_signing_in_through_remember_me_makes_the_browser_known(): void
    {
        $this->user->forceFill(['remember_token' => 'remembered-browser-token'])->save();
        $recaller = $this->user->id.'|remembered-browser-token|'.$this->user->getAuthPassword();

        $response = $this->fromNewAddress()->withCookie(auth()->guard('web')->getRecallerName(), $recaller)->get('/dashboard');

        $this->assertAuthenticatedAs($this->user);
        $this->assertTrue(auth()->guard('web')->viaRemember());
        $device = $response->getCookie(KnownSignInDevice::COOKIE)?->getValue();
        $this->assertNotNull($device, 'A remember-me sign-in sets the known-devices cookie.');

        auth()->logout();
        $this->lockOut();

        $this->webLoginWithDeviceCookie('owner@example.com', 'password', (string) $device)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_a_request_in_a_signed_in_session_does_not_set_the_cookie(): void
    {
        $this->actingAs($this->user)->get('/dashboard')->assertCookieMissing(KnownSignInDevice::COOKIE);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function ownPasswordChanges(): iterable
    {
        yield 'account settings' => ['patch', 'settings.account.update.password'];
        yield 'profile' => ['put', 'password.update'];
    }

    #[DataProvider('ownPasswordChanges')]
    public function test_changing_your_own_password_keeps_only_this_browser_known(string $method, string $route): void
    {
        config(['auth.password_check_breached' => false]);
        $otherBrowser = $this->deviceCookieAfterSigningIn('owner@example.com');

        $response = $this->actingAs($this->user)->from('/settings')->{$method}(route($route), [
            'current_password' => 'password',
            'password' => 'a-new-long-passphrase',
            'password_confirmation' => 'a-new-long-passphrase',
        ])->assertSessionHasNoErrors();

        $device = $response->getCookie(KnownSignInDevice::COOKIE)?->getValue();
        $this->assertNotNull($device, 'The browser that changed the password stays known.');
        auth()->logout();
        $this->lockOut();

        // Another browser's entry was for the old password.
        $this->webLoginWithDeviceCookie('owner@example.com', 'a-new-long-passphrase', $otherBrowser)->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->webLoginWithDeviceCookie('owner@example.com', 'a-new-long-passphrase', (string) $device)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ownEmailChanges(): iterable
    {
        yield 'account settings' => ['settings.account.update.profile'];
        yield 'profile' => ['profile.update'];
    }

    #[DataProvider('ownEmailChanges')]
    public function test_changing_your_own_email_keeps_this_browser_known(string $route): void
    {
        $before = $this->deviceCookieAfterSigningIn('owner@example.com');

        $response = $this->actingAs($this->user)->withCookie(KnownSignInDevice::COOKIE, $before)->from('/settings')
            ->patch(route($route), [
                'name' => 'Owner',
                'email' => 'renamed@example.com',
                'current_password' => 'password',
            ])->assertSessionHasNoErrors();

        $device = $response->getCookie(KnownSignInDevice::COOKIE)?->getValue();
        $this->assertNotNull($device, 'The browser that changed the email stays known.');
        auth()->logout();
        app('cookie')->flushQueuedCookies();
        $this->lockOut('renamed@example.com');

        $this->webLoginWithDeviceCookie('renamed@example.com', 'password', (string) $device)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user);
    }

    #[DataProvider('ownEmailChanges')]
    public function test_a_profile_save_that_does_not_change_the_email_sets_no_device_cookie(string $route): void
    {
        $this->actingAs($this->user)->from('/settings')
            ->patch(route($route), ['name' => 'New name', 'email' => 'owner@example.com'])
            ->assertSessionHasNoErrors()
            ->assertCookieMissing(KnownSignInDevice::COOKIE);

        $this->actingAs($this->user)->from('/settings')
            ->patch(route($route), ['name' => 'Owner', 'email' => 'renamed@example.com', 'current_password' => 'wrong'])
            ->assertSessionHasErrors('current_password')
            ->assertCookieMissing(KnownSignInDevice::COOKIE);
    }

    public function test_the_api_is_still_limited_with_a_device_cookie(): void
    {
        $device = $this->deviceCookieAfterSigningIn('owner@example.com');
        $this->lockOut();

        $this->fromNewAddress()->withCookie(KnownSignInDevice::COOKIE, $device)
            ->postJson('/api/v1/login', ['email' => 'owner@example.com', 'password' => 'password'])
            ->assertStatus(429);
    }

    public function test_a_shared_station_keeps_one_small_cookie_for_the_ten_latest_accounts(): void
    {
        $emails = [];
        for ($i = 1; $i <= KnownSignInDevice::MAX_ACCOUNTS + 1; $i++) {
            $emails[$i] = 'packer-'.$i.'-with-a-rather-long-address@warehouse-station.example.com';
            User::create([
                'name' => 'Packer '.$i, 'email' => $emails[$i], 'password' => Hash::make('password'),
                'organization_id' => $this->user->organization_id, 'role' => 'member',
            ]);
        }

        $cookie = null;
        foreach ($emails as $email) {
            $cookie = $this->deviceCookieAfterSigningIn($email, $cookie);
        }

        $device = app(KnownSignInDevice::class);
        $accounts = $this->accountsIn($cookie);
        $this->assertCount(KnownSignInDevice::MAX_ACCOUNTS, $accounts);
        $this->assertSame($device->accountKey($emails[11]), $accounts[0], 'Newest first.');
        $this->assertNotContains($device->accountKey($emails[1]), $accounts, 'The oldest account is dropped.');

        // Signing in again moves an account to the front without a duplicate.
        $cookie = $this->deviceCookieAfterSigningIn($emails[5], $cookie);
        $accounts = $this->accountsIn($cookie);
        $this->assertCount(KnownSignInDevice::MAX_ACCOUNTS, $accounts);
        $this->assertSame($device->accountKey($emails[5]), $accounts[0]);
        $this->assertCount(1, array_keys($accounts, $device->accountKey($emails[5])));

        // What the browser stores and sends back stays well under the 4096-byte cookie limit.
        $response = $this->webLoginWithDeviceCookie($emails[6], 'password', $cookie)->assertSessionHasNoErrors();
        $raw = $response->getCookie(KnownSignInDevice::COOKIE, decrypt: false);
        $this->assertLessThan(4096, strlen($raw->getName().'='.$raw->getValue()));
        auth()->logout();

        // The dropped account is no longer exempt; one still in the list is.
        $this->lockOut($emails[1]);
        $this->webLoginWithDeviceCookie($emails[1], 'password', $cookie)->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->lockOut($emails[2]);
        $this->webLoginWithDeviceCookie($emails[2], 'password', $cookie)->assertSessionHasNoErrors();
    }

    public function test_a_tampered_or_malformed_cookie_is_ignored(): void
    {
        $this->lockOut();

        foreach (['', 'garbage', str_repeat('a', 20).':'.str_repeat('b', 64), app(KnownSignInDevice::class)->accountKey('owner@example.com').':'] as $value) {
            $this->webLoginWithDeviceCookie('owner@example.com', 'password', $value)->assertSessionHasErrors('email');
            $this->assertGuest();
        }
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
