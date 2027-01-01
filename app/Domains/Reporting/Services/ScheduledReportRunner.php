<?php

declare(strict_types=1);

namespace App\Domains\Reporting\Services;

use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\ActiveOrganization;
use App\Domains\Organizations\Services\OrganizationMailer;
use App\Domains\Reporting\Models\ReportSchedule;
use App\Domains\Reporting\Models\SavedReport;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Jobs\DeliverScheduledReportJob;
use App\Mail\ScheduledReportEmail;
use App\Models\Scopes\OrganizationScope;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Sends the saved reports whose schedule is due.
 *
 * Each due schedule is first CLAIMED by moving next_run_at forward with a
 * compare-and-set update, so overlapping scheduler runs (or several app
 * servers) never send the same slot twice, and a schedule that is skipped or
 * fails waits for its next slot instead of retrying every tick.
 *
 * The report is generated as the saved report's OWNER. At send time the owner
 * must still belong to the schedule's organization and still hold
 * view_reports and the data source's own view permission (re-checked again
 * by ReportDataService::executeReport when it renders). If any check fails
 * the delivery is skipped and logged. Recipients are re-filtered to current
 * members of the organization who may still see the report, so someone who
 * has left or lost access stops receiving it.
 *
 * The report itself is generated inside DeliverScheduledReportJob and mailed
 * from there, so its contents are never serialized into the jobs (or
 * failed_jobs) table: the queued payload carries only ids and addresses.
 */
class ScheduledReportRunner
{
    public function __construct(private readonly SavedReportRenderer $renderer) {}

    /**
     * @return array{due: int, sent: int, skipped: int, failed: int}
     */
    public function runDue(CarbonInterface $now): array
    {
        $stats = ['due' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0];

        ReportSchedule::query()
            ->withoutGlobalScope(OrganizationScope::class)
            ->where('is_active', true)
            ->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', $now)
            ->chunkById(100, function ($schedules) use ($now, &$stats) {
                foreach ($schedules as $schedule) {
                    if (! $this->claim($schedule, $now)) {
                        continue;
                    }

                    $stats['due']++;
                    $stats[$this->send($schedule)]++;
                }
            });

        return $stats;
    }

    /**
     * Move next_run_at to the following slot, but only if no other run has
     * moved it since this one read it.
     */
    private function claim(ReportSchedule $schedule, CarbonInterface $now): bool
    {
        return ReportSchedule::query()
            ->withoutGlobalScope(OrganizationScope::class)
            ->whereKey($schedule->id)
            ->where('next_run_at', $schedule->getRawOriginal('next_run_at'))
            ->update([
                'next_run_at' => $schedule->computeNextRunAt($now),
                'last_run_at' => $now,
            ]) === 1;
    }

    /**
     * Check the schedule can go out and queue its delivery. 'sent' means the
     * delivery job was queued; the job records 'failed' or 'skipped' itself
     * if rendering or mailing then fails.
     *
     * @return 'sent'|'skipped'|'failed'
     */
    public function send(ReportSchedule $schedule): string
    {
        [$report, $owner, $skip] = $this->resolveOwner($schedule);
        if ($skip !== null) {
            return $this->record($schedule, $skip);
        }

        $recipients = $this->currentRecipients($schedule, $report, $owner);
        if ($recipients === []) {
            return $this->record($schedule, $this->skip($schedule, 'no_recipients'));
        }

        $this->record($schedule, 'sent');
        DeliverScheduledReportJob::dispatch($schedule->id, $recipients);

        return 'sent';
    }

    /**
     * Generate the report and mail it to $recipients. Runs in the queue
     * worker (DeliverScheduledReportJob); the rendered file only ever lives
     * in memory here and in the synchronously sent mail.
     *
     * @param  array<int, string>  $recipients
     * @return 'sent'|'skipped'|'failed'
     */
    public function deliver(int $scheduleId, array $recipients): string
    {
        $schedule = ReportSchedule::query()->withoutGlobalScope(OrganizationScope::class)->find($scheduleId);
        if ($schedule === null) {
            return 'skipped';
        }

        if (! $schedule->is_active) {
            return $this->record($schedule, $this->skip($schedule, 'schedule_paused'));
        }

        [$report, $owner, $skip] = $this->resolveOwner($schedule);
        if ($skip !== null) {
            return $this->record($schedule, $skip);
        }

        // A queued address is not lasting authorization: the schedule,
        // membership, email or permissions may have changed while waiting.
        // Intersect so newly added recipients also wait for the next run.
        $recipients = array_values(array_intersect(
            $this->currentRecipients($schedule, $report, $owner),
            $recipients,
        ));
        if ($recipients === []) {
            return $this->record($schedule, $this->skip($schedule, 'no_recipients'));
        }

        try {
            $rendered = $this->renderer->render($report, $owner, $schedule->format);
        } catch (AuthorizationException $e) {
            return $this->record($schedule, $this->skip($schedule, 'permission_revoked', ['data_source' => $report->data_source]));
        } catch (\Throwable $e) {
            Log::error('Scheduled report failed to render', [
                'schedule_id' => $schedule->id,
                'saved_report_id' => $schedule->saved_report_id,
                'organization_id' => $schedule->organization_id,
                'error' => $e->getMessage(),
            ]);

            return $this->record($schedule, 'failed');
        }

        // The organization's mailer must be named here: Mail::to() is bound to
        // the system mailer, and the mailable's own choice in build() does not
        // change that. Null (nothing configured) is the system mailer.
        try {
            $mailer = OrganizationMailer::for((int) $schedule->organization_id);
        } catch (\Throwable $e) {
            $this->logMailFailure($schedule, $e);

            return $this->record($schedule, 'failed');
        }

        $status = 'sent';
        foreach ($recipients as $email) {
            try {
                // send(), not queue(): the attachment must not be serialized.
                Mail::mailer($mailer)->to($email)->send(new ScheduledReportEmail(
                    (int) $schedule->organization_id,
                    $report->name,
                    $schedule->frequency,
                    $rendered->filename,
                    $rendered->mimeType,
                    $rendered->content,
                ));
            } catch (\Throwable $e) {
                $status = 'failed';
                $this->logMailFailure($schedule, $e);
            }
        }

        return $this->record($schedule, $status);
    }

