<?php

declare(strict_types=1);

namespace App\Mail\Concerns;

/**
 * Queued mail survives a transient SMTP failure whatever flags the worker was
 * started with: three attempts, waiting 1, 5 and 15 minutes between them.
 */
trait RetriesQueuedDelivery
{
    public int $tries = 3;

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300, 900];
    }
}
