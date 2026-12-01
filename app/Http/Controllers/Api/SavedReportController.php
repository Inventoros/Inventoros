<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Reporting\Models\SavedReport;
use App\Domains\Reporting\Services\ReportDataService;
use App\Domains\Reporting\Services\ReportExporter;
use App\Domains\Reporting\Services\SavedReportRenderer;
use App\Http\Controllers\Api\Concerns\HandlesApiResponses;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SavedReport\StoreSavedReportRequest;
use App\Http\Requests\Api\SavedReport\UpdateSavedReportRequest;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @tags Saved Reports
 */
class SavedReportController extends Controller
{
    use HandlesApiResponses;

    public function __construct(
        private readonly ReportDataService $reportDataService,
        private readonly SavedReportRenderer $renderer,
    ) {}

    /**
     * List accessible reports (own + shared).
     */
    #[QueryParameter('per_page', description: 'Items per page (default: 15, max: 100)', type: 'integer')]
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $reports = SavedReport::accessibleBy($user)
            ->with('creator:id,name')
            ->orderBy('updated_at', 'desc')
            ->orderBy('id', 'desc')
            ->paginate($this->perPage($request))
            ->through(function (SavedReport $report) use ($user) {
                return [
                    'id' => $report->id,
                    'name' => $report->name,
                    'description' => $report->description,
                    'data_source' => $report->data_source,
                    'is_shared' => $report->is_shared,
                    'is_owner' => $report->created_by === $user->id,
                    'creator_name' => $report->creator?->name,
                    'columns_count' => count($report->columns),
                    'filters_count' => $report->filters ? count($report->filters) : 0,
                    'chart_type' => $report->chart_type,
                    'updated_at' => $report->updated_at->toISOString(),
                    'created_at' => $report->created_at->toISOString(),
                ];
            });

