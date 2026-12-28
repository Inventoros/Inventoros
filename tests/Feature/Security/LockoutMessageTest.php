<?php

namespace Tests\Feature\Security;

use App\Domains\Organizations\Services\AccountLoginLimiter;
use App\Domains\Organizations\Services\PasswordReconfirmation;
use App\Domains\Organizations\Services\TwoFactorVerifier;
use App\Models\Auth\Organization;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Lockout messages give whole minutes, rounded up, in the right plural form
 * for the language, never seconds.
 */
class LockoutMessageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');
        $organization = Organization::create(['name' => 'Org', 'email' => 'org@example.com']);
        $this->user = User::create([
            'name' => 'Owner', 'email' => 'owner@example.com', 'password' => Hash::make('password'),
            'organization_id' => $organization->id, 'role' => 'admin',
        ]);
    }

    public function test_the_step_up_lock_says_one_minute_in_its_last_minute(): void
    {
        for ($i = 0; $i < PasswordReconfirmation::MAX_FAILURES; $i++) {
            $this->actingAs($this->user)->from('/settings/account')->post('/confirm-password', ['password' => 'wrong']);
        }

        $this->travel(PasswordReconfirmation::DECAY_SECONDS - 30)->seconds();

        $this->actingAs($this->user)->from('/settings/account')->post('/confirm-password', ['password' => 'password'])
            ->assertSessionHasErrors(['password' => 'Too many attempts. Try again in 1 minute.']);
    }

    public function test_the_step_up_lock_rounds_up_to_whole_minutes(): void
    {
        for ($i = 0; $i < PasswordReconfirmation::MAX_FAILURES; $i++) {
            $this->actingAs($this->user)->from('/settings/account')->post('/confirm-password', ['password' => 'wrong']);
        }

        $this->actingAs($this->user)->from('/settings/account')->post('/confirm-password', ['password' => 'password'])
            ->assertSessionHasErrors(['password' => 'Too many attempts. Try again in 15 minutes.']);
    }

    public function test_the_account_sign_in_lock_is_in_minutes(): void
    {
        for ($i = 0; $i < AccountLoginLimiter::MAX_FAILURES; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.($i + 1)])
                ->postJson('/api/v1/login', ['email' => 'owner@example.com', 'password' => 'wrong']);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->from('/login')
            ->post('/login', ['email' => 'owner@example.com', 'password' => 'password'])
            ->assertSessionHasErrors(['email' => 'Too many sign-in attempts. Try again in 60 minutes.']);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])
            ->postJson('/api/v1/login', ['email' => 'owner@example.com', 'password' => 'password'])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many sign-in attempts. Try again in 60 minutes.');
    }

    public function test_the_two_factor_lockout_is_in_minutes(): void
    {
        $this->user->forceFill([
            'two_factor_enabled' => true,
            'two_factor_secret' => encrypt((new Google2FA)->generateSecretKey()),
        ])->save();
        $verifier = app(TwoFactorVerifier::class);
        for ($i = 0; $i < TwoFactorVerifier::MAX_FAILURES; $i++) {
            $verifier->recordFailure($this->user);
        }

        $this->actingAs($this->user)->from('/two-factor-challenge')
            ->post('/two-factor-challenge', ['code' => '000000'])
            ->assertSessionHasErrors(['code' => 'Too many sign-in attempts. Try again in 15 minutes.']);

        $this->travel(TwoFactorVerifier::DECAY_SECONDS - 30)->seconds();
        $this->assertSame('Too many sign-in attempts. Try again in 1 minute.', $verifier->lockoutMessage($this->user));
    }

    public function test_the_per_address_sign_in_lock_is_in_minutes(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9']);

        for ($i = 0; $i < 5; $i++) {
            $this->from('/login')->post('/login', ['email' => 'owner@example.com', 'password' => 'wrong']);
        }

        $this->from('/login')->post('/login', ['email' => 'owner@example.com', 'password' => 'password'])
            ->assertSessionHasErrors(['email' => 'Too many sign-in attempts. Try again in 1 minute.']);
    }

    /**
     * @return array<string, array{string, int, string}>
     */
    public static function pluralForms(): array
    {
        return [
            'German 1' => ['de', 1, '1 Minute '],
            'German 5' => ['de', 5, '5 Minuten '],
            'Russian 1' => ['ru', 1, '1 минуту'],
            'Russian 3' => ['ru', 3, '3 минуты'],
            'Russian 15' => ['ru', 15, '15 минут'],
            'Russian 21' => ['ru', 21, '21 минуту'],
            'Polish 1' => ['pl', 1, '1 minutę'],
            'Polish 3' => ['pl', 3, '3 minuty'],
            'Polish 15' => ['pl', 15, '15 minut'],
            'Portuguese 1' => ['pt-BR', 1, '1 minuto.'],
            'Portuguese 15' => ['pt-BR', 15, '15 minutos'],
            'Arabic 1' => ['ar', 1, 'دقيقة واحدة'],
            'Arabic 2' => ['ar', 2, 'دقيقتين'],
            'Arabic 5' => ['ar', 5, '5 دقائق'],
            'Arabic 15' => ['ar', 15, '15 دقيقة'],
            'French 1' => ['fr', 1, '1 minute.'],
            'French 15' => ['fr', 15, '15 minutes'],
        ];
    }

    #[DataProvider('pluralForms')]
    public function test_each_language_uses_its_plural_forms(string $locale, int $minutes, string $expected): void
    {
        app()->setLocale($locale);

        foreach ([PasswordReconfirmation::lockoutText($minutes), AccountLoginLimiter::lockoutText($minutes)] as $message) {
            $this->assertStringContainsString($expected, $message);
        }
    }

    public function test_every_language_has_both_messages_for_any_number_of_minutes(): void
    {
        foreach (['ar', 'de', 'en', 'es', 'fr', 'it', 'ja', 'ko', 'nl', 'pl', 'pt-BR', 'ru', 'tr', 'zh-CN'] as $locale) {
            app()->setLocale($locale);

            foreach ([1, 2, 3, 5, 11, 15, 21, 60] as $minutes) {
                foreach ([PasswordReconfirmation::lockoutText($minutes), AccountLoginLimiter::lockoutText($minutes)] as $message) {
                    if (! ($locale === 'ar' && $minutes <= 2)) {
                        // Arabic writes one and two minutes as words.
                        $this->assertStringContainsString((string) $minutes, $message, "{$locale} {$minutes}");
                    }
                    $this->assertStringNotContainsString(':minutes', $message, "{$locale} {$minutes}");
                    $this->assertStringNotContainsString('|', $message, "{$locale} {$minutes}");
                    $this->assertStringNotContainsString('Too many', $locale === 'en' ? '' : $message, "{$locale} {$minutes} is untranslated");
                }
            }
        }
    }
}
