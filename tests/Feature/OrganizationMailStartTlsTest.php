<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\LowStockEmail;
use App\Models\Auth\Organization;
use App\Models\Setting;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\OrganizationMailer;
use App\Support\PublicHostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Tests\TestCase;

/**
 * With encryption "TLS", a relay that does not offer STARTTLS stops the
 * message. The person testing the settings, and the operator reading the
 * log, are told why and what to change.
 */
class OrganizationMailStartTlsTest extends TestCase
{
    use RefreshDatabase;

    private const NO_STARTTLS = "220 relay.example.com ESMTP\r\n250-relay.example.com\r\n250 AUTH PLAIN LOGIN\r\n";

    private const MESSAGE = 'The mail server did not offer TLS. Choose None if this relay has no TLS.';

    private Organization $adminOrg;

    private Organization $tenantOrg;

    protected function setUp(): void
    {
        parent::setUp();
        SystemSetting::set('installed', true, 'boolean');

        // The first organization is the administrator organization.
        $this->adminOrg = Organization::create(['name' => 'Owner', 'email' => 'owner@org.test']);
        $this->tenantOrg = Organization::create(['name' => 'Tenant', 'email' => 'tenant@org.test']);

        $this->mock(PublicHostResolver::class)->shouldReceive('resolve')->andReturn(['8.8.8.8']);
    }

    /**
     * Every SMTP transport talks to a relay that answers with these lines,
     * run through Symfony's own ESMTP client.
     */
    private function relayReplies(string $replies): void
    {
        $fake = fn (array $config): EsmtpTransport => (new EsmtpTransport('relay.example.com', 587, false, null, null, self::scriptedStream($replies)))
            ->setRequireTls((bool) ($config['require_tls'] ?? false));

        Mail::extend('smtp', $fake);
        Mail::extend(OrganizationMailer::PINNED_SMTP_TRANSPORT, $fake);
    }

    private static function scriptedStream(string $replies): AbstractStream
    {
        return new class($replies) extends AbstractStream
        {
            public function __construct(private readonly string $replies) {}

            public function initialize(): void
            {
                $this->out = fopen('php://memory', 'r+');
                fwrite($this->out, $this->replies);
                rewind($this->out);
                $this->in = fopen('php://memory', 'r+');
            }

            public function disableTls(): static
            {
                return $this;
            }

            public function setHost(string $host): static
            {
                return $this;
            }

            public function setPort(int $port): static
            {
                return $this;
            }

            public function isTLS(): bool
            {
                return false;
            }

            protected function getReadConnectionDescription(): string
            {
                return 'relay.example.com:587';
            }
        };
    }

    private function smtp(Organization $org, string $encryption = 'tls'): void
    {
        foreach ([
            'email.provider' => 'smtp',
            'email.from_address' => 'ops@example.com',
            'email.from_name' => 'Ops',
            'email.smtp.host' => 'relay.example.com',
            'email.smtp.port' => '587',
            'email.smtp.encryption' => $encryption,
        ] as $key => $value) {
            Setting::create(['organization_id' => $org->id, 'key' => $key, 'value' => $value, 'encrypted' => false]);
        }
    }

    private function admin(Organization $org): User
    {
        $user = User::create([
            'name' => 'Admin', 'email' => 'admin'.$org->id.'@test.com', 'password' => bcrypt('password'),
            'organization_id' => $org->id,
        ]);
        $user->forceFill(['role' => 'admin'])->save();

        return $user;
    }

    public function test_a_tenant_testing_a_relay_without_starttls_is_told_to_choose_none(): void
    {
        $this->smtp($this->tenantOrg);
        $this->relayReplies(self::NO_STARTTLS);

        $this->actingAs($this->admin($this->tenantOrg))
            ->postJson(route('settings.email.test'), ['test_email' => 'me@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('message', self::MESSAGE);
    }

    public function test_the_administrator_organization_is_told_to_choose_none_too(): void
    {
        $this->smtp($this->adminOrg);
        $this->relayReplies(self::NO_STARTTLS);

        $this->actingAs($this->admin($this->adminOrg))
            ->postJson(route('settings.email.test'), ['test_email' => 'me@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('message', self::MESSAGE);
    }

    public function test_other_transport_failures_keep_the_generic_message_for_a_tenant(): void
    {
        $this->smtp($this->tenantOrg);
        $this->relayReplies("554 relay.example.com no service\r\n");

        $this->actingAs($this->admin($this->tenantOrg))
            ->postJson(route('settings.email.test'), ['test_email' => 'me@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Failed to send test email. Check the email settings and try again.');
    }

    public function test_other_transport_failures_keep_the_error_for_the_administrator_organization(): void
    {
        $this->smtp($this->adminOrg);
        $this->relayReplies("554 relay.example.com no service\r\n");

        $response = $this->actingAs($this->admin($this->adminOrg))
            ->postJson(route('settings.email.test'), ['test_email' => 'me@example.com'])
            ->assertStatus(422);

        $this->assertStringStartsWith('Failed to send test email: ', $response->json('message'));
        $this->assertStringContainsString('554', $response->json('message'));
    }

    public function test_a_relay_with_no_tls_and_encryption_none_is_not_reported_as_missing_tls(): void
    {
        // No STARTTLS and nothing after EHLO: "None" goes on to MAIL FROM,
        // which then fails for a reason that is not TLS.
        $this->smtp($this->tenantOrg, 'none');
        $this->relayReplies(self::NO_STARTTLS);

        $this->actingAs($this->admin($this->tenantOrg))
            ->postJson(route('settings.email.test'), ['test_email' => 'me@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Failed to send test email. Check the email settings and try again.');
    }

    public function test_a_queued_mail_stopped_by_missing_starttls_logs_one_warning(): void
    {
        $this->smtp($this->tenantOrg);
        $this->relayReplies(self::NO_STARTTLS);
        Log::spy();

        try {
            // The sync queue runs the job now and marks it failed.
            Mail::to('staff@example.com')->queue(new LowStockEmail(['organization_id' => $this->tenantOrg->id, 'product' => null]));
            $this->fail('The relay offers no STARTTLS, so the mail must not be sent.');
        } catch (TransportExceptionInterface) {
            // expected
        }

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => str_contains($message, 'did not offer TLS')
            && str_contains($message, 'None')
            && ($context['organization_id'] ?? null) === $this->tenantOrg->id)->once();
    }

    public function test_a_queued_mail_failing_for_another_reason_logs_no_tls_warning(): void
    {
        $this->smtp($this->tenantOrg);
        $this->relayReplies("554 relay.example.com no service\r\n");
        Log::spy();

        try {
            Mail::to('staff@example.com')->queue(new LowStockEmail(['organization_id' => $this->tenantOrg->id, 'product' => null]));
            $this->fail('The relay refuses service, so the mail must not be sent.');
        } catch (TransportExceptionInterface) {
            // expected
        }

        Log::shouldNotHaveReceived('warning', [\Mockery::on(fn ($message) => is_string($message) && str_contains($message, 'did not offer TLS')), \Mockery::any()]);
    }
}
