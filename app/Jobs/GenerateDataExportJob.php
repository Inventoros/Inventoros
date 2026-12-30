<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Reporting\Exports\ExportFactory;
use App\Domains\Reporting\Exports\StreamingXlsxWriter;
use App\Domains\Reporting\Models\DataExport;
use App\Models\Scopes\OrganizationScope;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Generates a large export file off the web request and notifies the user.
 *
 * Dispatched by ImportExportController when an export exceeds the synchronous
 * row limit. The work — querying and writing the spreadsheet — runs here on the
 * queue instead of in the request lifecycle, so an arbitrarily large export can
 * no longer time out the HTTP request or exhaust request memory. Rows are
 * written to the file as they are read (StreamingXlsxWriter), so the worker's
 * memory does not grow with the export either.
 */
final class GenerateDataExportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 600;

    // A run that times out or throws is reported at once: trying it again
    // takes another ten minutes and ends the same way.
    public bool $failOnTimeout = true;

    public int $maxExceptions = 1;

    public function __construct(public int $exportId) {}

    public function handle(): void
    {
        // No authenticated user on the queue, so the organization scope is a
        // no-op here; opt out explicitly to make the cross-context intent clear.
        $export = DataExport::withoutGlobalScope(OrganizationScope::class)->findOrFail($this->exportId);

        // Still "processing" on a later attempt: the worker was killed, most
        // likely out of memory. That is not an exception, so maxExceptions
        // never counts it.
        if ($this->attempts() > 1 && $export->status === 'processing') {
            $this->fail(new RuntimeException(__('The export ran out of memory or was stopped before it finished.')));

            return;
        }

        $export->update(['status' => 'processing', 'completed_at' => null, 'error' => null]);

        $writer = ExportFactory::make($export->type, $export->organization_id, $export->filters ?? []);

        if (app(StreamingXlsxWriter::class)->store($writer, $export->path, $export->disk) === false) {
            throw new RuntimeException('The export file could not be stored.');
        }

        $export->update([
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        NotificationService::createExportReadyNotification($export);
    }

    public function failed(Throwable $exception): void
    {
        $export = DataExport::withoutGlobalScope(OrganizationScope::class)->find($this->exportId);

        if ($export === null) {
            return;
        }

        $export->update([
            'status' => 'failed',
            'error' => Str::limit($exception->getMessage(), 500),
        ]);

        NotificationService::createExportFailedNotification($export);
    }
}
