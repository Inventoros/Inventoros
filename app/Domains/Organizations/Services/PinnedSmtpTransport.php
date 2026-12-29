<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Services;

use Illuminate\Support\Facades\Log;
use LogicException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Sends through the first of an organization's checked SMTP addresses that
 * answers (see OrganizationMailer). RFC 5321 asks a client to try the next
 * address of a host when one cannot be reached.
 *
 * Every address here passed the host check, and the name is never looked
 * up again, so a fallback cannot reach an address the check did not see.
 * The next address is tried only when a connection could not be opened or
 * the server did not greet. Once a server has greeted, a failure is final:
 * it may already have accepted the message, and sending it again elsewhere
 * would deliver it twice.
 */
final class PinnedSmtpTransport implements TransportInterface
{
    /** The address to try first: the last one that answered. */
    private int $current = 0;

    /**
     * @param  non-empty-list<PinnedEsmtpTransport>  $transports  one per checked address, in the order to try
     * @param  string  $host  the configured host name, for the log
     */
    public function __construct(
        private readonly array $transports,
        private readonly string $host,
    ) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $count = count($this->transports);

        for ($attempt = 0; $attempt < $count; $attempt++) {
            $index = ($this->current + $attempt) % $count;
            $transport = $this->transports[$index];

            try {
                $transport->start();
            } catch (TransportExceptionInterface $e) {
                if ($transport->greeted() || $attempt === $count - 1) {
                    throw $e;
                }

                Log::warning('Organization SMTP address did not answer; trying the next checked address', [
                    'host' => $this->host,
                    'address' => (string) $transport,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            $this->current = $index;

            return $transport->send($message, $envelope);
        }

        throw new LogicException('An organization SMTP transport needs at least one address.');
    }

    /**
     * One connection per checked address, IPv4 first.
     *
     * @return non-empty-list<PinnedEsmtpTransport>
     */
    public function transports(): array
    {
        return $this->transports;
    }

    public function __toString(): string
    {
        return implode(', ', array_map(static fn (PinnedEsmtpTransport $transport): string => (string) $transport, $this->transports));
    }
}
