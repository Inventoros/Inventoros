<?php

declare(strict_types=1);

namespace App\Services\Update;

use RuntimeException;

/**
 * Background jobs were still running when an update or restore had waited
 * update.drain_seconds for them (see BackgroundWork). Nothing was changed.
 */
final class BackgroundJobsRunningException extends RuntimeException
{
    public function __construct(public readonly int $jobs)
    {
        parent::__construct(trans_choice(':count background job is still running; try again in a few minutes.|:count background jobs are still running; try again in a few minutes.', $jobs, ['count' => $jobs]));
    }
}
