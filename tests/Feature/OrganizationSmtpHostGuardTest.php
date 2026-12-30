<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Organizations\Services\PinnedEsmtpTransport;
use App\Domains\Organizations\Services\PinnedSmtpTransport;
use App\Domains\Organizations\Services\PinnedSocketStream;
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
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;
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

    /** @return array<int, string> the addresses the tenant mailer will try, in order */
    private function pinnedHosts(Organization $org): array
    {
        $transport = Mail::mailer(OrganizationMailer::for($org->id))->getSymfonyTransport();
        $this->assertInstanceOf(PinnedSmtpTransport::class, $transport);

        return array_map(fn (EsmtpTransport $address): string => $address->getStream()->getHost(), $transport->transports());
    }

    /** A relay that greets, takes one message and queues it. */
    private const ACCEPTS = "220 relay ESMTP\r\n250 relay\r\n250 ok\r\n250 ok\r\n250 ok\r\n354 go\r\n250 queued\r\n";

    /** The same open connection taking a second message. */
    private const ACCEPTS_AGAIN = "250 ok\r\n250 ok\r\n354 go\r\n250 queued\r\n";

    /**
     * Replace the per-address connection with scripted relays: null for an
     * address that refuses the connection, else the lines it answers with.
     * Records each address connection built, each address contacted, and
     * what was written to it.
     *
     * @param  array<string, string|null>  $script
     */
    private function relays(array $script): object
    {
        $relays = new class
        {
            /** @var array<int, array<string, mixed>> config of each address connection built */
            public array $built = [];

            /** @var array<int, string> addresses a connection was opened to, in order */
            public array $contacted = [];

            /** @var array<string, string> */
            public array $written = [];
        };

        Mail::extend(OrganizationMailer::PINNED_SMTP_ADDRESS_TRANSPORT, function (array $config) use ($script, $relays): EsmtpTransport {
            $relays->built[] = $config;
            $host = (string) $config['host'];

            return new PinnedEsmtpTransport($host, 25, false, null, null, new class($host, $script[$host] ?? null, $relays) extends AbstractStream
            {
                public function __construct(private readonly string $address, private readonly ?string $replies, private readonly object $relays) {}

                public function initialize(): void
                {
                    $this->relays->contacted[] = $this->address;
                    if ($this->replies === null) {
                        throw new TransportException(sprintf('Connection could not be established with host "%s:25": refused', $this->address));
                    }

                    $this->out = fopen('php://memory', 'r+');
                    fwrite($this->out, $this->replies);
                    rewind($this->out);
                    $this->in = fopen('php://memory', 'r+');
                }

                public function write(string $bytes, bool $debug = true): void
                {
                    parent::write($bytes, $debug);
                    $this->relays->written[$this->address] = ($this->relays->written[$this->address] ?? '').$bytes;
                }

                /** The whole script is buffered; a real server sends one reply at a time. */
                public function hasPendingData(): bool
                {
                    return false;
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
                    return $this->address.':25';
                }
            });
        });

        return $relays;
    }

    /** @return array<string, mixed> */
    private function tlsOptions(EsmtpTransport $transport): array
    {
        $stream = $transport->getStream();
        $this->assertTrue($stream instanceof SocketStream || $stream instanceof PinnedSocketStream);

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

        $this->assertSame(['8.8.4.4', '[2001:4860:4860::8888]'], $this->pinnedHosts($this->tenantOrg));
    }

    public function test_at_most_three_checked_addresses_are_tried_ipv4_first(): void
    {
        $this->storeSmtpDirectly($this->tenantOrg, 'smtp.example.com');
        $this->dns(['2001:4860:4860::8888', '8.8.4.4', '2001:4860:4860::8844', '8.8.8.8', '1.1.1.1']);

        $this->assertSame(['8.8.4.4', '8.8.8.8', '1.1.1.1'], $this->pinnedHosts($this->tenantOrg));

        Setting::withoutGlobalScopes()->where('organization_id', $this->tenantOrg->id)->delete();
        Cache::flush();
        $this->storeSmtpDirectly($this->tenantOrg, 'smtp.example.com');
        $this->dns(['2001:4860:4860::8888', '8.8.4.4', '2001:4860:4860::8844']);

        $this->assertSame(['8.8.4.4', '[2001:4860:4860::8888]', '[2001:4860:4860::8844]'], $this->pinnedHosts($this->tenantOrg));
    }

    /**
     * Pinning changes where the connection goes, not how long the server may
     * take to answer: with no mail timeout configured, PHP's
     * default_socket_timeout applies as it does for any other mailer. Only
     * opening the connection is cut short, so an address that does not
     * answer leaves time to try the next one.
     */
    public function test_every_pinned_address_keeps_the_mail_timeout_and_the_host_name_for_tls(): void
    {
        $previous = ini_set('default_socket_timeout', '45');

        try {
            $this->storeSmtpDirectly($this->tenantOrg, 'smtp.example.com', ['email.smtp.port' => '587', 'email.smtp.encryption' => 'tls']);
            $this->dns(['8.8.4.4', '8.8.8.8']);

            $transport = Mail::mailer(OrganizationMailer::for($this->tenantOrg->id))->getSymfonyTransport();
            $this->assertInstanceOf(PinnedSmtpTransport::class, $transport);

            foreach ($transport->transports() as $address) {
                $stream = $address->getStream();
                $this->assertInstanceOf(PinnedSocketStream::class, $stream);
                $this->assertSame(45.0, $stream->getTimeout());
                $this->assertSame((float) OrganizationMailer::PINNED_SMTP_CONNECT_TIMEOUT, $stream->getConnectTimeout());
                $this->assertSame(587, $stream->getPort());
                $this->assertSame('smtp.example.com', $stream->getStreamOptions()['ssl']['peer_name'] ?? null);
                $this->assertTrue($address->isTlsRequired());
            }

            $this->dns(['8.8.8.8']);
            $this->assertSame(45.0, $this->transportFor($this->tenantOrg)->getStream()->getTimeout());
        } finally {
            ini_set('default_socket_timeout', (string) $previous);
        }

        // A configured timeout is kept, and connecting never waits longer.
        $stream = OrganizationMailer::pinnedSmtpAddressTransport(['scheme' => 'smtp', 'host' => '8.8.8.8', 'port' => 587, 'timeout' => 7])->getStream();
        $this->assertInstanceOf(PinnedSocketStream::class, $stream);
        $this->assertSame(7.0, $stream->getTimeout());
        $this->assertSame(7.0, $stream->getConnectTimeout());

        $this->assertSame(10, OrganizationMailer::PINNED_SMTP_CONNECT_TIMEOUT);

        // No limit on replies (a timeout of -1) still bounds connecting.
        $stream = OrganizationMailer::pinnedSmtpAddressTransport(['scheme' => 'smtp', 'host' => '8.8.8.8', 'port' => 587, 'timeout' => -1])->getStream();
        $this->assertInstanceOf(PinnedSocketStream::class, $stream);
        $this->assertSame(10.0, $stream->getConnectTimeout());
        $this->assertSame('smtp://8.8.8.8:587', (string) OrganizationMailer::pinnedSmtpAddressTransport(['scheme' => 'smtp', 'host' => '8.8.8.8', 'port' => 587]));
    }

    /**
     * Real sockets: the first address never answers the connection (a
     * documentation-only address, RFC 5737), so it gives up after the
     * connect timeout and the next address is tried. That one accepts the
     * connection but never greets, and is waited on for the full mail
     * timeout: replies keep the read timeout.
     */
    public function test_a_dead_address_gives_up_at_the_connect_timeout_and_the_next_keeps_the_read_timeout(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server, $errstr);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        Log::spy();

        $transport = OrganizationMailer::pinnedSmtpTransport([
            'transport' => OrganizationMailer::PINNED_SMTP_TRANSPORT,
            'scheme' => 'smtp',
            'host' => '192.0.2.1',
            'addresses' => ['192.0.2.1', '127.0.0.1'],
            'peer_name' => 'smtp.tenant.test',
            'port' => $port,
            'timeout' => 3,
            'connect_timeout' => 0.5,
        ]);

        $started = microtime(true);

        try {
            $transport->send(new RawMessage('Hi'), new Envelope(new Address('ops@example.com'), [new Address('me@example.com')]));
            $this->fail('Neither address greets.');
        } catch (TransportExceptionInterface $e) {
            $elapsed = microtime(true) - $started;
            $this->assertStringContainsString('127.0.0.1', $e->getMessage());
            $this->assertStringContainsString('timed out', $e->getMessage());
        } finally {
            fclose($server);
        }

        // At most 0.5 s for the dead address, then 3 s waiting for a greeting.
        // Connecting with the 3 s read timeout would take up to 6 s.
        $this->assertGreaterThanOrEqual(2.9, $elapsed);
        $this->assertLessThan(4.8, $elapsed);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => str_contains($message, 'next checked address')
            && str_contains((string) ($context['address'] ?? ''), '192.0.2.1'))->once();
    }

    /**
     * RFC 5321 asks a client to try the next address. Only addresses the
     * host check approved are tried, and the name is never looked up again
     * (a second answer could point at a private address).
     */
    public function test_mail_falls_back_to_the_next_checked_address_when_one_does_not_answer(): void
    {
        $this->storeSmtpDirectly($this->tenantOrg, 'smtp.tenant.test');
        $this->mock(PublicHostResolver::class)->shouldReceive('resolve')->once()
            ->with('smtp.tenant.test')->andReturn(['8.8.4.4', '8.8.8.8']);
        $relays = $this->relays(['8.8.4.4' => null, '8.8.8.8' => self::ACCEPTS]);

        $this->actingAs($this->tenantAdmin)
            ->postJson(route('settings.email.test'), ['test_email' => 'me@example.com'])
            ->assertOk();

        $this->assertSame(['8.8.4.4', '8.8.8.8'], $relays->contacted);
        $this->assertSame(['smtp.tenant.test', 'smtp.tenant.test'], array_column($relays->built, 'peer_name'));
        $this->assertStringContainsString("RCPT TO:<me@example.com>\r\nDATA\r\n", $relays->written['8.8.8.8']);
    }

    public function test_the_address_that_answered_is_used_first_for_the_next_message(): void
    {
        $this->storeSmtpDirectly($this->tenantOrg, 'smtp.tenant.test');
        $this->mock(PublicHostResolver::class)->shouldReceive('resolve')->once()->andReturn(['8.8.4.4', '8.8.8.8']);
        $relays = $this->relays(['8.8.4.4' => null, '8.8.8.8' => self::ACCEPTS.self::ACCEPTS_AGAIN]);
        Log::spy();

        $mailer = Mail::mailer(OrganizationMailer::for($this->tenantOrg->id));
        $mailer->raw('One', fn ($message) => $message->to('one@example.com'));
        $mailer->raw('Two', fn ($message) => $message->to('two@example.com'));

        // The operator can see a relay address is down.
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => str_contains($message, 'next checked address')
            && ($context['host'] ?? null) === 'smtp.tenant.test')->once();

        // The second message goes over the open connection to 8.8.8.8.
        $this->assertSame(['8.8.4.4', '8.8.8.8'], $relays->contacted);
        $this->assertStringContainsString('RCPT TO:<two@example.com>', $relays->written['8.8.8.8']);
    }

    /**
     * Once a server has greeted, a failure is not retried elsewhere: the
     * first server may already have accepted the message (duplicate mail).
     */
    public function test_a_failure_after_the_greeting_is_not_retried_on_another_address(): void
    {
        $this->storeSmtpDirectly($this->tenantOrg, 'smtp.tenant.test');
        $this->dns(['8.8.4.4', '8.8.8.8']);
        $relays = $this->relays([
            '8.8.4.4' => "220 relay ESMTP\r\n250 relay\r\n250 ok\r\n250 ok\r\n250 ok\r\n354 go\r\n451 lost\r\n",
            '8.8.8.8' => self::ACCEPTS,
        ]);

        try {
            Mail::mailer(OrganizationMailer::for($this->tenantOrg->id))->raw('Hi', fn ($message) => $message->to('me@example.com'));
            $this->fail('The first server failed after DATA; the message must not be sent again elsewhere.');
        } catch (TransportExceptionInterface $e) {
            $this->assertStringContainsString('451', $e->getMessage());
        }

        $this->assertSame(['8.8.4.4'], $relays->contacted, 'The second address must not be contacted.');
    }

    public function test_when_no_checked_address_answers_the_last_error_is_reported(): void
    {
        $this->storeSmtpDirectly($this->tenantOrg, 'smtp.tenant.test');
        $this->mock(PublicHostResolver::class)->shouldReceive('resolve')->once()->andReturn(['8.8.4.4', '8.8.8.8', '1.1.1.1']);
        $relays = $this->relays(['8.8.4.4' => null, '8.8.8.8' => "421 busy\r\n", '1.1.1.1' => null]);

        try {
            Mail::mailer(OrganizationMailer::for($this->tenantOrg->id))->raw('Hi', fn ($message) => $message->to('me@example.com'));
            $this->fail('No address answered.');
        } catch (TransportExceptionInterface $e) {
            $this->assertStringContainsString('1.1.1.1', $e->getMessage());
        }

        $this->assertSame(['8.8.4.4', '8.8.8.8', '1.1.1.1'], $relays->contacted);
    }

    public function test_a_host_with_any_private_address_is_refused_before_any_address_is_tried(): void
    {
        $this->storeSmtpDirectly($this->tenantOrg, 'smtp.tenant.test');
        $this->dns(['10.0.0.7', '8.8.4.4', '8.8.8.8']);
        $relays = $this->relays(['8.8.4.4' => self::ACCEPTS, '8.8.8.8' => self::ACCEPTS]);

        try {
            OrganizationMailer::for($this->tenantOrg->id);
            $this->fail('A host with a private address must be refused.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame([], $relays->built);
        $this->assertSame([], $relays->contacted);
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
