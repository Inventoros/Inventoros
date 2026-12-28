<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\Install\InstallerController;
use App\Models\Auth\Organization;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\UnlocksInstaller;
use Tests\TestCase;

/**
 * New passwords are at least 12 characters and, unless turned off, are not
 * in a known breach. Passwords already stored are not checked again.
 */
class PasswordPolicyTest extends TestCase
{
    use RefreshDatabase;
    use UnlocksInstaller;

    private const BREACHED = 'a-breached-passphrase';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['auth.password_check_breached' => false]);
    }

    private function install(): void
    {
        SystemSetting::set('installed', true, 'boolean');

        $organization = Organization::create(['name' => 'Org', 'email' => 'org@example.com']);
        $this->user = User::create([
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'password' => Hash::make('password'),
            'organization_id' => $organization->id,
            'role' => 'admin',
        ]);
    }

    /** A breach database that lists only BREACHED. */
    private function fakeBreachDatabase(): void
    {
        $hash = strtoupper(sha1(self::BREACHED));

        Http::fake([
            'api.pwnedpasswords.com/range/'.substr($hash, 0, 5) => Http::response(substr($hash, 5).":4096\r\n0000000000000000000000000000000000A:0"),
            'api.pwnedpasswords.com/*' => Http::response('0000000000000000000000000000000000A:1'),
        ]);
    }

    private function changePassword(string $password): TestResponse
    {
        return $this->actingAs($this->user)->from('/settings/account')
            ->patch(route('settings.account.update.password'), [
                'current_password' => 'password',
                'password' => $password,
                'password_confirmation' => $password,
            ]);
    }

    private function resetPassword(string $password): TestResponse
    {
        return $this->from('/reset-password')->post('/reset-password', [
            'token' => Password::createToken($this->user),
            'email' => $this->user->email,
            'password' => $password,
            'password_confirmation' => $password,
        ]);
    }

    private function createInstallerAdmin(string $password): TestResponse
    {
        // A completed installation rewrites .env; keep it away from the real one.
        $envFile = storage_path('framework/testing/password-policy-installer.env');
        File::ensureDirectoryExists(dirname($envFile));
        file_put_contents($envFile, "APP_ENV=local\n");
        $this->beforeApplicationDestroyed(fn () => File::delete($envFile));
        $this->app->bind(InstallerController::class, fn () => new class($envFile) extends InstallerController
        {
            public function __construct(private string $testEnvFile) {}

            protected function envFilePath(): string
            {
                return $this->testEnvFile;
            }
        });

        $this->unlockInstaller();

        return $this->postJson('/install/admin', [
            'organization_name' => 'Acme',
            'admin_name' => 'Ada',
            'admin_email' => 'ada@example.com',
            'admin_password' => $password,
            'admin_password_confirmation' => $password,
        ]);
    }

    // ── Length ───────────────────────────────────────────────────────

    public function test_account_settings_refuse_a_short_password(): void
    {
        $this->install();

        $this->changePassword('password1')->assertSessionHasErrors('password');
        $this->changePassword('abcdefghijk')->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('password', $this->user->fresh()->password));
    }

    public function test_account_settings_accept_twelve_characters(): void
    {
        $this->install();

        $this->changePassword('abcdefghijkl')->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('abcdefghijkl', $this->user->fresh()->password));
    }

    public function test_password_reset_refuses_a_short_password(): void
    {
        $this->install();

        $this->resetPassword('password1')->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('password', $this->user->fresh()->password));
    }

    public function test_the_installer_refuses_a_short_administrator_password(): void
    {
        $this->createInstallerAdmin('password1')
            ->assertStatus(422)
            ->assertJsonValidationErrors('admin_password');

        $this->assertDatabaseMissing('users', ['email' => 'ada@example.com']);
    }

    public function test_an_existing_short_password_still_signs_in(): void
    {
        $this->install();

        $this->post('/login', ['email' => 'owner@example.com', 'password' => 'password'])->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($this->user);
    }

    // ── Breached passwords ───────────────────────────────────────────

    public function test_a_breached_password_is_refused_when_the_check_is_on(): void
    {
        $this->install();
        config(['auth.password_check_breached' => true]);
        $this->fakeBreachDatabase();

        $this->resetPassword(self::BREACHED)->assertSessionHasErrors('password');
        $this->changePassword(self::BREACHED)->assertSessionHasErrors('password');
        $this->changePassword('a-passphrase-nobody-has-used')->assertSessionHasNoErrors();

        // Only the first five characters of the hash leave the server.
        Http::assertSent(fn (Request $request) => preg_match('#^https://api\.pwnedpasswords\.com/range/[0-9A-F]{5}$#', $request->url()) === 1);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), self::BREACHED)
            || str_contains($request->url(), strtoupper(sha1(self::BREACHED))));
    }

    public function test_the_installer_refuses_a_breached_administrator_password(): void
    {
        config(['auth.password_check_breached' => true]);
        $this->fakeBreachDatabase();

        $this->createInstallerAdmin(self::BREACHED)
            ->assertStatus(422)
            ->assertJsonValidationErrors('admin_password');
    }

    public function test_the_breach_check_is_on_by_default(): void
    {
        // The test suite turns it off (phpunit.xml) so no test reaches the network.
        $this->assertStringContainsString(
            "'password_check_breached' => (bool) env('PASSWORD_CHECK_BREACHED', true)",
            (string) file_get_contents(config_path('auth.php')),
        );
        $this->assertStringContainsString('PASSWORD_CHECK_BREACHED=true', (string) file_get_contents(base_path('.env.example')));
    }

    public function test_an_offline_server_still_accepts_new_passwords(): void
    {
        $this->install();
        config(['auth.password_check_breached' => true]);
        Http::fake(['api.pwnedpasswords.com/*' => Http::failedConnection('Could not resolve host: api.pwnedpasswords.com for https://api.pwnedpasswords.com/range/'.$this->hashPrefix())]);
        Exceptions::fake();
        Log::spy();

        $this->changePassword(self::BREACHED)->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check(self::BREACHED, $this->user->fresh()->password));

        // One warning line, no reported exception or stack trace, and no part of the hash.
        Exceptions::assertNothingReported();
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context = []) => str_contains($message, 'Breached-password lookup failed')
            && ! str_contains(json_encode($context), $this->hashPrefix()));
    }

    public function test_a_failing_breach_service_still_accepts_new_passwords(): void
    {
        $this->install();
        config(['auth.password_check_breached' => true]);
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('Service unavailable', 503)]);
        Log::spy();

        $this->resetPassword(self::BREACHED)->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check(self::BREACHED, $this->user->fresh()->password));

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context = []) => str_contains($message, 'Breached-password lookup failed')
            && ($context['status'] ?? null) === 503);
    }

    private function hashPrefix(): string
    {
        return substr(strtoupper(sha1(self::BREACHED)), 0, 5);
    }

    public function test_a_slow_breach_service_cannot_hold_a_request_for_long(): void
    {
        $verifier = app(UncompromisedVerifier::class);

        $this->assertLessThanOrEqual(5, (fn () => $this->timeout)->call($verifier));
    }

    public function test_nothing_is_sent_when_the_check_is_off(): void
    {
        $this->install();
        Http::fake();

        $this->changePassword(self::BREACHED)->assertSessionHasNoErrors();

        Http::assertNothingSent();
    }
}
