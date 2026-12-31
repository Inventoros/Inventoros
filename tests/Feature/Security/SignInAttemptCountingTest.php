<?php

namespace Tests\Feature\Security;

use App\Domains\Organizations\Services\AccountLoginLimiter;
use App\Models\Auth\Organization;
use App\Models\System\SystemSetting;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A sign-in attempt is counted before its password is checked, so requests
 * sent in parallel cannot all pass the limit check before the first failure
 * is recorded, and a spent budget costs no password hashing.
 */
class SignInAttemptCountingTest extends TestCase
{
    use RefreshDatabase;

    private const ADDRESS = '203.0.113.9';

    private User $user;

    /** The recording hasher: see recordingHasher(). */
    private Hasher $hasher;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');
        $organization = Organization::create(['name' => 'Org', 'email' => 'org@example.com']);
        $this->user = User::create([
            'name' => 'Owner', 'email' => 'owner@example.com', 'password' => Hash::make('password'),
            'organization_id' => $organization->id, 'role' => 'admin',
        ]);

        $this->hasher = $this->recordingHasher(fn (): array => [
            'account' => RateLimiter::attempts($this->accountKey()),
            'address' => RateLimiter::attempts('login|'.sha1('owner@example.com').'|'.self::ADDRESS),
        ]);
        Hash::swap($this->hasher);
        Auth::forgetGuards();
    }

    /**
     * The real hasher, recording the limiter counts at the moment a password
     * is checked, and how many hashes are made.
     */
    private function recordingHasher(Closure $probe): Hasher
    {
        return new class(app('hash'), $probe) implements Hasher
        {
            /** @var list<array{account: int, address: int}> */
            public array $checked = [];

            public int $made = 0;

            public function __construct(private readonly object $inner, private readonly Closure $probe) {}

            public function info($hashedValue)
            {
                return $this->inner->info($hashedValue);
            }

            public function make(#[\SensitiveParameter] $value, array $options = [])
            {
                $this->made++;

                return $this->inner->make($value, $options);
            }

            public function check(#[\SensitiveParameter] $value, $hashedValue, array $options = [])
            {
                $this->checked[] = ($this->probe)();

                return $this->inner->check($value, $hashedValue, $options);
            }

            public function needsRehash($hashedValue, array $options = [])
            {
                return $this->inner->needsRehash($hashedValue, $options);
            }

            /** @param  array<mixed>  $arguments */
            public function __call(string $method, array $arguments): mixed
            {
                return $this->inner->{$method}(...$arguments);
            }
        };
    }

    private function accountKey(string $email = 'owner@example.com'): string
    {
        return 'login-account:'.sha1($email);
    }

    private function spendBudget(int $failures, string $email = 'owner@example.com'): void
    {
        for ($i = 0; $i < $failures; $i++) {
            RateLimiter::hit($this->accountKey($email), AccountLoginLimiter::DECAY_SECONDS);
        }
    }

    private function webLogin(string $password, string $email = 'owner@example.com'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => self::ADDRESS])->from('/login')
            ->post('/login', ['email' => $email, 'password' => $password]);
    }

    private function apiLogin(string $password, string $email = 'owner@example.com'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => self::ADDRESS])
            ->postJson('/api/v1/login', ['email' => $email, 'password' => $password]);
    }

    public function test_the_web_sign_in_counts_the_attempt_before_checking_the_password(): void
    {
        $this->webLogin('wrong')->assertSessionHasErrors('email');

        $this->assertSame([['account' => 1, 'address' => 1]], $this->hasher->checked);
        $this->assertSame(1, RateLimiter::attempts($this->accountKey()));
    }

    public function test_the_api_sign_in_counts_the_attempt_before_checking_the_password(): void
    {
        $this->apiLogin('wrong')->assertStatus(422);

        $this->assertCount(1, $this->hasher->checked);
        $this->assertSame(1, $this->hasher->checked[0]['account']);
        $this->assertSame(1, RateLimiter::attempts($this->accountKey()));
    }

    public function test_a_spent_budget_refuses_the_web_sign_in_without_checking_the_password(): void
    {
        $this->spendBudget(AccountLoginLimiter::MAX_FAILURES);

        $this->webLogin('password')->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertSame([], $this->hasher->checked);
        $this->assertSame(0, $this->hasher->made);
    }

    public function test_a_spent_budget_refuses_the_api_sign_in_without_hashing(): void
    {
        $this->spendBudget(AccountLoginLimiter::MAX_FAILURES);
        $this->spendBudget(AccountLoginLimiter::MAX_FAILURES, 'nobody@example.com');

        $this->apiLogin('password')->assertStatus(429)->assertJsonMissingPath('token');
        $this->apiLogin('password', 'nobody@example.com')->assertStatus(429);

        $this->assertSame([], $this->hasher->checked);
        $this->assertSame(0, $this->hasher->made, 'No dummy hash for an unknown email either.');
        $this->assertSame(0, $this->user->tokens()->count());
    }

    public function test_the_right_password_on_the_last_attempt_within_the_budget_signs_in_on_the_web(): void
    {
        $this->spendBudget(AccountLoginLimiter::MAX_FAILURES - 1);

        $this->webLogin('password')->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($this->user);
        $this->assertSame(0, RateLimiter::attempts($this->accountKey()), 'A successful sign-in clears the count.');
        $this->assertSame(0, RateLimiter::attempts('login|'.sha1('owner@example.com').'|'.self::ADDRESS));
    }

    public function test_the_right_password_on_the_last_attempt_within_the_budget_signs_in_through_the_api(): void
    {
        $this->spendBudget(AccountLoginLimiter::MAX_FAILURES - 1);

        $this->apiLogin('password')->assertOk()->assertJsonPath('token_type', 'Bearer');

        $this->assertSame(0, RateLimiter::attempts($this->accountKey()), 'A successful sign-in clears the count.');
    }

    public function test_a_locked_account_shows_its_own_wait_when_the_address_limit_also_refuses(): void
    {
        $this->spendBudget(AccountLoginLimiter::MAX_FAILURES);

        for ($i = 0; $i < 6; $i++) {
            $this->webLogin('password')
                ->assertSessionHasErrors(['email' => AccountLoginLimiter::lockoutMessage(AccountLoginLimiter::DECAY_SECONDS)]);
        }

        $this->assertGuest();
    }

    public function test_the_per_address_limit_also_refuses_without_checking_the_password(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->webLogin('wrong-'.$i)->assertSessionHasErrors('email');
        }
        $this->assertSame([1, 2, 3, 4, 5], array_column($this->hasher->checked, 'address'));

        $this->webLogin('password')->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertCount(5, $this->hasher->checked);
    }
}