    private function logMailFailure(ReportSchedule $schedule, \Throwable $e): void
    {
        Log::error('Scheduled report could not be mailed', [
            'schedule_id' => $schedule->id,
            'organization_id' => $schedule->organization_id,
            'error' => $e->getMessage(),
        ]);
    }

    /**
     * The saved report and its owner, or the skip status when the owner can
     * no longer run it.
     *
     * @return array{0: SavedReport|null, 1: User|null, 2: 'skipped'|null}
     */
    private function resolveOwner(ReportSchedule $schedule): array
    {
        $report = $schedule->savedReport()->withoutGlobalScope(OrganizationScope::class)->first();
        // The owner working in the schedule's organization (not necessarily
        // their home one), or null once they are no longer a member of it.
        $owner = $report !== null
            ? app(ActiveOrganization::class)->userIn((int) $report->created_by, (int) $schedule->organization_id)
            : null;

        if ($report === null || $owner === null
            || (int) $report->organization_id !== (int) $schedule->organization_id
            || (int) $owner->organization_id !== (int) $schedule->organization_id) {
            return [$report, $owner, $this->skip($schedule, 'owner_unavailable')];
        }

        if (! $owner->hasPermission(Permission::VIEW_REPORTS)) {
            return [$report, $owner, $this->skip($schedule, 'permission_revoked', ['permission' => Permission::VIEW_REPORTS->value])];
        }

        if (! $owner->hasAllPermissions(ReportDataService::viewPermissionsFor((string) $report->data_source))) {
            return [$report, $owner, $this->skip($schedule, 'permission_revoked', ['data_source' => $report->data_source])];
        }

        return [$report, $owner, null];
    }

    /**
     * @param  'sent'|'skipped'|'failed'  $status
     * @return 'sent'|'skipped'|'failed'
     */
    private function record(ReportSchedule $schedule, string $status): string
    {
        ReportSchedule::query()
            ->withoutGlobalScope(OrganizationScope::class)
            ->whereKey($schedule->id)
            ->update(['last_status' => $status]);

        return $status;
    }

    /**
     * The schedule's recipients that are still users of its organization and
     * may themselves see the report (view_reports plus the data source's view
     * permission), matched case-insensitively and returned as the stored
     * user email. Movement and order report recipients (and those of a
     * customers report with order counts) must also cover the owner's
     * warehouse access: the attachment is generated with the owner's scope.
     *
     * @return array<int, string>
     */
    private function currentRecipients(ReportSchedule $schedule, SavedReport $report, User $owner): array
    {
        $dataSource = $report->data_source;
        $required = ReportDataService::viewPermissionsFor($dataSource);

        $wanted = array_values(array_unique(array_map(
            fn ($email) => mb_strtolower(trim((string) $email)),
            $schedule->recipients ?? []
        )));

        if ($wanted === []) {
            return [];
        }

        // Members of the schedule's organization, at their current address,
        // who may see the report there.
        $members = app(ActiveOrganization::class)
            ->membersIn((int) $schedule->organization_id, $required, fn ($query) => $query->whereIn(DB::raw('LOWER(email)'), $wanted));

        if (in_array($dataSource, ['stock_adjustments', 'orders'], true)
            || ($dataSource === 'customers' && ReportDataService::countsOrders($report->columns ?? [], $report->filters, $report->sort))) {
            // The attachment is rendered once with the owner's access. A
            // recipient must cover that whole scope; otherwise an org-wide
            // owner could email another warehouse's movements or orders to them.
            $access = app(WarehouseAccessService::class);
            $ownerIds = $access->accessibleWarehouseIds($owner);
            $members = $members->filter(function (User $recipient) use ($access, $ownerIds): bool {
                $recipientIds = $access->accessibleWarehouseIds($recipient);

                return $recipientIds === null
                    || ($ownerIds !== null && array_diff($ownerIds, $recipientIds) === []);
            });
        }

        return $members
            ->sortBy('id')
            ->pluck('email')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $context
     * @return 'skipped'
     */
    private function skip(ReportSchedule $schedule, string $reason, array $context = []): string
    {
        Log::warning('Scheduled report skipped', $context + [
            'reason' => $reason,
            'schedule_id' => $schedule->id,
            'saved_report_id' => $schedule->saved_report_id,
            'organization_id' => $schedule->organization_id,
        ]);

        return 'skipped';
    }
}
