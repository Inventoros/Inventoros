<?php

declare(strict_types=1);

namespace Tests\Feature;

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Defaults in the shipped Docker files that each caused a real support issue
 * (#261): queue/scheduler containers reported unhealthy, the image health
 * check probed a fixed port, every form answered 419 over plain http, and the
 * app built http:// asset URLs behind a TLS-terminating reverse proxy.
 */
final class DockerDeploymentDefaultsTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function compose(string $file): array
    {
        return Yaml::parseFile(base_path($file), Yaml::PARSE_CUSTOM_TAGS);
    }

    public function test_dev_worker_and_scheduler_do_not_inherit_the_web_server_health_check(): void
    {
        $services = $this->compose('docker-compose.yml')['services'];

        foreach (['worker', 'scheduler'] as $service) {
            $this->assertTrue(
                $services[$service]['healthcheck']['disable'] ?? false,
                "{$service} runs no web server; the FrankenPHP base image's health check would mark it unhealthy.",
            );
        }
    }

    public function test_prod_worker_and_scheduler_do_not_inherit_the_web_server_health_check(): void
    {
        $services = $this->compose('docker-compose.prod.yml')['services'];

        foreach (['worker', 'scheduler'] as $service) {
            $this->assertTrue($services[$service]['healthcheck']['disable'] ?? false, $service);
        }
    }

    /**
     * A floating base tag rebuilds a release on whatever image it points to
     * that day. The digest is written literally because Dependabot cannot
     * follow an ARG in FROM; it bumps the digest instead.
     */
    public function test_the_base_image_is_pinned_by_digest_and_kept_up_to_date(): void
    {
        $dockerfile = (string) file_get_contents(base_path('Dockerfile'));

        $this->assertMatchesRegularExpression('/^FROM dunglas\/frankenphp:1-php(\d+\.\d+)@sha256:[0-9a-f]{64} AS base$/m', $dockerfile);
        preg_match('/^FROM dunglas\/frankenphp:1-php(\d+\.\d+)@/m', $dockerfile, $from);
        preg_match('/^ARG PHP_VERSION=(\S+)$/m', $dockerfile, $arg);
        $this->assertSame($from[1], $arg[1] ?? null, 'ARG PHP_VERSION must name the PHP of the pinned base image.');
        $this->assertDoesNotMatchRegularExpression('/^FROM [^\n]*\$\{?PHP_VERSION/m', $dockerfile);

        $updates = Yaml::parseFile(base_path('.github/dependabot.yml'))['updates'];
        $docker = collect($updates)->firstWhere('package-ecosystem', 'docker');
        $this->assertNotNull($docker, 'Dependabot must watch the Dockerfile base image.');
        $this->assertSame('/', $docker['directory'] ?? null);
    }

    public function test_the_image_health_check_follows_server_name(): void
    {
        $dockerfile = file_get_contents(base_path('Dockerfile'));

        $this->assertMatchesRegularExpression('/HEALTHCHECK[^\n]*\\\\\n\s+CMD \["inventoros-healthcheck"\]/', $dockerfile);
        $this->assertStringContainsString('docker/healthcheck.sh /usr/local/bin/inventoros-healthcheck', $dockerfile);
        $this->assertStringContainsString('SERVER_NAME', file_get_contents(base_path('docker/healthcheck.sh')));
    }

    /**
     * The app migrates before it serves /up. Failed probes inside the start
     * period do not count, and the container turns healthy at the first
     * probe that passes, so a long start period only matters when a
     * migration is slow: it must not get the container killed or its worker
     * and scheduler left unstarted.
     */
    public function test_a_slow_migration_has_ten_minutes_before_health_checks_count(): void
    {
        $dockerfile = (string) file_get_contents(base_path('Dockerfile'));
        $this->assertMatchesRegularExpression('/HEALTHCHECK [^\n]*--start-period=600s/', $dockerfile);

        $prod = $this->compose('docker-compose.prod.yml')['services']['app']['healthcheck'] ?? [];
        $this->assertSame(['CMD', 'inventoros-healthcheck'], $prod['test'] ?? null);
        $this->assertSame('600s', $prod['start_period'] ?? null);

        $coolify = $this->compose('deploy/coolify/docker-compose.yml')['services']['app']['healthcheck'] ?? [];
        $this->assertSame('600s', $coolify['start_period'] ?? null);

        // The installer waits at least as long before it reports a failure.
        $installer = (string) file_get_contents(base_path('scripts/install.sh'));
        $this->assertMatchesRegularExpression('/^HEALTH_TIMEOUT="\$\{INVENTOROS_HEALTH_TIMEOUT:-(\d+)\}"$/m', $installer);
        preg_match('/^HEALTH_TIMEOUT="\$\{INVENTOROS_HEALTH_TIMEOUT:-(\d+)\}"$/m', $installer, $match);
        $this->assertGreaterThanOrEqual(600, (int) $match[1]);
    }

    public function test_prod_secure_cookie_default_follows_the_request_scheme(): void
    {
        $env = $this->compose('docker-compose.prod.yml')['services']['app']['environment'];

        // "null" lets the cookie be Secure exactly when the request is https.
        $this->assertSame('${SESSION_SECURE_COOKIE:-null}', $env['SESSION_SECURE_COOKIE']);
    }

    public function test_sessions_are_encrypted_by_default_and_the_operator_can_turn_it_off(): void
    {
        $this->assertStringContainsString('SESSION_ENCRYPT=true', file_get_contents(base_path('Dockerfile')));

        foreach ($this->compose('docker-compose.prod.yml')['services'] as $name => $service) {
            if (! str_contains((string) ($service['image'] ?? ''), 'inventoros/inventoros')) {
                continue;
            }
            $this->assertSame('${SESSION_ENCRYPT:-true}', $service['environment']['SESSION_ENCRYPT'] ?? null, $name);
        }

        foreach ($this->compose('deploy/coolify/docker-compose.yml')['services'] as $name => $service) {
            if (! str_contains((string) ($service['image'] ?? ''), 'inventoros/inventoros')) {
                continue;
            }
            $this->assertContains('SESSION_ENCRYPT=${SESSION_ENCRYPT:-true}', $service['environment'], $name);
        }
    }

    public function test_both_stacks_trust_proxies_on_private_networks_by_default(): void
    {
        foreach (['docker-compose.yml', 'docker-compose.prod.yml'] as $file) {
            $env = $this->compose($file)['services']['app']['environment'];

            $this->assertSame('${TRUSTED_PROXIES:-private_ranges}', $env['TRUSTED_PROXIES'], $file);
        }

        $this->assertStringContainsString('TRUSTED_PROXIES=private_ranges', file_get_contents(base_path('Dockerfile')));
    }

    public function test_prod_app_url_defaults_to_the_published_port(): void
    {
        $env = $this->compose('docker-compose.prod.yml')['services']['app']['environment'];

        $this->assertSame('${APP_URL:-http://localhost:${APP_PORT:-8080}}', $env['APP_URL']);
        $this->assertSame(['${APP_PORT:-8080}:8080'], $this->compose('docker-compose.prod.yml')['services']['app']['ports']);
    }

    public function test_direct_https_keeps_urls_consistent_and_persists_certificates(): void
    {
        $config = $this->compose('docker-compose.https.yml');
        foreach (['app', 'worker', 'scheduler'] as $service) {
            $this->assertSame('https://${INVENTOROS_DOMAIN:?Set INVENTOROS_DOMAIN to your public hostname}', $config['services'][$service]['environment']['APP_URL']);
        }
        $ports = $config['services']['app']['ports'];
        $this->assertSame('override', $ports->getTag());
        $this->assertSame(['80:80', '443:443', '443:443/udp'], $ports->getValue());
        $this->assertSame(['caddy-data:/data', 'caddy-config:/config'], $config['services']['app']['volumes']);
    }
}
