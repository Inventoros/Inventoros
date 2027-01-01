<?php

declare(strict_types=1);

namespace App\Http\Requests\StockAudit;

use App\Domains\Stock\Models\StockAudit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a stock audit edit (web surface; draft audits only, the status
 * guard stays in the controller). The location must be a live location of
 * the user's organization.
 */
final class UpdateStockAuditRequest extends FormRequest
{
    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        $location = Rule::exists('product_locations', 'id')->where('organization_id', $this->user()->organization_id);
        $audit = $this->route('stockAudit');
        // The draft's own location may have been archived since: keeping it
        // is allowed, moving the draft to an archived location is not.
        if (! $audit instanceof StockAudit || (int) $this->input('warehouse_location_id') !== (int) $audit->warehouse_location_id) {
            $location->whereNull('deleted_at');
        }

        return [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'audit_type' => 'required|in:full,cycle,spot',
            'warehouse_location_id' => ['nullable', 'integer', $location],
            'notes' => 'nullable|string|max:2000',
            'require_variance_approval' => ['sometimes', 'boolean'],
        ];
    }
}
