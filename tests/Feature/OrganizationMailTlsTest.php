<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Setting;
use App\Models\System\SystemSetting;
use App\Services\OrganizationMailer;
use App\Support\PublicHostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\TestCase;

/**
 * Encryption "TLS" must refuse to continue in plain text when the server
 * does not offer STARTTLS (or an attacker strips it from the reply), or the
 * SMTP password or SendGrid API key would be sent in clear. "None" stays
 * available for relays that really have no TLS.
 */
class OrganizationMailTlsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $adminOrg;

    private Organization $tenantOrg;

    protected function setUp(): void
    {
        parent::setUp();
        SystemSetting::set('installed', true, 'boolean');

        // The first organization is the administrator organization.
        $this->adminOrg = Organization::create(['name' => 'Owner', 'email' => 'owner@org.test']);
        $this->tenantOrg = Organization::create(['name' => 'Tenant', 'email' => 'tenant@org.test']);

        // Tenant hosts are checked against DNS; never a real lookup.
        $this->mock(PublicHostResolver::class)->shouldReceive('resolve')->andReturn(['8.8.8.8']);
    }

    /** @param array<string, string> $settings */
    private function store(Organization $org, array $settings): void
    {
        foreach ([
            'email.from_address' => 'ops@example.com',
            'email.from_name' => 'Ops',
            ...$settings,
        ] as $key => $value) {
            Setting::create(['organization_id' => $org->id, 'key' => $key, 'value' => $value, 'encrypted' => false]);
        }
    }

    private function smtp(Organization $org, string $port, string $encryption): void
    {
        $this->store($org, [
            'email.provider' => 'smtp',
            'email.smtp.host' => 'smtp.example.com',
            'email.smtp.port' => $port,
            'email.smtp.username' => 'ops',
            'email.smtp.password' => 'secret',
            'email.smtp.encryption' => $encryption,
        ]);
    }

    private function transportFor(Organization $org): EsmtpTransport
    {
        $name = OrganizationMailer::for($org->id);
        $this->assertNotNull($name);

        $transport = Mail::mailer($name)->getSymfonyTransport();
        $this->assertInstanceOf(EsmtpTransport::class, $transport);

        return $transport;
    }

    public function test_tls_encryption_requires_tls(): void
    {
        $this->smtp($this->adminOrg, '587', 'tls');

        $transport = $this->transportFor($this->adminOrg);

        $this->assertTrue($transport->isTlsRequired());
        $this->assertFalse($transport->getStream()->isTLS(), 'Port 587 upgrades with STARTTLS.');
    }

    public function test_no_encryption_does_not_require_tls(): void
    {
        $this->smtp($this->adminOrg, '25', 'none');

        $this->assertFalse($this->transportFor($this->adminOrg)->isTlsRequired());
    }

    public function test_ssl_encryption_keeps_implicit_tls(): void
    {
        $this->smtp($this->adminOrg, '465', 'ssl');

        $transport = $this->transportFor($this->adminOrg);

        $this->assertTrue($transport->getStream()->isTLS());
        $this->assertSame(465, $transport->getStream()->getPort());
    }

    public function test_sendgrid_requires_tls(): void
    {
        $this->store($this->adminOrg, ['email.provider' => 'sendgrid', 'email.sendgrid.api_key' => 'SG.test123']);

        $transport = $this->transportFor($this->adminOrg);

        $this->assertTrue($transport->isTlsRequired());
        $this->assertSame('smtp.sendgrid.net', $transport->getStream()->getHost());
    }

    public function test_a_tenant_connection_pinned_to_its_checked_address_still_requires_tls(): void
    {
        $this->smtp($this->tenantOrg, '587', 'tls');

        $transport = $this->transportFor($this->tenantOrg);

        $this->assertSame('8.8.8.8', $transport->getStream()->getHost());
        $this->assertTrue($transport->isTlsRequired());
    }

    public function test_a_tenant_connection_without_encryption_does_not_require_tls(): void
    {
        $this->smtp($this->tenantOrg, '25', 'none');

        $this->assertFalse($this->transportFor($this->tenantOrg)->isTlsRequired());
    }
}
