<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Services;

use App\Domains\Platform\Services\SettingsService;
use App\Domains\Platform\Support\PluginAdministration;
use App\Support\PublicHostGuard;
use App\Support\UnresolvedHostException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use LogicException;
use RuntimeException;
use Symfony\Component\Mailer\Bridge\Mailgun\Transport\MailgunTransportFactory;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Throwable;

/**
 * Resolves the mailer an organization's email goes out through.
 *
 * Each organization gets its own named mailer (`organization_{id}`) built from
 * its stored email settings. The global mail config is never touched: a queue
 * worker delivers mail for every organization, and MailManager caches each
 * mailer it builds, so mutating `mail.default` / `mail.mailers.smtp` (as the
 * old SettingsService::applyEmailConfig did) let the first organization to
 * send fix the transport and From address for every later job in that worker.
 *
 * The named mailer is purged and rebuilt on every resolution, so a settings
 * change takes effect on the next message and no transport is ever reused
 * across organizations.
 *
 * Returns null (use the system mailer from .env) when the organization has
 * no usable transport configured.
 */
final class OrganizationMailer
{
    public const PREFIX = 'organization_';

    /** The mail transport for SMTP connections pinned to checked addresses. */
    public const PINNED_SMTP_TRANSPORT = 'organization_pinned_smtp';

    /** The mail transport for the connection to one of those addresses. */
    public const PINNED_SMTP_ADDRESS_TRANSPORT = 'organization_pinned_smtp_address';

    /** How many checked addresses are tried, in order, before giving up. */
    public const PINNED_SMTP_MAX_ADDRESSES = 3;

    /**
     * Seconds to wait for a connection to one checked address before trying
     * the next (never longer than the mail timeout). Replies, once
     * connected, wait for the mail timeout.
     */
    public const PINNED_SMTP_CONNECT_TIMEOUT = 10;

    /** How symfony/mailer reports that TLS was required but not started. */
    private const MISSING_TLS_ERROR = 'TLS required but neither TLS or STARTTLS are in use';

    /** smtpHostRefusal(): the host resolves to a non-public address. */
    public const REFUSED_NOT_PUBLIC = 'not_public';

    /** smtpHostRefusal(): the host has no A or AAAA record. */
    public const REFUSED_UNRESOLVED = 'unresolved';

