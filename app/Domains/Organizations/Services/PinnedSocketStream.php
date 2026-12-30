<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Services;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;

/**
 * The socket for an SMTP connection to one checked address of an
 * organization's mail host (see OrganizationMailer).
 *
 * It works as Symfony's SocketStream does (which is final), with one
 * difference: opening the connection has its own, shorter timeout. Symfony
 * uses one timeout for connecting and for every reply, so an address that
 * silently drops connections held the worker for the whole mail timeout
 * (60 seconds by default) before the next address could be tried, and a
 * queue worker's own 60-second job timeout ended the job first. Replies,
 * once connected, still wait for the mail timeout.
 */
class PinnedSocketStream extends AbstractStream
{
    private string $url = '';

    private string $host = 'localhost';

    private int $port = 465;

    private ?float $timeout = null;

    private float $connectTimeout = OrganizationMailer::PINNED_SMTP_CONNECT_TIMEOUT;

    private bool $tls = true;

    /** @var array<string, mixed> */
    private array $streamContextOptions = [];

    /** How long replies may take: the mailer's timeout, else PHP's default_socket_timeout. */
    public function setTimeout(float $timeout): static
    {
        $this->timeout = $timeout;

        return $this;
    }

    public function getTimeout(): float
    {
        return $this->timeout ?? (float) ini_get('default_socket_timeout');
    }

    /**
     * How long opening the connection may take, never more than getTimeout()
     * (a getTimeout() of zero or less means no limit on replies; connecting
     * keeps this one).
     */
    public function setConnectTimeout(float $timeout): static
    {
        $this->connectTimeout = $timeout;

        return $this;
    }

    public function getConnectTimeout(): float
    {
        $timeout = $this->getTimeout();

        return $timeout > 0 ? min($this->connectTimeout, $timeout) : $this->connectTimeout;
    }

    /** A literal IPv6 address must be in square brackets. */
    public function setHost(string $host): static
    {
        $this->host = $host;

        return $this;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function setPort(int $port): static
    {
        $this->port = $port;

        return $this;
    }

    public function getPort(): int
    {
        return $this->port;
    }

    /** Start in plain text (STARTTLS may upgrade later) instead of implicit TLS. */
    public function disableTls(): static
    {
        $this->tls = false;

        return $this;
    }

    public function isTLS(): bool
    {
        return $this->tls;
    }

    /** @param array<string, mixed> $options */
    public function setStreamOptions(array $options): static
    {
        $this->streamContextOptions = $options;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getStreamOptions(): array
    {
        return $this->streamContextOptions;
    }

    public function initialize(): void
    {
        $this->url = ($this->tls ? 'ssl://' : '').$this->host.':'.$this->port;

        $options = $this->streamContextOptions;
        // As SocketStream does; STARTTLS uses it as well.
        $options['ssl']['crypto_method'] ??= STREAM_CRYPTO_METHOD_TLS_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT;
        $context = stream_context_create($options);

        set_error_handler(function (int $type, string $message): never {
            throw new TransportException(sprintf('Connection could not be established with host "%s": ', $this->url).$message);
        });

        try {
            $stream = stream_socket_client($this->url, $errno, $errstr, $this->getConnectTimeout(), STREAM_CLIENT_CONNECT, $context);
        } finally {
            restore_error_handler();
        }

        if ($stream === false) {
            throw new TransportException(sprintf('Connection could not be established with host "%s": ', $this->url).$errstr);
        }

        $timeout = $this->getTimeout();
        stream_set_blocking($stream, true);
        stream_set_timeout($stream, (int) $timeout, (int) (($timeout - (int) $timeout) * 1_000_000));

        $this->stream = $stream;
        $this->in = &$this->stream;
        $this->out = &$this->stream;
    }

    public function startTLS(): bool
    {
        set_error_handler(static function (int $type, string $message): never {
            throw new TransportException('Unable to connect with STARTTLS: '.$message);
        });

        try {
            return (bool) stream_socket_enable_crypto($this->stream, true);
        } finally {
            restore_error_handler();
        }
    }

    public function terminate(): void
    {
        if ($this->stream !== null) {
            fclose($this->stream);
        }

        parent::terminate();
    }

    protected function getReadConnectionDescription(): string
    {
        return $this->url;
    }
}
