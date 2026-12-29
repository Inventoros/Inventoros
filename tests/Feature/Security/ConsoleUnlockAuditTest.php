<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Enums\SecurityEvent;
use App\Models\ActivityLog;
use App\Models\Auth\Organization;
use App\Models\Customer;
use App\Models\CustomerContact;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * The commands that clear a sign-in or two-factor lockout are recorded as
 * security events that name the operating system user who ran them.
 */
class ConsoleUnlockAuditTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        $this->organization = Organization::create(['name' => 'Acme', 'email' => 'acme@example.com']);
        $this->user = User::create([
            'name' => 'Jo Member',
            'email' => 'Jo@example.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
            'role' => 'admin',
        ]);
    }

    private function assertConsoleEvent(SecurityEvent $event, int $subjectId): ActivityLog
    {
        $log = ActivityLog::where('category', SecurityEvent::CATEGORY)->where('action', $event->value)->sole();

        $this->assertSame($this->organization->id, $log->organization_id);
        $this->assertSame($subjectId, $log->subject_id);
        $this->assertNull($log->user_id);
        $this->assertNotEmpty($log->properties['os_user']);
        $this->assertSame(gethostname(), $log->properties['host']);

        return $log;
    }

    private function assertCopied(SecurityEvent $event, string $email): void
    {
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => ($context['event'] ?? null) === $event->value
            && ($context['properties']['email'] ?? null) === $email
            && ($context['host'] ?? null) === gethostname())->once();
    }

    public function test_clearing_a_staff_sign_in_limit_is_recorded(): void
    {
        $this->artisan('inventoros:unlock-sign-in', ['email' => 'jo@example.com'])->assertSuccessful();

        $log = $this->assertConsoleEvent(SecurityEvent::SIGN_IN_UNLOCKED, $this->user->id);
        $this->assertSame('jo@example.com', $log->properties['email']);
    }

    public function test_clearing_the_limit_of_an_unknown_email_is_logged_only(): void
    {
        Log::spy();

        $this->artisan('inventoros:unlock-sign-in', ['email' => 'nobody@example.com'])->assertSuccessful();

        $this->assertCopied(SecurityEvent::SIGN_IN_UNLOCKED, 'nobody@example.com');
        $this->assertSame(0, ActivityLog::where('action', SecurityEvent::SIGN_IN_UNLOCKED->value)->count());
    }

    public function test_clearing_a_portal_sign_in_limit_is_recorded(): void
    {
        $customer = Customer::factory()->create(['organization_id' => $this->organization->id]);
        $contact = CustomerContact::forceCreate([
            'name' => 'Buyer',
            'organization_id' => $this->organization->id,
            'customer_id' => $customer->id,
            'email' => 'buyer@example.test',
        ]);

        $this->artisan('inventoros:unlock-sign-in', ['email' => 'buyer@example.test', '--portal' => true, '--organization' => $this->organization->slug])
            ->assertSuccessful();

        $log = $this->assertConsoleEvent(SecurityEvent::PORTAL_SIGN_IN_UNLOCKED, $contact->id);
        $this->assertSame($customer->id, $log->properties['customer_id']);
        $this->assertSame(0, ActivityLog::where('action', SecurityEvent::SIGN_IN_UNLOCKED->value)->count());
    }

    public function test_clearing_a_two_factor_lockout_is_recorded(): void
    {
        $this->artisan('inventoros:2fa-unlock', ['email' => $this->user->email])->assertSuccessful();

        $this->assertConsoleEvent(SecurityEvent::TWO_FACTOR_UNLOCKED, $this->user->id);
    }

    public function test_the_limit_is_cleared_even_when_the_database_cannot_be_read(): void
    {
        Log::spy();
        DB::listen(fn () => throw new \RuntimeException('database gone'));

        $this->artisan('inventoros:unlock-sign-in', ['email' => 'jo@example.com'])->assertSuccessful();

        $this->assertCopied(SecurityEvent::SIGN_IN_UNLOCKED, 'jo@example.com');
    }
}
