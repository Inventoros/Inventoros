<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Services;

use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/**
 * An SMTP connection to one checked address of an organization's mail host
 * (see OrganizationMailer). It records whether the server greeted, so
 * PinnedSmtpTransport tries the next address only when this one could not
 * be reached or did not greet, never once a session has begun.
 */
class PinnedEsmtpTransport extends EsmtpTransport
{
    private bool $greeted = false;

    public function start(): void
    {
        // start() throws only while opening a new connection; an open one
        // returns at once. Either way the flag describes this call.
        $this->greeted = false;

        parent::start();
    }

    /**
     * The first command (EHLO) is sent only after the server greeted with
     * 220, so from here on a failure is not a connection failure.
     */
    public function executeCommand(string $command, array $codes): string
    {
        $this->greeted = true;

        return parent::executeCommand($command, $codes);
    }

    /** Whether the server greeted during the last start(). */
    public function greeted(): bool
    {
        return $this->greeted;
    }

    /** As SmtpTransport names a SocketStream connection, for logs. */
    public function __toString(): string
    {
        $stream = $this->getStream();
        if (! $stream instanceof PinnedSocketStream) {
            return parent::__toString();
        }

        $tls = $stream->isTLS();
        $name = sprintf('smtp%s://%s', $tls ? 's' : '', $stream->getHost());
        $port = $stream->getPort();

        return $port === 25 || ($tls && $port === 465) ? $name : $name.':'.$port;
    }
}
