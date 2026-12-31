<?php

declare(strict_types=1);

namespace App\Http\Requests\StockAudit;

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
        return [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'audit_type' => 'required|in:full,cycle,spot',
            'warehouse_location_id' => ['nullable', 'integer', Rule::exists('product_locations', 'id')->where('organization_id', $this->user()->organization_id)->whereNull('deleted_at')],
            'notes' => 'nullable|string|max:2000',
            'require_variance_approval' => ['sometimes', 'boolean'],
        ];
    }
}
