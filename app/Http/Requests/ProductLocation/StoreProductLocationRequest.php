<?php

declare(strict_types=1);

namespace App\Http\Requests\ProductLocation;

use App\Domains\Stock\Models\Warehouse;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a new product location (web surface). Rules unchanged from the
 * previous inline validation in Inventory\ProductLocationController::store,
 * including the org-ownership check on the optional warehouse_id.
 */
final class StoreProductLocationRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $organizationId = $this->user()->organization_id;

        return [
            'name' => 'required|string|max:255',
            // Scans and imports find a location by its code.
            'code' => ['required', 'string', 'max:50', Rule::unique('product_locations', 'code')->where('organization_id', $organizationId)->whereNull('deleted_at')],
            'description' => 'nullable|string',
            'is_active' => 'boolean',
            'capacity' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'warehouse_id' => [
                'nullable',
                'exists:warehouses,id',
                function ($attribute, $value, $fail) use ($organizationId) {
                    if ($value && ! Warehouse::where('id', $value)->where('organization_id', $organizationId)->exists()) {
                        $fail('The selected warehouse does not belong to your organization.');
                    }
                },
            ],
        ];
    }
}
