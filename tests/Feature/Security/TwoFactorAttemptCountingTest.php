<?php

namespace Tests\Feature\Security;

use App\Domains\Organizations\Services\TwoFactorVerifier;
use App\Models\Auth\Organization;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * A second-factor attempt is counted before the code is checked, so codes
 * sent in parallel cannot all pass the limit check before the first failure
 * is recorded. A replayed code still costs nothing, and a valid recovery
 * code still works while the account is locked.
 */
class TwoFactorAttemptCountingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $secret;

    private Google2FA $google2fa;

    private int $ip = 0;

    /** @var list<int> the failure count each time a code check opened its transaction */
    private array $countsAtCheck = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        SystemSetting::set('installed', true, 'boolean');
        $this->google2fa = new Google2FA;
        $this->secret = $this->google2fa->generateSecretKey();

        $organization = Organization::create(['name' => 'Org', 'email' => 'org@example.com']);
        $this->user = User::create([
            'name' => 'Owner', 'email' => 'owner@example.com', 'password' => Hash::make('password123'),
            'organization_id' => $organization->id, 'role' => 'admin',
        ]);
        $this->user->forceFill([
            'two_factor_enabled' => true,
            'two_factor_secret' => encrypt($this->secret),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-aaaa-1111', 'recovery-bbbb-2222'])),
        ])->save();

        // Both the TOTP check and the recovery-code lookup run in a
        // transaction that locks the user row: record the count at that point.
        Event::listen(TransactionBeginning::class, function (): void {
            $this->countsAtCheck[] = (int) RateLimiter::attempts($this->key());
        });
    }

    private function key(): string
    {
        return 'two-factor-failures:'.$this->user->getKey();
    }

    private function spend(int $failures): void
    {
        for ($i = 0; $i < $failures; $i++) {
            RateLimiter::hit($this->key(), TwoFactorVerifier::DECAY_SECONDS);
        }
    }

    private function apiLogin(array $payload): TestResponse
    {
        $this->ip++;

        return $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$this->ip])
            ->postJson('/api/v1/login', array_merge(['email' => 'owner@example.com', 'password' => 'password123'], $payload));
    }

    private function webChallenge(array $payload): TestResponse
    {
        return $this->actingAs($this->user)->from(route('two-factor.challenge'))
            ->post(route('two-factor.challenge.verify'), $payload);
    }

    private function codeAt(int $offset): string
    {
        return $this->google2fa->oathTotp($this->secret, $this->google2fa->getTimestamp() + $offset);
    }

    private function wrongCode(): string
    {
        $valid = [$this->codeAt(-1), $this->codeAt(0), $this->codeAt(1)];
        foreach (['000000', '111111', '222222', '333333'] as $candidate) {
            if (! in_array($candidate, $valid, true)) {
                return $candidate;
            }
        }

        return '444444';
    }

    public function test_the_api_counts_a_totp_attempt_before_checking_the_code(): void
    {
        $this->apiLogin(['code' => $this->wrongCode()])->assertStatus(422);

        $this->assertSame(1, $this->countsAtCheck[0] ?? null);
        $this->assertSame(1, (int) RateLimiter::attempts($this->key()));
    }

    public function test_the_web_challenge_counts_a_totp_attempt_before_checking_the_code(): void
    {
        $this->webChallenge(['code' => $this->wrongCode()])->assertSessionHasErrors('code');

        $this->assertSame(1, $this->countsAtCheck[0] ?? null);
        $this->assertSame(1, (int) RateLimiter::attempts($this->key()));
    }

    public function test_the_api_counts_a_recovery_code_attempt_before_looking_it_up(): void
    {
        $this->apiLogin(['recovery_code' => 'wrong'])->assertStatus(422);

        $this->assertSame(1, $this->countsAtCheck[0] ?? null);
        $this->assertSame(1, (int) RateLimiter::attempts($this->key()));
    }

    public function test_the_web_challenge_counts_a_recovery_code_attempt_before_looking_it_up(): void
    {
        $this->webChallenge(['recovery_code' => 'wrong'])->assertSessionHasErrors('code');

        $this->assertSame(1, $this->countsAtCheck[0] ?? null);
        $this->assertSame(1, (int) RateLimiter::attempts($this->key()));
    }

    public function test_a_spent_budget_refuses_the_right_code_without_checking_it(): void
    {
        $this->spend(TwoFactorVerifier::MAX_FAILURES);

        $this->apiLogin(['code' => $this->codeAt(0)])->assertStatus(429)->assertHeader('Retry-After');
        $this->webChallenge(['code' => $this->codeAt(0)])->assertSessionHasErrors('code');

        $this->assertSame([], $this->countsAtCheck);
        $this->assertNull($this->user->fresh()->two_factor_last_used_timestep);
    }

    public function test_the_right_code_on_the_last_attempt_within_the_budget_signs_in(): void
    {
        $this->spend(TwoFactorVerifier::MAX_FAILURES - 1);

        $this->apiLogin(['code' => $this->codeAt(0)])->assertOk()->assertJsonStructure(['token']);

        $this->assertSame(0, (int) RateLimiter::attempts($this->key()));
    }

    public function test_a_valid_recovery_code_still_works_while_locked(): void
    {
        $this->spend(TwoFactorVerifier::MAX_FAILURES);

        $this->apiLogin(['recovery_code' => 'recovery-aaaa-1111'])->assertOk()->assertJsonStructure(['token']);
        $this->assertSame(0, (int) RateLimiter::attempts($this->key()));

        $this->spend(TwoFactorVerifier::MAX_FAILURES);
        $this->webChallenge(['recovery_code' => 'recovery-bbbb-2222'])->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));
        $this->assertSame(0, (int) RateLimiter::attempts($this->key()));
    }

    public function test_a_replayed_code_costs_no_budget_on_the_api_or_the_web(): void
    {
        $code = $this->codeAt(0);
        $this->apiLogin(['code' => $code])->assertOk();
        $this->spend(2);

        $this->apiLogin(['code' => $code])->assertStatus(422)->assertJsonValidationErrors(['code']);
        $this->assertSame(2, (int) RateLimiter::attempts($this->key()));

        $this->app['auth']->forgetGuards();
        $this->webChallenge(['code' => $code])
            ->assertSessionHasErrors(['code' => __(TwoFactorVerifier::REPLAY_MESSAGE)]);
        $this->assertSame(2, (int) RateLimiter::attempts($this->key()));
    }
}
