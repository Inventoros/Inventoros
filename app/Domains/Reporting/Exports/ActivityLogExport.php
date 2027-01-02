<?php

declare(strict_types=1);

namespace App\Domains\Reporting\Exports;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Support\OrganizationCalendar;
use App\Domains\Platform\Models\ActivityLog;
use Generator;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Export class for generating activity log data Excel/CSV files.
 *
 * Handles exporting activity log data with optional filtering by date range, user, and action type.
 */
final class ActivityLogExport implements FromGenerator, WithHeadings, WithMapping, WithStyles
{
    /**
     * The organization ID to filter activity logs by.
     *
     * @var int
     */
    protected $organizationId;

    /**
     * Filters to apply to the export query.
     *
     * @var array
     */
    protected $filters;

    /**
     * Create a new export instance.
     *
     * @param int $organizationId The organization to export activity logs from
     * @param array $filters Optional filters (date_from, date_to, user_id, action, category)
     */
    public function __construct(int $organizationId, array $filters = [])
    {
        $this->organizationId = $organizationId;
        $this->filters = $filters;
    }

    /**
     * Query for activity logs to export.
     */
    public function query(): \Illuminate\Database\Eloquent\Builder
    {
        $query = ActivityLog::query()
            ->with('user')
            ->forOrganization($this->organizationId);

        // A day is the organization's day, midnight to midnight in its time zone.
        $organization = Organization::find($this->organizationId);
        $query
            ->when(OrganizationCalendar::startOfDay($organization, $this->filters['date_from'] ?? null), fn ($q, $from) => $q->where('created_at', '>=', $from))
            ->when(OrganizationCalendar::endOfDay($organization, $this->filters['date_to'] ?? null), fn ($q, $to) => $q->where('created_at', '<=', $to));

        if (!empty($this->filters['user_id'])) {
            $query->where('user_id', $this->filters['user_id']);
        }

        if (!empty($this->filters['action'])) {
            $query->where('action', $this->filters['action']);
        }

        if (!empty($this->filters['category'])) {
            $query->where('category', $this->filters['category']);
        }

        // Pages continue after the last entry read, so the order ends in the
        // id and uses columns that do not change once an entry exists: then
        // entries written during an export cannot make it skip or repeat one.
        return $query->orderBy('created_at', 'desc')->orderBy('id', 'desc');
    }

    /**
     * The entries to export, read a page at a time by key. Laravel Excel
     * would page the query by offset.
     *
     * @return Generator<int, ActivityLog>
     */
    public function generator(): Generator
    {
        return KeysetPager::rows($this->query(), (int) config('excel.exports.chunk_size', 1000));
    }

    /**
     * Define the column headings.
     */
    public function headings(): array
    {
        return [
            'Date',
            'User',
            'Action',
            'Description',
            'Subject Type',
            'Subject ID',
            'Changes',
        ];
    }

    /**
     * Map each activity log to the export format.
     */
    public function map($activityLog): array
    {
        $changes = '';
        if ($activityLog->properties) {
            $changesArray = $activityLog->changes;
            if (!empty($changesArray)) {
                $parts = [];
                foreach ($changesArray as $key => $value) {
                    if (isset($value['old'], $value['new'])) {
                        $parts[] = "{$key}: {$value['old']} -> {$value['new']}";
                    } else {
                        $parts[] = "{$key}: " . json_encode($value);
                    }
                }
                $changes = implode('; ', $parts);
            }
        }

        // Extract short class name from fully qualified subject_type
        $subjectType = $activityLog->subject_type
            ? class_basename($activityLog->subject_type)
            : '';

        return \App\Support\SpreadsheetSafety::neutraliseRow([
            $activityLog->created_at->format('Y-m-d H:i:s'),
            $activityLog->user ? $activityLog->user->name : 'System',
            $activityLog->action,
            $activityLog->description,
            $subjectType,
            $activityLog->subject_id,
            $changes,
        ]);
    }

    /**
     * Style the worksheet.
     */
    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}
