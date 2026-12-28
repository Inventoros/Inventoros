<?php

namespace Tests\Feature\Security;

use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Services\PasswordReconfirmation;
use App\Models\ActivityLog;
use App\Models\Auth\Organization;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Asking for the current password again (confirm-password, changing the
 * password or sign-in email, minting an API token, enabling or disabling
 * two-factor, deleting the account) is step-up authentication, so guessing
 * it from a borrowed session is limited per account and recorded.
 */
class PasswordReconfirmationThrottleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        $organization = Organization::create(['name' => 'Org', 'email' => 'org@example.com']);
        $this->user = User::create([
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'password' => Hash::make('password'),
            'organization_id' => $organization->id,
            'role' => 'admin',
        ]);
        $this->user->forceFill(['email_verified_at' => now()])->save();
    }

    /**
     * Each endpoint: [method, route name, the field holding the password, other input].
     *
     * @return array<string, array{string, string, string, array<string, mixed>}>
     */
    public static function endpoints(): array
    {
        return [
            'confirm password' => ['post', 'password.confirm', 'password', []],
            'change password in account settings' => ['patch', 'settings.account.update.password', 'current_password', [
                'password' => 'a-new-long-passphrase', 'password_confirmation' => 'a-new-long-passphrase',
            ]],
            'create an API token' => ['post', 'settings.api-tokens.store', 'current_password', [
                'name' => 'Reader', 'abilities' => ['view_orders'],
            ]],
            'disable two-factor' => ['post', 'two-factor.disable', 'password', []],
            'change password on the profile page' => ['put', 'password.update', 'current_password', [
                'password' => 'a-new-long-passphrase', 'password_confirmation' => 'a-new-long-passphrase',
            ]],
            'change email in account settings' => ['patch', 'settings.account.update.profile', 'current_password', [
                'name' => 'Owner', 'email' => 'new@example.com',
            ]],
            'change email on the profile page' => ['patch', 'profile.update', 'current_password', [
                'name' => 'Owner', 'email' => 'new@example.com',
            ]],
            'delete the account' => ['delete', 'profile.destroy', 'password', []],
        ];
    }

    private function send(string $method, string $route, string $field, array $input, string $password): TestResponse
    {
        return $this->actingAs($this->user)
            ->from('/settings/account')
            ->{$method}(route($route), array_merge($input, [$field => $password]));
    }

    #[DataProvider('endpoints')]
    public function test_the_sixth_check_is_refused_even_with_the_right_password(string $method, string $route, string $field, array $input): void
    {
        for ($i = 0; $i < PasswordReconfirmation::MAX_FAILURES; $i++) {
            $this->send($method, $route, $field, $input, 'wrong-guess-'.$i)->assertSessionHasErrors($field);
        }

        $response = $this->send($method, $route, $field, $input, 'password');

        $response->assertSessionHasErrors($field);
        $this->assertStringContainsString('Too many attempts', session('errors')->first($field));
        $this->assertNotNull($this->user->fresh(), 'The account must not be deleted while locked.');
        $this->assertSame('owner@example.com', $this->user->fresh()->email);
        $this->assertTrue(Hash::check('password', $this->user->fresh()->password));
        $this->assertSame(0, $this->user->tokens()->count());
    }

    #[DataProvider('endpoints')]
    public function test_every_wrong_password_is_recorded_without_the_guess(string $method, string $route, string $field, array $input): void
    {
        $this->send($method, $route, $field, $input, 'wrong-guess');

        $row = ActivityLog::where('action', SecurityEvent::PASSWORD_CHECK_FAILED->value)->sole();

        $this->assertSame('security', $row->category);
        $this->assertSame($this->user->id, $row->subject_id);
        $this->assertSame($this->user->id, $row->user_id);
        $this->assertSame($this->user->organization_id, $row->organization_id);
        $this->assertSame(route($route, absolute: false), $row->properties['path'] ?? null);
        $this->assertSame(strtoupper($method), $row->properties['method'] ?? null);
        $this->assertStringNotContainsString('wrong-guess', json_encode($row->toArray()));
    }

    public function test_enabling_two_factor_counts_against_the_same_limit(): void
    {
        $google2fa = new Google2FA;
        $secret = $google2fa->generateSecretKey();

        for ($i = 0; $i < PasswordReconfirmation::MAX_FAILURES; $i++) {
            $this->send('post', 'password.confirm', 'password', [], 'wrong-guess');
        }

        $this->actingAs($this->user)->withSession(['two_factor_secret' => $secret])->from('/settings/account')
            ->post(route('two-factor.enable'), ['code' => $google2fa->getCurrentOtp($secret), 'current_password' => 'password'])
            ->assertSessionHasErrors('current_password');

        $this->assertFalse((bool) $this->user->fresh()->two_factor_enabled);
    }

    public function test_the_limit_is_shared_by_every_endpoint(): void
    {
        foreach (array_slice(self::endpoints(), 0, PasswordReconfirmation::MAX_FAILURES) as [$method, $route, $field, $input]) {
            $this->send($method, $route, $field, $input, 'wrong-guess')->assertSessionHasErrors($field);
        }

        $this->send('post', 'password.confirm', 'password', [], 'password')->assertSessionHasErrors('password');
        $this->assertSame(PasswordReconfirmation::MAX_FAILURES, ActivityLog::where('action', SecurityEvent::PASSWORD_CHECK_FAILED->value)->count());
    }

    public function test_a_right_password_clears_the_count(): void
    {
        for ($i = 0; $i < PasswordReconfirmation::MAX_FAILURES - 1; $i++) {
            $this->send('post', 'password.confirm', 'password', [], 'wrong-guess')->assertSessionHasErrors('password');
        }

        $this->send('post', 'password.confirm', 'password', [], 'password')->assertSessionHasNoErrors();

        for ($i = 0; $i < PasswordReconfirmation::MAX_FAILURES - 1; $i++) {
            $this->send('post', 'password.confirm', 'password', [], 'wrong-guess')->assertSessionHasErrors('password');
        }

        $this->send('post', 'password.confirm', 'password', [], 'password')->assertSessionHasNoErrors();
    }

    public function test_the_lock_lifts_after_fifteen_minutes(): void
    {
        for ($i = 0; $i < PasswordReconfirmation::MAX_FAILURES; $i++) {
            $this->send('post', 'password.confirm', 'password', [], 'wrong-guess');
        }

        $this->travel(PasswordReconfirmation::DECAY_SECONDS + 1)->seconds();

        $this->send('post', 'password.confirm', 'password', [], 'password')->assertSessionHasNoErrors();
    }

    public function test_the_limit_is_per_account(): void
    {
        $other = User::create([
            'name' => 'Other', 'email' => 'other@example.com', 'password' => Hash::make('password'),
            'organization_id' => $this->user->organization_id, 'role' => 'admin',
        ]);

        for ($i = 0; $i < PasswordReconfirmation::MAX_FAILURES; $i++) {
            $this->send('post', 'password.confirm', 'password', [], 'wrong-guess');
        }

        $this->actingAs($other)->from('/settings/account')
            ->post(route('password.confirm'), ['password' => 'password'])
            ->assertSessionHasNoErrors();
    }

    public function test_a_locked_password_check_never_blocks_signing_in(): void
    {
        for ($i = 0; $i < PasswordReconfirmation::MAX_FAILURES; $i++) {
            $this->send('post', 'password.confirm', 'password', [], 'wrong-guess');
        }

        auth()->logout();

        $this->post('/login', ['email' => 'owner@example.com', 'password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_an_administrator_can_still_set_another_users_password_while_locked(): void
    {
        $member = User::create([
            'name' => 'Member', 'email' => 'member@example.com', 'password' => Hash::make('password'),
            'organization_id' => $this->user->organization_id, 'role' => 'member',
        ]);

        for ($i = 0; $i < PasswordReconfirmation::MAX_FAILURES; $i++) {
            $this->send('post', 'password.confirm', 'password', [], 'wrong-guess');
        }

        $this->actingAs($this->user)
            ->put(route('users.update', $member), [
                'name' => 'Member', 'email' => 'member@example.com', 'role' => 'member',
                'password' => 'a-new-long-passphrase', 'password_confirmation' => 'a-new-long-passphrase',
            ])
            ->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('a-new-long-passphrase', $member->fresh()->password));
    }
}
