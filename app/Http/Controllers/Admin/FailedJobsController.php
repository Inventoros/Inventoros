<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Services\SecurityEventLogger;
use App\Http\Controllers\Controller;
use App\Support\FailedJobs;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Failed queue jobs: list, retry and delete. For installation administrators
 * only (the routes use EnsureUpdateAdministrator), because the table holds
 * the jobs of every organization.
 */
class FailedJobsController extends Controller
{
    /** Most jobs one "Retry all" puts back, so the request ends in time. */
    public const RETRY_BATCH = 50;

    /** "Retry all" starts no further job after this long (hosts allow 30 s). */
    private const RETRY_SECONDS = 15;

    /** One retry or delete at a time, so a job is never queued twice. */
    private const LOCK = 'inventoros:failed-jobs';

    /**
     * Longer than a batch takes, and short enough that a request the host
     * killed does not block the page for long.
     */
    private const LOCK_SECONDS = self::RETRY_BATCH * 2;

    private const RETRIED = 'retried';

    private const GONE = 'gone';

    private const FAILED = 'failed';

    public function __construct(
        private readonly FailedJobs $failedJobs,
        private readonly SecurityEventLogger $securityEvents,
    ) {}

    public function index(): Response|RedirectResponse
    {
        $supported = $this->failedJobs->supported();
        $jobs = $supported ? $this->failedJobs->page() : null;

        // Retrying or deleting the last rows of a page leaves it past the end.
        if ($jobs !== null && $jobs->currentPage() > $jobs->lastPage()) {
            return redirect()->route('settings.failed-jobs.index', ['page' => $jobs->lastPage()]);
        }

        return Inertia::render('Settings/FailedJobs', [
            'supported' => $supported,
            'retentionDays' => $this->failedJobs->retentionDays(),
            'jobs' => $jobs,
        ]);
    }

    public function retry(Request $request, string $uuid): RedirectResponse
    {
        return $this->exclusively(function () use ($request, $uuid) {
            $job = $this->failedJobs->find($uuid);

            if ($job === null) {
                return back()->with('error', __('That failed job is no longer in the list.'));
            }

            if (! $job['retryable']) {
                return back()->with('error', $job['reason'] === 'import_upload_gone'
                    ? __('Cannot be retried: a failed import deletes its uploaded file. Import the file again.')
                    : __('This job cannot be retried: its class no longer exists.'));
            }

            return match ($this->requeue($request, $job)) {
                self::RETRIED => back()->with('success', __('The job was put back on the queue.')),
                self::GONE => back()->with('error', __('That failed job is no longer in the list.')),
                default => back()->with('error', __('The job could not be retried. See the application log.')),
            };
        });
    }

    public function retryAll(Request $request): RedirectResponse
    {
        return $this->exclusively(function () use ($request) {
            $retried = 0;
            $failed = 0;
            $stopped = false;
            $deadline = now()->addSeconds(self::RETRY_SECONDS);

            // Only jobs put back count towards the batch, so ones that keep
            // failing do not stop the rest from being reached.
            foreach ($this->failedJobs->retryable() as $job) {
                // One that has gone meanwhile is neither put back nor failed.
                match ($this->requeue($request, $job)) {
                    self::RETRIED => $retried++,
                    self::FAILED => $failed++,
                    self::GONE => null,
                };

                if ($retried >= self::RETRY_BATCH || now()->greaterThanOrEqualTo($deadline)) {
                    $stopped = true;
                    break;
                }
            }

            // A batch that read every job leaves only the ones that failed
            // again. One that stopped early counts what is left, up to a
            // limit: past it the exact number does not matter, and reading
            // every row of a large backlog would outlast the request.
            $remaining = $failed;
            $shown = $failed;

            if ($stopped) {
                $left = $this->failedJobs->retryableCount(FailedJobs::COUNT_LIMIT + 1, FailedJobs::SCAN_LIMIT);
                $remaining = $left['count'];
                // A count cut short by the row limit means "at least". With
                // none found, the admin is not asked to click again.
                $shown = match (true) {
                    $remaining > FailedJobs::COUNT_LIMIT => FailedJobs::COUNT_LIMIT.'+',
                    ! $left['complete'] && $remaining > 0 => $remaining.'+',
                    default => $remaining,
                };
            }

            if ($failed > 0) {
                return back()->with('error', __('Jobs put back on the queue: :count. Jobs that could not be retried: :failed. Retryable jobs left: :remaining. See the application log.', [
                    'count' => $retried,
                    'failed' => $failed,
                    'remaining' => $shown,
                ]));
            }

            if ($remaining > 0) {
                return back()->with('success', __('Jobs put back on the queue: :count. Retryable jobs left: :remaining. Click Retry all again.', [
                    'count' => $retried,
                    'remaining' => $shown,
                ]));
            }

            return back()->with('success', __('Jobs put back on the queue: :count.', ['count' => $retried]));
        });
    }

    public function destroy(Request $request, string $uuid): RedirectResponse
    {
        return $this->exclusively(function () use ($request, $uuid) {
            $job = $this->failedJobs->find($uuid);

            if ($job === null || Artisan::call('queue:forget', ['id' => [$uuid]]) !== 0) {
                return back()->with('error', __('That failed job is no longer in the list.'));
            }

            $this->record($request, SecurityEvent::FAILED_JOB_DELETED, $job);

            return back()->with('success', __('The failed job was deleted.'));
        });
    }

    /**
     * @param  Closure(): RedirectResponse  $action
     */
    private function exclusively(Closure $action): RedirectResponse
    {
        abort_unless($this->failedJobs->supported(), 404);

        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return back()->with('error', __('Another failed job action is still running. Try again in a moment.'));
        }

        try {
            return $action();
        } finally {
            $lock->release();
        }
    }

    /**
     * Put a job back on the queue: RETRIED, GONE when its row was deleted
     * meanwhile, or FAILED (logged).
     *
     * @param  array{uuid: string, name: string|null}  $job
     * @return self::RETRIED|self::GONE|self::FAILED
     */
    private function requeue(Request $request, array $job): string
    {
        try {
            Artisan::call('queue:retry', ['id' => [$job['uuid']]]);

            // The command exits 0 even when the row has gone meanwhile.
            if (str_contains(Artisan::output(), 'Unable to find')) {
                return self::GONE;
            }
        } catch (\Throwable $e) {
            Log::warning('A failed job could not be retried', [
                'job' => $job['name'],
                'uuid' => $job['uuid'],
                'error' => $e->getMessage(),
            ]);

            return self::FAILED;
        }

        $this->record($request, SecurityEvent::FAILED_JOB_RETRIED, $job);

        return self::RETRIED;
    }

    /**
     * @param  array{uuid: string, name: string|null}  $job
     */
    private function record(Request $request, SecurityEvent $event, array $job): void
    {
        $user = $request->user();

        $this->securityEvents->record($event, $user, $user, [
            'job' => $job['name'],
            'uuid' => $job['uuid'],
        ]);
    }
}
