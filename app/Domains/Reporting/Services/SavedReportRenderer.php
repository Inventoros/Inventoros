<?php

declare(strict_types=1);

namespace App\Domains\Reporting\Services;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Support\OrganizationCalendar;
use App\Domains\Reporting\Models\SavedReport;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

/**
 * Runs a saved (builder) report as a given user and renders it in one export
 * format. Shared by the download route and by scheduled delivery, so both
 * enforce the same per-source permission check through
 * ReportDataService::executeReport for the user the report runs as.
 */
class SavedReportRenderer
{
    public function __construct(
        private readonly ReportDataService $reportData,
        private readonly ReportExporter $exporter,
    ) {}

    /**
     * @throws AuthorizationException When $user may not read the report's data source.
     */
    public function render(SavedReport $report, User $user, string $format): RenderedReport
    {
        $data = $this->reportData->executeReport(
            $user,
            $report->organization_id,
            $report->data_source,
            $report->columns,
            $report->filters,
            $report->sort
        );

        $source = $this->reportData->getAvailableDataSources()[$report->data_source] ?? ['label' => $report->data_source, 'columns' => []];

        // A file has no currency symbols, so the currency of per-row amounts
        // goes in its own column, after the saved ones so theirs do not move.
        $columns = [...$report->columns, ...$this->reportData->rowCurrencyColumns($report->data_source, $report->columns)];

        $headers = [];
        foreach ($columns as $column) {
            $headers[] = $source['columns'][$column]['label'] ?? $column;
        }

        $rows = [];
        foreach ($data as $row) {
            $cells = [];
            foreach ($columns as $column) {
                $cells[] = $this->cell($row->$column ?? null, $source['columns'][$column]['type'] ?? 'string');
            }
            $rows[] = $cells;
        }

        // Dated on the report's organization's clock, also when it is
        // rendered for a schedule with nobody signed in.
        $exporter = $this->exporter->inTimezone(OrganizationCalendar::timezone(Organization::query()->withoutGlobalScopes()->find($report->organization_id)));

        return $exporter->render($format, $report->name, $headers, $rows, [
            'Data source: '.($source['label'] ?? $report->data_source).'. '.count($rows).' rows.',
        ]);
    }

    /**
     * The download name of a saved report: its name reduced to a slug ("/"
     * or "\" in a filename makes the download fail) and the organization's
     * day, the same for the web and API downloads.
     */
    public function downloadFilename(SavedReport $report, string $format): string
    {
        $day = OrganizationCalendar::today(Organization::query()->withoutGlobalScopes()->find($report->organization_id));

        return (Str::slug($report->name, '_') ?: 'report').'_'.$day->format('Y-m-d').'.'.$format;
    }

    /**
     * Database drivers return numeric columns as strings; hand them to the
     * exporter as real numbers so XLSX cells stay summable. Everything else is
     * text and gets the exporter's formula neutralisation.
     */
    private function cell(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return '';
        }

        if (in_array($type, ['number', 'currency'], true) && is_numeric($value)) {
            return str_contains((string) $value, '.') || $type === 'currency' ? (float) $value : (int) $value;
        }

        return is_scalar($value) ? $value : (string) json_encode($value);
    }
}