    /**
     * The mailer name for this organization, or null for the system mailer.
     */
    public static function for(int $organizationId): ?string
    {
        try {
            $settings = SettingsService::getEmailConfig($organizationId);
            $config = self::mailerConfig($settings);
        } catch (Throwable $e) {
            Log::warning('Could not load organization mail settings; using the system mailer', [
                'organization_id' => $organizationId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($config === null) {
            return null;
        }

        // Checked again before every connection: the host may have been
        // stored before this check existed, or its DNS may have changed.
        if (($settings['provider'] ?? null) === 'smtp') {
            $host = (string) $config['host'];
            ['refusal' => $refusal, 'addresses' => $addresses] = self::checkSmtpHost($organizationId, $host);

            if ($refusal !== null) {
                // Error level: this organization's mail is not being sent.
                // `php artisan inventoros:check-smtp-hosts` lists them all.
                Log::error('Organization SMTP host refused; its mail is not sent', [
                    'organization_id' => $organizationId,
                    'host' => $host,
                    'reason' => $refusal,
                ]);

                throw new RuntimeException('The organization SMTP host is not allowed.');
            }

            if ($addresses !== null) {
                $config = self::pinnedToCheckedAddresses($config, $host, $addresses);
            }
        }

        $name = self::PREFIX.$organizationId;

        Config::set("mail.mailers.{$name}", $config);
        Mail::purge($name);

        return $name;
    }

    /**
     * Whether this organization may send through this SMTP host.
     */
    public static function smtpHostAllowed(int $organizationId, string $host): bool
    {
        return self::smtpHostRefusal($organizationId, $host) === null;
    }

    /**
     * Why this organization may not send through this SMTP host
     * (REFUSED_NOT_PUBLIC or REFUSED_UNRESOLVED), or null when it may.
     *
     * The app server opens the connection, so a tenant must not be able to
     * point it at loopback, private or metadata addresses. The administrator
     * organization (INVENTOROS_PLUGIN_ADMIN_ORG, else the lowest organization
     * id; the only one on a single-tenant install) may use any host, such as
     * a local relay. Other organizations need a host that resolves only to
     * public addresses, or one listed in mail.organization_smtp_allowed_hosts.
     */
    public static function smtpHostRefusal(int $organizationId, string $host): ?string
    {
        return self::checkSmtpHost($organizationId, $host)['refusal'];
    }

    /**
     * The smtpHostRefusal() decision together with the addresses it checked:
     * null addresses when the host is trusted without a lookup (the
     * administrator organization, or an operator-allowed host).
     *
     * @return array{refusal: string|null, addresses: array<int, string>|null}
     */
    private static function checkSmtpHost(int $organizationId, string $host): array
    {
        if ($organizationId === PluginAdministration::organizationId()) {
            return ['refusal' => null, 'addresses' => null];
        }

        $allowed = array_map('strtolower', (array) config('mail.organization_smtp_allowed_hosts', []));
        if (in_array(strtolower(trim($host)), $allowed, true)) {
            return ['refusal' => null, 'addresses' => null];
        }

        try {
            $addresses = PublicHostGuard::assertPublicHost($host);
        } catch (UnresolvedHostException) {
            return ['refusal' => self::REFUSED_UNRESOLVED, 'addresses' => null];
        } catch (RuntimeException) {
            return ['refusal' => self::REFUSED_NOT_PUBLIC, 'addresses' => null];
        }

        return ['refusal' => null, 'addresses' => $addresses];
    }

    /**
     * Connect to the addresses the host check approved instead of letting
     * the transport resolve the name again: a second DNS answer could point
     * at a private address (DNS rebinding). For a host name, TLS still checks
     * the certificate against the name and sends it as SNI (peer_name).
     *
     * Up to PINNED_SMTP_MAX_ADDRESSES addresses are kept, IPv4 first: servers
     * without IPv6 connectivity are common (Docker's default network, for
     * one). The next is tried when one cannot be reached (PinnedSmtpTransport).
     *
     * @param  array<string, mixed>  $config
     * @param  non-empty-array<int, string>  $addresses
     * @return array<string, mixed>
     */
    private static function pinnedToCheckedAddresses(array $config, string $host, array $addresses): array
    {
        $ipv4 = array_filter($addresses, fn (string $ip): bool => ! str_contains($ip, ':'));
        $ipv6 = array_filter($addresses, fn (string $ip): bool => str_contains($ip, ':'));
        $ordered = array_slice(array_values(array_unique([...$ipv4, ...$ipv6])), 0, self::PINNED_SMTP_MAX_ADDRESSES);
        $hosts = array_map(fn (string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip, $ordered);
        $config['host'] = $hosts[0];

        $name = strtolower(trim($host));
        if (str_starts_with($name, '[') && str_ends_with($name, ']')) {
            $name = substr($name, 1, -1);
        }

        if (! filter_var($name, FILTER_VALIDATE_IP)) {
            $config['transport'] = self::PINNED_SMTP_TRANSPORT;
            $config['addresses'] = $hosts;
            $config['peer_name'] = $name;
        }

        return $config;
    }

    /**
     * Build the transport for a config made by pinnedToCheckedAddresses():
     * one connection per checked address, tried in order. The connections
     * are built through the PINNED_SMTP_ADDRESS_TRANSPORT mail transport.
     *
     * @param  array<string, mixed>  $config
     */
    public static function pinnedSmtpTransport(array $config): TransportInterface
    {
        $transports = [];
        foreach ((array) ($config['addresses'] ?? [$config['host']]) as $address) {
            $transport = Mail::createSymfonyTransport([...$config, 'transport' => self::PINNED_SMTP_ADDRESS_TRANSPORT, 'host' => (string) $address]);
            if (! $transport instanceof PinnedEsmtpTransport) {
                throw new LogicException('The '.self::PINNED_SMTP_ADDRESS_TRANSPORT.' mail transport must build a '.PinnedEsmtpTransport::class.'.');
            }

            $transports[] = $transport;
        }

        if (count($transports) === 1) {
            return $transports[0];
        }

        return new PinnedSmtpTransport($transports, (string) ($config['peer_name'] ?? ''));
    }

    /**
     * The SMTP connection to one checked address. Laravel's own smtp
     * transport has no way to pass peer_name, so this builds what Symfony's
     * EsmtpTransportFactory would, with the TLS peer name added. Replies
     * wait for the mailer's timeout, as for any other SMTP mailer: none set
     * means PHP's default_socket_timeout. Opening the connection waits at
     * most PINNED_SMTP_CONNECT_TIMEOUT seconds (PinnedSocketStream), so an
     * address that never answers leaves time to try the next one.
     *
     * @param  array<string, mixed>  $config
     */
    public static function pinnedSmtpAddressTransport(array $config): PinnedEsmtpTransport
    {
        $port = (int) ($config['port'] ?? 0);
        $stream = new PinnedSocketStream;
        $stream->setConnectTimeout((float) ($config['connect_timeout'] ?? self::PINNED_SMTP_CONNECT_TIMEOUT));

        // As the factory does: implicit TLS for smtps, otherwise STARTTLS
        // when offered (null lets the transport pick by port).
        $transport = new PinnedEsmtpTransport((string) $config['host'], $port, ($config['scheme'] ?? 'smtp') === 'smtps' ? true : null, null, null, $stream);
        $transport->setRequireTls((bool) ($config['require_tls'] ?? false));

        if (! empty($config['username'])) {
            $transport->setUsername((string) $config['username']);
        }
        if (! empty($config['password'])) {
            $transport->setPassword((string) $config['password']);
        }

        if (isset($config['timeout'])) {
            $stream->setTimeout((float) $config['timeout']);
        }

        if (isset($config['peer_name'])) {
            $options = $stream->getStreamOptions();
            $options['ssl']['peer_name'] = (string) $config['peer_name'];
            $stream->setStreamOptions($options);
        }

        return $transport;
    }

    /**
     * Whether sending stopped because encryption "TLS" requires TLS and the
     * mail server did not offer STARTTLS (a relay with no TLS, or one whose
     * offer was removed on the way). The fix is Encryption "None", but only
     * for a relay that really has no TLS.
     */
    public static function failedForMissingTls(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof TransportExceptionInterface
                && str_starts_with($current->getMessage(), self::MISSING_TLS_ERROR)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Translate stored email settings into a Laravel mailer config, or null
     * when the settings do not describe a usable transport.
     *
     * @param  array{provider: string|null, from_address: string|null, from_name: string|null, smtp: array<string, mixed>, mailgun: array<string, mixed>, sendgrid: array<string, mixed>}  $settings
     * @return array<string, mixed>|null
     */
    public static function mailerConfig(array $settings): ?array
    {
        $mailer = match ($settings['provider'] ?? null) {
            'smtp' => self::smtp($settings['smtp']),
            'mailgun' => self::mailgun($settings['mailgun']),
            'sendgrid' => self::sendgrid($settings['sendgrid']),
            // The server's own sendmail binary (PHP mail()).
            'phpmail' => ['transport' => 'sendmail', 'path' => config('mail.mailers.sendmail.path', '/usr/sbin/sendmail -bs -i')],
            default => null,
        };

        if ($mailer === null) {
            return null;
        }

        if (! empty($settings['from_address'])) {
            $mailer['from'] = [
                'address' => $settings['from_address'],
                'name' => $settings['from_name'] ?: $settings['from_address'],
            ];
        }

        return $mailer;
    }

    /**
     * @param  array<string, mixed>  $smtp
     * @return array<string, mixed>|null
     */
    private static function smtp(array $smtp): ?array
    {
        if (empty($smtp['host'])) {
            return null;
        }

        $port = (int) ($smtp['port'] ?: SettingsService::DEFAULT_SMTP_PORT);
        $encryption = $smtp['encryption'] ?? null;

        return [
            'transport' => 'smtp',
            // Implicit TLS on 465 or when "ssl" is chosen; otherwise STARTTLS
            // is negotiated when the server offers it.
            'scheme' => ($encryption === 'ssl' || $port === 465) ? 'smtps' : 'smtp',
            'host' => (string) $smtp['host'],
            'port' => $port,
            'username' => $smtp['username'] ?: null,
            'password' => $smtp['password'] ?: null,
            'timeout' => null,
            // "TLS" refuses to go on in plain text (before AUTH) when STARTTLS
            // is not offered, as when it is stripped from the server's reply.
            // "None" is for relays that have no TLS at all.
            'require_tls' => $encryption === 'tls',
        ];
    }

    /**
     * @param  array<string, mixed>  $mailgun
     * @return array<string, mixed>|null
     */
    private static function mailgun(array $mailgun): ?array
    {
        if (empty($mailgun['domain']) || empty($mailgun['secret'])) {
            return null;
        }

        if (! class_exists(MailgunTransportFactory::class)) {
            Log::warning('Mailgun is selected but symfony/mailgun-mailer is not installed; using the system mailer');

            return null;
        }

        return [
            'transport' => 'mailgun',
            'domain' => (string) $mailgun['domain'],
            'secret' => (string) $mailgun['secret'],
        ];
    }

    /**
     * SendGrid through its SMTP relay (username "apikey", the API key as
     * the password), which needs no extra transport package.
     *
     * @param  array<string, mixed>  $sendgrid
     * @return array<string, mixed>|null
     */
    private static function sendgrid(array $sendgrid): ?array
    {
        if (empty($sendgrid['api_key'])) {
            return null;
        }

        return [
            'transport' => 'smtp',
            'scheme' => 'smtp',
            'host' => 'smtp.sendgrid.net',
            'port' => 587,
            'username' => 'apikey',
            'password' => (string) $sendgrid['api_key'],
            'timeout' => null,
            // Never send the API key over a connection that did not upgrade.
            'require_tls' => true,
        ];
    }
}
