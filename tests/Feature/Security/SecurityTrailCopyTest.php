<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Domains\Platform\Services\Plugins\PluginSecurityEvents;
use App\Enums\SecurityEvent;
use App\Models\ActivityLog;
use App\Models\Auth\Organization;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\SecurityEventLogger;
use App\Services\Update\UpdateSecurityEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Security events are also written to the application log, which a database
 * restore does not replace, and name who did them in the event itself.
 */
class SecurityTrailCopyTest extends TestCase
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
            'email' => 'jo@example.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
            'role' => 'admin',
        ]);
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    private function assertCopied(SecurityEvent $event, array $expected = []): void
    {
        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context = []) use ($event, $expected) {
            if (($context['event'] ?? null) !== $event->value) {
                return false;
            }

            foreach ($expected as $key => $value) {
                if (($context[$key] ?? null) !== $value) {
                    return false;
                }
            }

            return true;
        })->once();
    }

    public function test_the_copy_is_kept_at_the_shipped_docker_log_level(): void
    {
        $path = storage_path('framework/testing/security_trail_'.uniqid().'.log');
        config(['logging.default' => 'trail', 'logging.channels.trail' => ['driver' => 'single', 'path' => $path, 'level' => 'warning']]);

        try {
            app(SecurityEventLogger::class)->record(SecurityEvent::PASSWORD_CHANGED, $this->user, $this->user);

            $written = (string) File::get($path);
            $this->assertStringContainsString(SecurityEvent::PASSWORD_CHANGED->value, $written);
            $this->assertStringContainsString('jo@example.com', $written);
        } finally {
            Log::forgetChannel('trail');
            File::delete($path);
        }
    }

    public function test_a_value_cannot_start_a_forged_line_in_the_log(): void
    {
        $path = storage_path('framework/testing/security_trail_'.uniqid().'.log');
        config(['logging.default' => 'trail', 'logging.channels.trail' => ['driver' => 'single', 'path' => $path, 'level' => 'warning']]);
        $this->user->forceFill(['name' => "Jo\n[2026-01-01 00:00:00] production.WARNING: forged"])->saveQuietly();

        try {
            app(SecurityEventLogger::class)->record(SecurityEvent::PASSWORD_CHANGED, $this->user, $this->user, ['note' => ["a\r\nb"]]);

            $this->assertCount(1, preg_split('/\R/', trim((string) File::get($path))));
        } finally {
            Log::forgetChannel('trail');
            File::delete($path);
        }
    }

    public function test_the_actor_stays_named_after_the_account_is_deleted(): void
    {
        $id = $this->user->id;
        app(SecurityEventLogger::class)->record(SecurityEvent::PASSWORD_CHANGED, $this->organization, $this->user, organizationId: $this->organization->id);

        $this->user->forceDelete();

        $properties = ActivityLog::where('action', SecurityEvent::PASSWORD_CHANGED->value)->sole()->properties;
        $this->assertSame($id, $properties['actor_id']);
        $this->assertSame('jo@example.com', $properties['actor_email']);
        $this->assertSame('Jo Member', $properties['actor_name']);
    }

    public function test_caller_properties_cannot_replace_the_actor(): void
    {
        app(SecurityEventLogger::class)->record(SecurityEvent::PASSWORD_CHANGED, $this->user, $this->user, ['actor_email' => 'someone@else.example']);

        $this->assertSame('jo@example.com', ActivityLog::where('action', SecurityEvent::PASSWORD_CHANGED->value)->sole()->properties['actor_email']);
    }

    public function test_a_web_sign_in_is_copied_without_console_details(): void
    {
        Log::spy();

        $this->post('/login', ['email' => 'jo@example.com', 'password' => 'password']);

        $this->assertCopied(SecurityEvent::LOGIN, ['actor_email' => 'jo@example.com', 'ip' => '127.0.0.1']);
        $properties = ActivityLog::where('action', SecurityEvent::LOGIN->value)->sole()->properties;
        $this->assertArrayNotHasKey('os_user', $properties);
        $this->assertArrayNotHasKey('host', $properties);
    }

    public function test_console_details_that_cannot_be_read_do_not_stop_the_action(): void
    {
        $request = Request::create('/');
        $request->setRouteResolver(fn () => throw new \Error('disabled function'));
        app()->instance('request', $request);

        app(SecurityEventLogger::class)->record(SecurityEvent::PASSWORD_CHANGED, $this->user, $this->user);

        $properties = ActivityLog::where('action', SecurityEvent::PASSWORD_CHANGED->value)->sole()->properties;
        $this->assertSame('jo@example.com', $properties['actor_email']);
    }

    public function test_an_actor_that_cannot_be_described_does_not_stop_the_action(): void
    {
        $actor = new class extends User
        {
            public function getNameAttribute(): string
            {
                throw new \Error('unreadable');
            }
        };

        $this->assertNull(app(SecurityEventLogger::class)->record(SecurityEvent::PASSWORD_CHANGED, $this->user, $actor));
    }

    public function test_an_event_the_activity_log_cannot_take_is_still_copied(): void
    {
        ActivityLog::creating(fn () => throw new \RuntimeException('database gone'));
        Log::spy();

        app(SecurityEventLogger::class)->record(SecurityEvent::PASSWORD_CHANGED, $this->user, $this->user);

        $this->assertCopied(SecurityEvent::PASSWORD_CHANGED, ['actor_id' => $this->user->id]);
    }

    public function test_an_event_for_a_user_without_an_organization_is_copied(): void
    {
        $this->user->forceFill(['organization_id' => null])->saveQuietly();
        Log::spy();

        app(SecurityEventLogger::class)->record(SecurityEvent::PASSWORD_CHANGED, $this->user, $this->user);

        $this->assertCopied(SecurityEvent::PASSWORD_CHANGED, ['actor_email' => 'jo@example.com']);
        $this->assertSame(0, ActivityLog::where('action', SecurityEvent::PASSWORD_CHANGED->value)->count());
    }

    public function test_a_plugin_change_with_nowhere_to_record_it_is_copied(): void
    {
        Log::spy();

        app(PluginSecurityEvents::class)->record(SecurityEvent::PLUGIN_ACTIVATED, ['plugin' => null, 'properties' => ['plugin' => 'demo']]);

        $this->assertCopied(SecurityEvent::PLUGIN_ACTIVATED, ['host' => gethostname()]);
    }

    public function test_an_update_event_is_copied_when_the_database_cannot_be_read(): void
    {
        $events = app(UpdateSecurityEvents::class);
        Log::spy();
        DB::listen(fn () => throw new \RuntimeException('database gone'));

        $events->record(SecurityEvent::BACKUP_RESTORE_FAILED, ['backup' => 'b.zip']);

        $this->assertCopied(SecurityEvent::BACKUP_RESTORE_FAILED, ['host' => gethostname()]);
    }
}
