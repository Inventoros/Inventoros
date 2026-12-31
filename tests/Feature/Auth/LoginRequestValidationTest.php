<?php

namespace Tests\Feature\Auth;

use App\Http\Requests\Auth\LoginRequest;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginRequestValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        SystemSetting::set('installed', true, 'boolean');
    }

    public function test_login_requires_email(): void
    {
        $response = $this->post('/login', [
            'password' => 'password',
        ]);

        $response->assertSessionHasErrors(['email']);
    }

    public function test_login_requires_password(): void
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
        ]);

        $response->assertSessionHasErrors(['password']);
    }

    public function test_login_requires_valid_email_format(): void
    {
        $response = $this->post('/login', [
            'email' => 'not-an-email',
            'password' => 'password',
        ]);

        $response->assertSessionHasErrors(['email']);
    }

    public function test_login_requires_email_to_be_string(): void
    {
        $response = $this->post('/login', [
            'email' => ['array', 'value'],
            'password' => 'password',
        ]);

        $response->assertSessionHasErrors(['email']);
    }

    public function test_a_long_email_never_makes_a_rate_limiter_key_too_long_for_the_cache_table(): void
    {
        // The database cache stores keys in a varchar(255) column. A key
        // built from the raw address made MySQL and PostgreSQL refuse a
        // 300-character one, and the sign-in page answered with a 500.
        $request = LoginRequest::create('/login', 'POST', [
            'email' => str_repeat('a', 300).'@example.com',
            'password' => 'password',
        ]);

        $this->assertLessThanOrEqual(100, strlen($request->throttleKey()));
    }

    public function test_the_address_limit_still_ignores_capitals(): void
    {
        $lower = LoginRequest::create('/login', 'POST', ['email' => 'pat@example.com']);
        $upper = LoginRequest::create('/login', 'POST', ['email' => 'PAT@Example.com']);

        $this->assertSame($lower->throttleKey(), $upper->throttleKey());
    }
}
