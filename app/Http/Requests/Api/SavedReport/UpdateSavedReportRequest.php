<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\SavedReport;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates a saved report update via the REST API. Rules unchanged from
 * Api\SavedReportController::update (name/data_source/columns are `sometimes`).
 */
final class UpdateSavedReportRequest extends FormRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'data_source' => ['sometimes', 'string', 'max:50'],
            // A new data source needs its own columns: the old ones would
            // be kept and the report would fail to run.
            'columns' => ['required_with:data_source', 'array', 'min:1', 'max:100'],
            'columns.*' => ['string', 'max:100'],
            'filters' => ['nullable', 'array', 'max:50'],
            'filters.*.field' => ['required_with:filters', 'string', 'max:100'],
            'filters.*.operator' => ['required_with:filters', 'string', 'max:20'],
            'filters.*.value' => ['nullable', 'string', 'max:500'],
            'sort' => ['nullable', 'array'],
            'sort.field' => ['required_with:sort', 'string', 'max:100'],
            'sort.direction' => ['required_with:sort', 'string', 'in:asc,desc'],
            'chart_type' => ['nullable', 'string', 'in:bar,line,pie'],
            'chart_field' => ['nullable', 'string', 'max:100'],
            'is_shared' => ['nullable', 'boolean'],
        ];
    }
}
