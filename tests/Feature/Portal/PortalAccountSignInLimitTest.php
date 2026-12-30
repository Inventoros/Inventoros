<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Domains\Organizations\Services\AccountLoginLimiter;
use App\Domains\Organizations\Services\KnownSignInDevice;
use App\Domains\Organizations\Services\SecurityEventLogger;
use App\Domains\Sales\Services\PortalInvitationService;
use App\Domains\Sales\Services\PortalKnownDevice;
use App\Enums\SecurityEvent;
use App\Models\ActivityLog;
use App\Models\Auth\Organization;
use App\Models\CustomerContact;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Wrong passwords at the customer portal are limited per contact account
 * (organization + email) as well as per client address, so a client that can
 * pick its address cannot guess a contact's password without limit. The
 * owner keeps a way in: a browser that signed in before, a password reset,
 * and a staff unlock on the customer page.
 */
class PortalAccountSignInLimitTest extends TestCase
{
    use BuildsPortalFixtures, RefreshDatabase;

    private Organization $org;

    private CustomerContact $contact;

    private int $address = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        config(['trustedproxy.proxies' => 'private_ranges']);

        $this->org = $this->makeOrganization('Acme Wholesale');
        $this->contact = $this->makeContact($this->makeCustomer($this->org, 'Buyer Ltd'), 'buyer@example.test');
    }

    /** Each request comes from a new forwarded address through a LAN proxy. */
    private function fromNewAddress(): static
    {
        $this->address++;

        return $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
            ->withHeader('X-Forwarded-For', '10.1.'.intdiv($this->address, 250).'.'.($this->address % 250 + 1));
    }

    private function portalLogin(string $password, string $email = 'buyer@example.test', ?Organization $org = null, ?string $device = null): TestResponse
    {
        Auth::guard('customer')->logout();
        $request = $this->fromNewAddress();
        if ($device !== null) {
            $request = $request->withCookie(PortalKnownDevice::COOKIE, $device);
        }

        return $request->post($this->portalUrl($org ?? $this->org, 'login'), ['email' => $email, 'password' => $password]);
    }

    private function lockOut(string $email = 'buyer@example.test', ?Organization $org = null): void
    {
        for ($i = 0; $i < AccountLoginLimiter::MAX_FAILURES; $i++) {
            $this->portalLogin('wrong-'.$i, $email, $org)->assertSessionHasErrors('email');
        }
    }

    private function assertLockedOut(TestResponse $response): void
    {
        $response->assertSessionHasErrors('email');
        $this->assertStringStartsWith('Too many sign-in attempts.', (string) session('errors')->first('email'));
        $this->assertGuest('customer');
    }

    /** Sign in from a fresh browser and return the portal known-devices cookie it was given. */
    private function deviceCookieAfterSigningIn(string $email = 'buyer@example.test'): string
    {
        $response = $this->portalLogin('secret-password', $email)->assertSessionHasNoErrors();
        $set = $response->getCookie(PortalKnownDevice::COOKIE);

        $this->assertNotNull($set, 'A successful portal sign-in sets the portal known-devices cookie.');
        $this->assertTrue($set->isHttpOnly());
        $this->assertNull($response->getCookie(KnownSignInDevice::COOKIE), 'The staff known-devices cookie is left alone.');

        Auth::guard('customer')->logout();
        app('cookie')->flushQueuedCookies();

        return (string) $set->getValue();
    }

    public function test_portal_sign_in_is_limited_per_account_whatever_the_address(): void
    {
        for ($i = 0; $i <= AccountLoginLimiter::MAX_FAILURES; $i++) {
            $this->portalLogin('wrong-'.$i)->assertSessionHasErrors('email');
        }

        $this->assertLockedOut($this->portalLogin('secret-password'));
        $this->assertLockedOut($this->portalLogin('secret-password', 'Buyer@Example.test'));
    }

    public function test_a_spent_budget_is_refused_without_checking_the_password(): void
    {
        $this->lockOut();

        $checks = 0;
        $inner = app('hash');
        $hasher = \Mockery::mock(Hasher::class);
        $hasher->shouldReceive('check')->andReturnUsing(function (...$args) use (&$checks, $inner) {
            $checks++;

            return $inner->check(...$args);
        });
        Hash::swap($hasher);
        Auth::forgetGuards();

        $this->assertLockedOut($this->portalLogin('secret-password'));
        $this->assertSame(0, $checks);
    }

    public function test_a_successful_sign_in_clears_the_count(): void
    {
        for ($i = 0; $i < AccountLoginLimiter::MAX_FAILURES - 1; $i++) {
            $this->portalLogin('wrong');
        }
        $this->portalLogin('secret-password')->assertSessionHasNoErrors();

        for ($i = 0; $i < AccountLoginLimiter::MAX_FAILURES - 1; $i++) {
            $this->portalLogin('wrong');
        }
        $this->portalLogin('secret-password')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->contact, 'customer');
    }

    public function test_the_lock_lifts_after_an_hour(): void
    {
        $this->lockOut();
        $this->travel(AccountLoginLimiter::DECAY_SECONDS + 1)->seconds();

        $this->portalLogin('secret-password')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->contact, 'customer');
    }

    public function test_a_staff_user_with_the_same_email_is_not_affected(): void
    {
        $staff = $this->makeStaff($this->org, 'buyer@example.test');
        $this->lockOut();

        Auth::guard('web')->logout();
        $this->fromNewAddress()->from('/login')
            ->post('/login', ['email' => 'buyer@example.test', 'password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($staff, 'web');
    }

    public function test_staff_failures_do_not_spend_the_contacts_budget(): void
    {
        $this->makeStaff($this->org, 'buyer@example.test');
        for ($i = 0; $i < AccountLoginLimiter::MAX_FAILURES; $i++) {
            Auth::guard('web')->logout();
            $this->fromNewAddress()->from('/login')->post('/login', ['email' => 'buyer@example.test', 'password' => 'wrong']);
        }

        $this->portalLogin('secret-password')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->contact, 'customer');
    }

    public function test_the_same_email_at_another_organization_is_not_affected(): void
    {
        $other = $this->makeOrganization('Other Co');
        $there = $this->makeContact($this->makeCustomer($other, 'Other Buyer'), 'buyer@example.test');
        $this->lockOut();

        $this->portalLogin('secret-password', org: $other)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($there, 'customer');
    }

    public function test_a_browser_that_signed_in_before_is_not_held_by_the_account_limit(): void
    {
        $device = $this->deviceCookieAfterSigningIn();
        $this->lockOut();

        $this->assertLockedOut($this->portalLogin('secret-password'));
        $this->portalLogin('secret-password', device: $device)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->contact, 'customer');
    }

    public function test_the_known_browser_still_needs_the_right_password(): void
    {
        $device = $this->deviceCookieAfterSigningIn();
        $this->lockOut();

        $this->portalLogin('wrong', device: $device)->assertSessionHasErrors('email');
        $this->assertSame(trans('auth.failed'), session('errors')->first('email'));
        $this->assertGuest('customer');
    }

    public function test_a_known_browser_mark_does_not_carry_to_other_accounts_or_a_new_password(): void
    {
        $device = $this->deviceCookieAfterSigningIn();

        // The same email at another organization is another account.
        $other = $this->makeOrganization('Other Co');
        $this->makeContact($this->makeCustomer($other, 'Other Buyer'), 'buyer@example.test');
        $this->lockOut(org: $other);
        $this->assertLockedOut($this->portalLogin('secret-password', org: $other, device: $device));

        // Another contact's token filed under this contact's account.
        $this->makeContact($this->contact->customer, 'colleague@example.test');
        [, $token] = explode(':', $this->deviceCookieAfterSigningIn('colleague@example.test'));
        $forged = app(PortalKnownDevice::class)->accountKey($this->org->id, 'buyer@example.test').':'.$token;
        $this->lockOut();
        $this->assertLockedOut($this->portalLogin('secret-password', device: $forged));

        // A changed password drops the mark.
        $this->contact->forceFill(['password' => Hash::make('secret-password')])->save();
        $this->assertLockedOut($this->portalLogin('secret-password', device: $device));
    }

    public function test_a_staff_known_browser_mark_does_not_exempt_the_portal(): void
    {
        $this->makeStaff($this->org, 'buyer@example.test');
        Auth::guard('web')->logout();
        $staffDevice = $this->fromNewAddress()->from('/login')
            ->post('/login', ['email' => 'buyer@example.test', 'password' => 'password'])
            ->getCookie(KnownSignInDevice::COOKIE)?->getValue();
        $this->assertNotNull($staffDevice);
        Auth::guard('web')->logout();
        app('cookie')->flushQueuedCookies();

        $this->lockOut();

        $response = $this->fromNewAddress()->withCookie(KnownSignInDevice::COOKIE, (string) $staffDevice)
            ->withCookie(PortalKnownDevice::COOKIE, (string) $staffDevice)
            ->post($this->portalUrl($this->org, 'login'), ['email' => 'buyer@example.test', 'password' => 'secret-password']);
        $this->assertLockedOut($response);
    }

    public function test_accepting_an_invitation_marks_the_browser_known(): void
    {
        Mail::fake();
        $staff = $this->makeStaff($this->org, 'admin@example.test');
        $this->actingAs($staff)
            ->post(route('customers.contacts.store', $this->contact->customer), ['name' => 'New Buyer', 'email' => 'new@example.test'])
            ->assertSessionHasNoErrors();
        Auth::guard('web')->logout();
        $invited = CustomerContact::where('email', 'new@example.test')->firstOrFail();
        $url = app(PortalInvitationService::class)->acceptUrl($invited);

        $response = $this->post($url, ['password' => 'a-new-long-passphrase', 'password_confirmation' => 'a-new-long-passphrase']);
        $device = $response->getCookie(PortalKnownDevice::COOKIE)?->getValue();
        $this->assertNotNull($device, 'Setting the password through the invitation marks the browser known.');
        Auth::guard('customer')->logout();
        app('cookie')->flushQueuedCookies();

        $this->lockOut('new@example.test');
        $this->portalLogin('a-new-long-passphrase', 'new@example.test', device: (string) $device)->assertSessionHasNoErrors();
    }

    public function test_completing_a_portal_password_reset_clears_the_limit(): void
    {
        Mail::fake();
        $this->lockOut();

        $this->post($this->portalUrl($this->org, 'reset-password'), [
            'token' => Password::broker('customer_contacts')->createToken($this->contact),
            'email' => 'buyer@example.test',
            'password' => 'a-new-long-passphrase',
            'password_confirmation' => 'a-new-long-passphrase',
        ])->assertSessionHasNoErrors();

        $this->portalLogin('a-new-long-passphrase')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->contact, 'customer');
    }

    public function test_staff_see_a_limited_contact_and_can_clear_the_limit(): void
    {
        $staff = $this->makeStaff($this->org, 'admin@example.test');
        $this->lockOut();

        $this->actingAs($staff)
            ->get(route('customers.show', $this->contact->customer))
            ->assertInertia(fn ($page) => $page
                ->where('contacts.0.email', 'buyer@example.test')
                ->where('contacts.0.sign_in_limited', true));

        $this->actingAs($staff)
            ->post(route('customers.contacts.unlock', [$this->contact->customer, $this->contact]))
            ->assertSessionHas('success');
        Auth::guard('web')->logout();

        $log = ActivityLog::where('action', SecurityEvent::PORTAL_SIGN_IN_UNLOCKED->value)->first();
        $this->assertNotNull($log);
        $this->assertSame($this->org->id, $log->organization_id);
        $this->assertSame($staff->id, $log->user_id);
        $this->assertSame($this->contact->id, $log->subject_id);

        $this->portalLogin('secret-password')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->contact, 'customer');

        $this->actingAs($staff)
            ->get(route('customers.show', $this->contact->customer))
            ->assertInertia(fn ($page) => $page->where('contacts.0.sign_in_limited', false));
    }

    public function test_only_staff_who_can_edit_customers_can_clear_the_limit(): void
    {
        $viewer = $this->makeStaffWithPermissions($this->org, 'viewer@example.test', ['view_customers']);
        $this->lockOut();

        $this->actingAs($viewer)
            ->post(route('customers.contacts.unlock', [$this->contact->customer, $this->contact]))
            ->assertForbidden();
        Auth::guard('web')->logout();

        $this->assertLockedOut($this->portalLogin('secret-password'));
        $this->assertSame(0, ActivityLog::where('action', SecurityEvent::PORTAL_SIGN_IN_UNLOCKED->value)->count());
    }

    public function test_staff_cannot_clear_the_limit_through_another_customer_or_organization(): void
    {
        $this->lockOut();

        $otherCustomer = $this->makeCustomer($this->org, 'Someone Else');
        $staff = $this->makeStaff($this->org, 'admin@example.test');
        $this->actingAs($staff)
            ->post(route('customers.contacts.unlock', [$otherCustomer, $this->contact]))
            ->assertNotFound();

        $otherOrg = $this->makeOrganization('Other Co');
        $outsider = $this->makeStaff($otherOrg, 'outsider@example.test');
        $this->actingAs($outsider)
            ->post(route('customers.contacts.unlock', [$this->contact->customer, $this->contact]))
            ->assertNotFound();
        Auth::guard('web')->logout();

        $this->assertLockedOut($this->portalLogin('secret-password'));
    }

    // ── Leaving a trace, and operator resets ─────────────────────────

    public function test_a_lockout_is_logged_once_per_window_and_refused_attempts_add_no_rows(): void
    {
        $this->lockOut();
        $this->assertSame(0, ActivityLog::where('action', SecurityEvent::PORTAL_LOCKOUT->value)->count());

        for ($i = 0; $i < 3; $i++) {
            $this->assertLockedOut($this->portalLogin('guess-'.$i));
        }

        $lockouts = ActivityLog::where('action', SecurityEvent::PORTAL_LOCKOUT->value)->get();
        $this->assertCount(1, $lockouts, 'One lockout row per account per window, whatever the address.');
        $this->assertSame($this->org->id, $lockouts[0]->organization_id);
        $this->assertSame(CustomerContact::class, $lockouts[0]->subject_type);
        $this->assertSame($this->contact->id, $lockouts[0]->subject_id);

        // Refused attempts write no row of their own, like staff sign-in: the
        // lockout row is the trace, so guessing cannot grow the log without limit.
        $this->assertSame(
            AccountLoginLimiter::MAX_FAILURES,
            ActivityLog::where('action', SecurityEvent::PORTAL_LOGIN_FAILED->value)->where('subject_id', $this->contact->id)->count(),
        );

        // A new window logs the lockout again.
        $this->travel(SecurityEventLogger::LOCKOUT_THROTTLE_SECONDS + 1)->seconds();
        $this->assertLockedOut($this->portalLogin('secret-password'));
        $this->assertSame(2, ActivityLog::where('action', SecurityEvent::PORTAL_LOCKOUT->value)->count());
    }

    public function test_a_lockout_for_an_email_that_is_no_contact_goes_to_the_application_log(): void
    {
        $this->lockOut('nobody@example.test');
        Log::spy();

        $this->assertLockedOut($this->portalLogin('guess', 'nobody@example.test'));
        $this->assertLockedOut($this->portalLogin('guess', 'nobody@example.test'));

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []) => $message === 'Customer portal sign-in lockout for unknown email'
                && ($context['event'] ?? null) === SecurityEvent::PORTAL_LOCKOUT->value)
            ->once();
        $this->assertSame(0, ActivityLog::where('action', SecurityEvent::PORTAL_LOCKOUT->value)->count());
    }

    public function test_clearing_a_contact_that_is_not_limited_writes_no_log_row(): void
    {
        $staff = $this->makeStaff($this->org, 'admin@example.test');

        $this->actingAs($staff)
            ->post(route('customers.contacts.unlock', [$this->contact->customer, $this->contact]))
            ->assertSessionHas('success');

        $this->assertSame(0, ActivityLog::where('action', SecurityEvent::PORTAL_SIGN_IN_UNLOCKED->value)->count());
    }

    public function test_an_operator_can_clear_a_portal_account_limit(): void
    {
        $this->makeStaff($this->org, 'buyer@example.test');
        $staffLimit = app(AccountLoginLimiter::class);
        for ($i = 0; $i < AccountLoginLimiter::MAX_FAILURES; $i++) {
            $staffLimit->countAttempt('buyer@example.test');
        }
        $this->lockOut();

        $this->artisan('inventoros:unlock-sign-in', ['email' => 'Buyer@Example.test', '--portal' => true, '--organization' => $this->org->slug])
            ->expectsOutputToContain('buyer@example.test')
            ->assertSuccessful();

        $this->portalLogin('secret-password')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->contact, 'customer');
        $this->assertTrue($staffLimit->isSpent('buyer@example.test'), 'The staff account with the same email is left alone.');

        // The organization can be given by id as well.
        Auth::guard('customer')->logout();
        $this->lockOut();
        $this->artisan('inventoros:unlock-sign-in', ['email' => 'buyer@example.test', '--portal' => true, '--organization' => (string) $this->org->id])
            ->assertSuccessful();
        $this->portalLogin('secret-password')->assertSessionHasNoErrors();
    }

    public function test_the_staff_form_of_the_command_leaves_portal_accounts_alone(): void
    {
        $this->lockOut();

        $this->artisan('inventoros:unlock-sign-in', ['email' => 'buyer@example.test'])->assertSuccessful();

        $this->assertLockedOut($this->portalLogin('secret-password'));
    }

    public function test_the_portal_form_of_the_command_needs_an_existing_organization(): void
    {
        $this->lockOut();

        $this->artisan('inventoros:unlock-sign-in', ['email' => 'buyer@example.test', '--portal' => true])
            ->expectsOutputToContain('--organization')
            ->assertFailed();
        $this->artisan('inventoros:unlock-sign-in', ['email' => 'buyer@example.test', '--portal' => true, '--organization' => 'no-such-org'])
            ->expectsOutputToContain('no-such-org')
            ->assertFailed();
        $this->artisan('inventoros:unlock-sign-in', ['email' => 'buyer@example.test', '--organization' => $this->org->slug])
            ->expectsOutputToContain('--portal')
            ->assertFailed();

        $this->assertLockedOut($this->portalLogin('secret-password'));
    }

    public function test_a_numeric_organization_that_is_also_another_organizations_slug_is_refused(): void
    {
        $other = $this->makeOrganization('Numbered Co');
        $other->forceFill(['slug' => (string) $this->org->id])->save();
        $this->lockOut();

        $this->artisan('inventoros:unlock-sign-in', ['email' => 'buyer@example.test', '--portal' => true, '--organization' => (string) $this->org->id])
            ->expectsOutputToContain('ambiguous')
            ->expectsOutputToContain('Acme Wholesale')
            ->expectsOutputToContain('Numbered Co')
            ->assertFailed();

        $this->assertLockedOut($this->portalLogin('secret-password'));

        // The slug alone still works.
        $this->artisan('inventoros:unlock-sign-in', ['email' => 'buyer@example.test', '--portal' => true, '--organization' => $this->org->slug])
            ->assertSuccessful();
        $this->portalLogin('secret-password')->assertSessionHasNoErrors();
    }

    public function test_an_all_digit_slug_with_no_such_id_resolves_by_slug(): void
    {
        $this->org->forceFill(['slug' => '987654'])->save();
        $this->lockOut();

        $this->artisan('inventoros:unlock-sign-in', ['email' => 'buyer@example.test', '--portal' => true, '--organization' => '987654'])
            ->expectsOutputToContain('Acme Wholesale')
            ->assertSuccessful();

        $this->portalLogin('secret-password')->assertSessionHasNoErrors();
    }
}
