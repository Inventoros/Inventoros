<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\Auth\Organization;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Sessions hold the two-factor secret and recovery codes during setup and
 * newly created API tokens and webhook secrets until they are shown, so the
 * payload is encrypted unless an install turns that off.
 */
class SessionEncryptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_sessions_are_encrypted_when_session_encrypt_is_not_set(): void
    {
        $saved = [getenv('SESSION_ENCRYPT'), $_ENV['SESSION_ENCRYPT'] ?? null, $_SERVER['SESSION_ENCRYPT'] ?? null];
        putenv('SESSION_ENCRYPT');
        unset($_ENV['SESSION_ENCRYPT'], $_SERVER['SESSION_ENCRYPT']);

        try {
            $config = require config_path('session.php');
        } finally {
            if ($saved[0] !== false) {
                putenv('SESSION_ENCRYPT='.$saved[0]);
            }
            if ($saved[1] !== null) {
                $_ENV['SESSION_ENCRYPT'] = $saved[1];
            }
            if ($saved[2] !== null) {
                $_SERVER['SESSION_ENCRYPT'] = $saved[2];
            }
        }

        $this->assertTrue($config['encrypt']);
    }

    public function test_an_install_can_still_turn_session_encryption_off(): void
    {
        $saved = getenv('SESSION_ENCRYPT');
        putenv('SESSION_ENCRYPT=false');

        try {
            $config = require config_path('session.php');
        } finally {
            putenv($saved === false ? 'SESSION_ENCRYPT' : 'SESSION_ENCRYPT='.$saved);
        }

        $this->assertFalse($config['encrypt']);
    }

    public function test_the_two_factor_secret_is_not_stored_in_clear_in_the_sessions_table(): void
    {
        config(['session.driver' => 'database']);
        $this->app->forgetInstance('session');
        $this->app->forgetInstance('session.store');

        $this->withoutVite();
        SystemSetting::set('installed', true, 'boolean');
        $organization = Organization::create(['name' => 'Org', 'email' => 'org@example.com']);
        $user = User::factory()->forOrganization($organization->id)->create();

        $response = $this->actingAs($user)->get(route('two-factor.setup'))->assertOk();
        $secret = $response->viewData('page')['props']['secret'];
        $recoveryCode = $response->viewData('page')['props']['recoveryCodes'][0];
        $this->assertIsString($secret);

        $payloads = DB::table('sessions')->pluck('payload');
        $this->assertCount(1, $payloads);

        $stored = base64_decode((string) $payloads[0], true);
        $this->assertIsString($stored);
        $this->assertStringNotContainsString($secret, $stored);
        $this->assertStringNotContainsString($recoveryCode, $stored);
        $this->assertStringNotContainsString('two_factor_secret', $stored);
    }
}