        // Same data/links/meta envelope as the other paginated REST lists.
        return JsonResource::collection($reports)->response();
    }

    /**
     * Save a new report configuration.
     *
     * @param  Request  $request  The incoming HTTP request containing report config
     */
    public function store(StoreSavedReportRequest $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validated();

        // Validate the data source
        if (! $this->reportDataService->isValidDataSource($validated['data_source'])) {
            return response()->json([
                'message' => __('Invalid data source.'),
                'error' => 'invalid_data_source',
            ], 422);
        }

        // Validate columns belong to the data source
        $validColumns = $this->reportDataService->getValidColumns($validated['data_source']);
        $invalidColumns = array_diff($validated['columns'], $validColumns);
        if (! empty($invalidColumns)) {
            return response()->json([
                'message' => 'Invalid columns: '.implode(', ', $invalidColumns),
                'error' => 'invalid_columns',
            ], 422);
        }

        $report = SavedReport::create([
            'organization_id' => $user->organization_id,
            'created_by' => $user->id,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'data_source' => $validated['data_source'],
            'columns' => $validated['columns'],
            'filters' => $validated['filters'] ?? null,
            'sort' => $validated['sort'] ?? null,
            'chart_type' => $validated['chart_type'] ?? null,
            'chart_field' => $validated['chart_field'] ?? null,
            'is_shared' => $validated['is_shared'] ?? false,
        ]);

        return response()->json([
            'message' => 'Report created successfully',
            'data' => $report,
        ], 201);
    }

    /**
     * Execute and display a saved report.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  SavedReport  $report  The saved report to execute
     */
    public function show(Request $request, SavedReport $report): JsonResponse
    {
        $user = $request->user();

        if ($report->organization_id !== $user->organization_id) {
            return response()->json([
                'message' => 'Report not found',
                'error' => 'not_found',
            ], 404);
        }

        if ($report->created_by !== $user->id && ! $report->is_shared) {
            return response()->json([
                'message' => 'Report not found',
                'error' => 'not_found',
            ], 404);
        }

        try {
            $data = $this->reportDataService->executeReport(
                $user,
                $report->organization_id,
                $report->data_source,
                $report->columns,
                $report->filters,
                $report->sort
            );
        } catch (AuthorizationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'forbidden',
            ], 403);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to execute report query.',
                'error' => 'query_failed',
            ], 500);
        }

        $dataSources = $this->reportDataService->getAvailableDataSources();
        $sourceConfig = $dataSources[$report->data_source] ?? null;

        $columnLabels = [];
        if ($sourceConfig) {
            foreach ($report->columns as $col) {
                $columnLabels[$col] = $sourceConfig['columns'][$col]['label'] ?? $col;
            }
        }

        return response()->json([
            'data' => [
                'report' => [
                    'id' => $report->id,
                    'name' => $report->name,
                    'description' => $report->description,
                    'data_source' => $report->data_source,
                    'columns' => $report->columns,
                    'filters' => $report->filters,
                    'sort' => $report->sort,
                    'chart_type' => $report->chart_type,
                    'chart_field' => $report->chart_field,
                    'is_shared' => $report->is_shared,
                    'is_owner' => $report->created_by === $user->id,
                    'updated_at' => $report->updated_at->toISOString(),
                ],
                'rows' => $data->values(),
                'total' => $data->count(),
                'column_labels' => $columnLabels,
            ],
        ]);
    }

    /**
     * Update a saved report configuration.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  SavedReport  $report  The saved report to update
     */
    public function update(UpdateSavedReportRequest $request, SavedReport $report): JsonResponse
    {
        $user = $request->user();

        if ($report->organization_id !== $user->organization_id || $report->created_by !== $user->id) {
            return response()->json([
                'message' => 'Report not found',
                'error' => 'not_found',
            ], 404);
        }

        $validated = $request->validated();

        $dataSource = $validated['data_source'] ?? $report->data_source;

        if (isset($validated['data_source']) && ! $this->reportDataService->isValidDataSource($dataSource)) {
            return response()->json([
                'message' => __('Invalid data source.'),
                'error' => 'invalid_data_source',
            ], 422);
        }

        if (isset($validated['columns'])) {
            $validColumns = $this->reportDataService->getValidColumns($dataSource);
            $invalidColumns = array_diff($validated['columns'], $validColumns);
            if (! empty($invalidColumns)) {
                return response()->json([
                    'message' => 'Invalid columns: '.implode(', ', $invalidColumns),
                    'error' => 'invalid_columns',
                ], 422);
            }
        }

        $report->update(array_filter([
            'name' => $validated['name'] ?? null,
            'description' => array_key_exists('description', $validated) ? $validated['description'] : null,
            'data_source' => $validated['data_source'] ?? null,
            'columns' => $validated['columns'] ?? null,
            'filters' => array_key_exists('filters', $validated) ? $validated['filters'] : null,
            'sort' => array_key_exists('sort', $validated) ? $validated['sort'] : null,
            'chart_type' => array_key_exists('chart_type', $validated) ? $validated['chart_type'] : null,
            'chart_field' => array_key_exists('chart_field', $validated) ? $validated['chart_field'] : null,
            'is_shared' => $validated['is_shared'] ?? null,
        ], fn ($v) => $v !== null));

        return response()->json([
            'message' => 'Report updated successfully',
            'data' => $report->fresh(),
        ]);
    }

    /**
     * Delete a saved report.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  SavedReport  $report  The saved report to delete
     */
    public function destroy(Request $request, SavedReport $report): JsonResponse
    {
        $user = $request->user();

        if ($report->organization_id !== $user->organization_id || $report->created_by !== $user->id) {
            return response()->json([
                'message' => 'Report not found',
                'error' => 'not_found',
            ], 404);
        }

        $report->delete();

        return response()->json([
            'message' => 'Report deleted successfully',
        ]);
    }

    /**
     * Export a saved report as CSV (default), XLSX or PDF (?format=).
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  SavedReport  $report  The saved report to export
     */
    #[QueryParameter('format', description: 'Export format: csv (default), xlsx or pdf', type: 'string')]
    public function export(Request $request, SavedReport $report): StreamedResponse|JsonResponse
    {
        $user = $request->user();

        if ($report->organization_id !== $user->organization_id) {
            return response()->json([
                'message' => 'Report not found',
                'error' => 'not_found',
            ], 404);
        }

        if ($report->created_by !== $user->id && ! $report->is_shared) {
            return response()->json([
                'message' => 'Report not found',
                'error' => 'not_found',
            ], 404);
        }

        $format = (string) $request->query('format', 'csv');
        if (! ReportExporter::isValidFormat($format)) {
            return response()->json([
                'message' => 'Unsupported export format. Use one of: '.implode(', ', ReportExporter::FORMATS).'.',
                'error' => 'invalid_format',
            ], 422);
        }

        // Same renderer as the web download and scheduled delivery: the rows
        // are produced for the requesting user, so the per-source permission
        // is re-checked, and CSV/XLSX cells are neutralised against formula
        // injection.
        try {
            $rendered = $this->renderer->render($report, $user, $format);
        } catch (AuthorizationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'forbidden',
            ], 403);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to execute report query.',
                'error' => 'query_failed',
            ], 500);
        }

        // The name reduced to a slug, as the web export does: "/" or "\" in
        // a filename makes the download fail.
        $filename = (Str::slug($report->name, '_') ?: 'report').'_'.now()->format('Y-m-d').'.'.$format;

        return response()->streamDownload(function () use ($rendered): void {
            echo $rendered->content;
        }, $filename, [
            'Content-Type' => $rendered->mimeType,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
