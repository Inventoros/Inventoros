<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Setting;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\OrganizationMailer;
use App\Support\PublicHostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Tests\TestCase;

/**
 * Organization SMTP settings make the app server open a connection to the
 * configured host. Tenants other than the administrator organization must
 * not be able to aim it at loopback, private or metadata addresses, and the
 * test-email endpoint must not report what the server found there.
 */
class OrganizationSmtpHostGuardTest extends TestCase
{
    use RefreshDatabase;

    private Organization $adminOrg;

    private Organization $tenantOrg;

    private User $adminOrgAdmin;

    private User $tenantAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        SystemSetting::set('installed', true, 'boolean');

        // The first organization is the administrator organization.
        $this->adminOrg = Organization::create(['name' => 'Owner', 'email' => 'owner@org.test']);
        $this->tenantOrg = Organization::create(['name' => 'Tenant', 'email' => 'tenant@org.test']);

        $this->adminOrgAdmin = $this->admin($this->adminOrg, 'owner-admin@test.com');
        $this->tenantAdmin = $this->admin($this->tenantOrg, 'tenant-admin@test.com');
    }

    private function admin(Organization $org, string $email): User
    {
        $user = User::create([
            'name' => 'Admin', 'email' => $email, 'password' => bcrypt('password'),
            'organization_id' => $org->id,
        ]);
        $user->forceFill(['role' => 'admin'])->save();

        return $user;
    }

    /** @param array<int, string> $ips */
    private function dns(array $ips): void
    {
        $this->mock(PublicHostResolver::class)->shouldReceive('resolve')->andReturn($ips);
    }

    private function noDns(): void
    {
        $this->mock(PublicHostResolver::class)->shouldNotReceive('resolve');
    }

    /** @return array<string, mixed> */
    private function smtpForm(string $host): array
    {
        return [
            'provider' => 'smtp',
            'from_address' => 'ops@example.com',
            'from_name' => 'Ops',
            'smtp' => ['host' => $host, 'port' => 25, 'encryption' => 'none'],
        ];
    }

    private function storedHost(Organization $org): ?string
    {
        return Setting::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('key', 'email.smtp.host')
            ->value('value');
    }

    /** @param array<string, string> $extra */
    private function storeSmtpDirectly(Organization $org, string $host, array $extra = []): void
    {
        foreach ([
            'email.provider' => 'smtp',
            'email.from_address' => 'ops@example.com',
            'email.from_name' => 'Ops',
            'email.smtp.host' => $host,
            'email.smtp.port' => '25',
            ...$extra,
        ] as $key => $value) {
            Setting::create(['organization_id' => $org->id, 'key' => $key, 'value' => $value, 'encrypted' => false]);
        }
    }

    private function transportFor(Organization $org): EsmtpTransport
    {
        $name = OrganizationMailer::for($org->id);
        $this->assertNotNull($name);

        $transport = Mail::mailer($name)->getSymfonyTransport();
        $this->assertInstanceOf(EsmtpTransport::class, $transport);

        return $transport;
    }

    /** @return array<string, mixed> */
    private function tlsOptions(EsmtpTransport $transport): array
    {
        $stream = $transport->getStream();
        $this->assertInstanceOf(SocketStream::class, $stream);

        return $stream->getStreamOptions()['ssl'] ?? [];
    }

    /**
     * The name is checked once and the transport connects to the address
     * that check approved, so a second DNS answer (rebinding to a private
     * address) is never used.
     */
    public function test_a_tenant_mailer_connects_to_the_checked_address(): void
    {
        $this->storeSmtpDirectly($this->tenantOrg, 'smtp.example.com', ['email.smtp.port' => '587', 'email.smtp.encryption' => 'tls']);
        $this->mock(PublicHostResolver::class)->shouldReceive('resolve')
            ->with('smtp.example.com')
            ->andReturn(['8.8.8.8'], ['127.0.0.1']);

        $transport = $this->transportFor($this->tenantOrg);

        $this->assertSame('8.8.8.8', Config::get('mail.mailers.organization_'.$this->tenantOrg->id.'.host'));
        $this->assertSame('8.8.8.8', $transport->getStream()->getHost());
        $this->assertSame(587, $transport->getStream()->getPort());
        $this->assertFalse($transport->getStream()->isTLS(), 'Port 587 starts in plain text and upgrades with STARTTLS.');
    }

    public function test_tls_to_a_pinned_address_still_verifies_the_configured_host_name(): void
    {
        $this->storeSmtpDirectly($this->tenantOrg, 'SMTP.Example.com', ['email.smtp.port' => '587', 'email.smtp.encryption' => 'tls']);
        $this->dns(['8.8.8.8']);

        $tls = $this->tlsOptions($this->transportFor($this->tenantOrg));

        // PHP checks the certificate against peer_name and sends it as SNI.
        $this->assertSame('smtp.example.com', $tls['peer_name'] ?? null);
        $this->assertNotFalse($tls['verify_peer'] ?? true);
        $this->assertNotFalse($tls['verify_peer_name'] ?? true);
        $this->assertNotFalse($tls['SNI_enabled'] ?? true);
    }

    public function test_implicit_tls_to_a_pinned_address_verifies_the_configured_host_name(): void
    {
        $this->storeSmtpDirectly($this->tenantOrg, 'smtp.example.com', ['email.smtp.port' => '465', 'email.smtp.encryption' => 'ssl']);
        $this->dns(['8.8.8.8']);

        $transport = $this->transportFor($this->tenantOrg);

        $this->assertSame('8.8.8.8', $transport->getStream()->getHost());
        $this->assertTrue($transport->getStream()->isTLS());
        $this->assertSame('smtp.example.com', $this->tlsOptions($transport)['peer_name'] ?? null);
    }

    public function test_booting_the_application_does_not_load_the_mail_manager(): void
    {
        $this->refreshApplication();

        $this->assertFalse($this->app->resolved('mail.manager'));
    }

    public function test_a_rebuilt_mail_manager_still_builds_the_pinned_transport(): void
    {
        $this->storeSmtpDirectly($this->tenantOrg, 'smtp.example.com');
        $this->dns(['8.8.8.8']);
        $this->transportFor($this->tenantOrg);

        $this->app->forgetInstance('mail.manager');
        Mail::clearResolvedInstance('mail.manager');

        $transport = $this->transportFor($this->tenantOrg);
        $this->assertSame('8.8.8.8', $transport->getStream()->getHost());
        $this->assertSame('smtp.example.com', $this->tlsOptions($transport)['peer_name'] ?? null);
    }

    public function test_a_pinned_ipv6_address_is_bracketed_for_the_connection(): void
    {
        $this->storeSmtpDirectly($this->tenantOrg, 'smtp.example.com');
        $this->dns(['2001:4860:4860::8888']);

        $transport = $this->transportFor($this->tenantOrg);

        $this->assertSame('[2001:4860:4860::8888]', $transport->getStream()->getHost());
        $this->assertSame('smtp.example.com', $this->tlsOptions($transport)['peer_name'] ?? null);
    }

    public function test_an_ipv4_address_is_preferred_when_the_host_has_both(): void
    {
        $this->storeSmtpDirectly($this->tenantOrg, 'smtp.example.com');
        $this->dns(['2001:4860:4860::8888', '8.8.4.4']);

        $this->assertSame('8.8.4.4', $this->transportFor($this->tenantOrg)->getStream()->getHost());
    }

    public function test_a_tenant_ip_literal_host_is_used_as_given(): void
    {
        $this->storeSmtpDirectly($this->tenantOrg, '8.8.8.8');
        $this->noDns();

        $transport = $this->transportFor($this->tenantOrg);

        $this->assertSame('8.8.8.8', $transport->getStream()->getHost());
        $this->assertArrayNotHasKey('peer_name', $this->tlsOptions($transport));
    }

    public function test_a_tenant_ipv6_literal_host_is_bracketed(): void
    {
        foreach (['2001:4860:4860::8888', '[2001:4860:4860::8888]'] as $host) {
            Setting::withoutGlobalScopes()->where('organization_id', $this->tenantOrg->id)->delete();
            Cache::flush();
            $this->storeSmtpDirectly($this->tenantOrg, $host);
            $this->noDns();

            $this->assertSame('[2001:4860:4860::8888]', $this->transportFor($this->tenantOrg)->getStream()->getHost(), $host);
        }
    }

    public function test_the_administrator_organization_connects_to_its_host_name(): void
    {
        $this->storeSmtpDirectly($this->adminOrg, 'mail.internal.example', ['email.smtp.port' => '587', 'email.smtp.encryption' => 'tls']);
        $this->noDns();

        $transport = $this->transportFor($this->adminOrg);

        $this->assertSame('smtp', Config::get('mail.mailers.organization_'.$this->adminOrg->id.'.transport'));
        $this->assertSame('mail.internal.example', $transport->getStream()->getHost());
        $this->assertArrayNotHasKey('peer_name', $this->tlsOptions($transport));
    }

    public function test_an_operator_allowlisted_relay_connects_to_its_host_name(): void
    {
        config(['mail.organization_smtp_allowed_hosts' => ['mailpit']]);
        $this->storeSmtpDirectly($this->tenantOrg, 'mailpit');
        $this->noDns();

        $this->assertSame('mailpit', $this->transportFor($this->tenantOrg)->getStream()->getHost());
    }

    public function test_a_tenant_cannot_save_a_loopback_or_private_smtp_ip(): void
    {
        $this->noDns();

        foreach (['127.0.0.1', '10.0.0.5', '169.254.169.254', '[::1]', 'localhost'] as $host) {
            $this->actingAs($this->tenantAdmin)
                ->post(route('settings.email.update'), $this->smtpForm($host))
                ->assertSessionHasErrors('smtp.host');
        }

        $this->assertNull($this->storedHost($this->tenantOrg));
    }

    public function test_a_tenant_cannot_save_a_hostname_that_resolves_to_a_private_address(): void
    {
        $this->dns(['192.168.1.20']);

        $this->actingAs($this->tenantAdmin)
            ->post(route('settings.email.update'), $this->smtpForm('relay.internal.example'))
            ->assertSessionHasErrors('smtp.host');

        $this->assertNull($this->storedHost($this->tenantOrg));
    }

    public function test_a_tenant_can_save_a_public_smtp_host(): void
    {
        $this->dns(['8.8.8.8']);

        $this->actingAs($this->tenantAdmin)
            ->post(route('settings.email.update'), $this->smtpForm('smtp.example.com'))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame('smtp.example.com', $this->storedHost($this->tenantOrg));
    }

    public function test_the_administrator_organization_keeps_local_relays(): void
    {
        $this->noDns();

        $this->actingAs($this->adminOrgAdmin)
            ->post(route('settings.email.update'), $this->smtpForm('127.0.0.1'))
            ->assertSessionHasNoErrors();

        $this->assertSame('127.0.0.1', $this->storedHost($this->adminOrg));
        // The exemption belongs to the administrator organization only.
        $this->assertNull($this->storedHost($this->tenantOrg));
    }

    public function test_operator_allowlisted_relays_are_accepted_for_tenants(): void
    {
        config(['mail.organization_smtp_allowed_hosts' => ['mailpit']]);
        $this->noDns();

        $this->actingAs($this->tenantAdmin)
            ->post(route('settings.email.update'), $this->smtpForm('Mailpit'))
            ->assertSessionHasNoErrors();

        $this->assertSame('Mailpit', $this->storedHost($this->tenantOrg));
        $this->assertSame('organization_'.$this->tenantOrg->id, OrganizationMailer::for($this->tenantOrg->id));
    }

    public function test_a_stored_private_host_is_refused_before_connecting(): void
    {
        $this->storeSmtpDirectly($this->tenantOrg, 'relay.internal.example');
        $this->dns(['10.1.2.3']);

        $this->expectException(RuntimeException::class);
        OrganizationMailer::for($this->tenantOrg->id);
    }

    public function test_a_public_stored_host_still_builds_the_tenant_mailer(): void
    {
        $this->storeSmtpDirectly($this->tenantOrg, 'smtp.example.com');
        $this->dns(['8.8.8.8']);

        $this->assertSame('organization_'.$this->tenantOrg->id, OrganizationMailer::for($this->tenantOrg->id));
    }

    public function test_the_test_email_endpoint_refuses_a_private_host_with_a_generic_error(): void
    {
        Mail::fake();
        $this->storeSmtpDirectly($this->tenantOrg, 'relay.internal.example');
        $this->dns(['10.1.2.3']);

        $response = $this->actingAs($this->tenantAdmin)
            ->postJson(route('settings.email.test'), ['test_email' => 'me@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Failed to send test email. Check the email settings and try again.');

        $this->assertStringNotContainsString('10.1.2.3', $response->getContent());
        $this->assertStringNotContainsString('relay.internal', $response->getContent());
        Mail::assertNothingSent();
    }

    public function test_transport_errors_are_not_returned_to_a_tenant(): void
    {
        Mail::shouldReceive('mailer')->andThrow(new RuntimeException('Connection could not be established with host "10.0.0.9:6379"'));

        $response = $this->actingAs($this->tenantAdmin)
            ->postJson(route('settings.email.test'), ['test_email' => 'me@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Failed to send test email. Check the email settings and try again.');

        $this->assertStringNotContainsString('10.0.0.9', $response->getContent());
    }

    /**
     * The administrator organization's admins are trusted with the server;
     * hosting control panel users rely on the transport error to fix SMTP.
     */
    public function test_the_administrator_organization_still_sees_the_transport_error(): void
    {
        Mail::shouldReceive('mailer')->andThrow(new RuntimeException('Connection refused by mail.local'));

        $this->actingAs($this->adminOrgAdmin)
            ->postJson(route('settings.email.test'), ['test_email' => 'me@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Failed to send test email: Connection refused by mail.local');
    }

    public function test_an_unresolvable_host_gets_its_own_message(): void
    {
        $this->dns([]);

        $this->actingAs($this->tenantAdmin)
            ->post(route('settings.email.update'), $this->smtpForm('no-such-host.example.com'))
            ->assertSessionHasErrors(['smtp.host' => 'The SMTP host could not be found. Check the host name.']);

        $this->assertNull($this->storedHost($this->tenantOrg));
    }

    public function test_a_private_host_keeps_the_public_server_message(): void
    {
        $this->dns(['10.1.2.3']);

        $this->actingAs($this->tenantAdmin)
            ->post(route('settings.email.update'), $this->smtpForm('relay.internal.example'))
            ->assertSessionHasErrors(['smtp.host' => 'The SMTP host must be a public mail server.']);
    }

    public function test_a_refused_host_is_logged_as_an_error_before_sending(): void
    {
        $this->storeSmtpDirectly($this->tenantOrg, 'relay.internal.example');
        $this->dns(['10.1.2.3']);
        Log::spy();

        try {
            OrganizationMailer::for($this->tenantOrg->id);
            $this->fail('A refused host must not build a mailer.');
        } catch (RuntimeException) {
            // expected
        }

        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => str_contains($message, 'SMTP host')
            && $context['organization_id'] === $this->tenantOrg->id
            && $context['host'] === 'relay.internal.example')->once();
    }

    public function test_the_check_command_lists_organizations_whose_host_is_refused(): void
    {
        $this->storeSmtpDirectly($this->tenantOrg, 'relay.internal.example');
        $this->storeSmtpDirectly($this->adminOrg, '127.0.0.1');
        $this->dns(['10.1.2.3']);

        $this->artisan('inventoros:check-smtp-hosts')
            ->expectsOutputToContain('relay.internal.example')
            ->doesntExpectOutputToContain('127.0.0.1')
            ->assertExitCode(1);
    }

    public function test_the_check_command_passes_when_every_host_is_allowed(): void
    {
        $this->storeSmtpDirectly($this->tenantOrg, 'smtp.example.com');
        $this->dns(['8.8.8.8']);

        $this->artisan('inventoros:check-smtp-hosts')
            ->expectsOutputToContain('No organization')
            ->assertExitCode(0);
    }

    public function test_the_test_email_endpoint_is_throttled(): void
    {
        // No SMTP host stored: the system mailer is used.
        Mail::fake();

        for ($i = 0; $i < 6; $i++) {
            $this->actingAs($this->tenantAdmin)
                ->postJson(route('settings.email.test'), ['test_email' => 'me@example.com'])
                ->assertOk();
        }

        $this->actingAs($this->tenantAdmin)
            ->postJson(route('settings.email.test'), ['test_email' => 'me@example.com'])
            ->assertStatus(429);
    }
}
