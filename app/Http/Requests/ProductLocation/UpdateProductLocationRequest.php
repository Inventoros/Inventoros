<?php

declare(strict_types=1);

namespace App\Http\Requests\ProductLocation;

use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\Warehouse;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a product location edit (web surface). Rules unchanged from the
 * previous inline validation in Inventory\ProductLocationController::update,
 * including the org-ownership check on the optional warehouse_id.
 */
final class UpdateProductLocationRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $organizationId = $this->user()->organization_id;
        $location = $this->route('location');
        // A code kept unchanged is not checked again: a location saved before
        // codes were unique can still be renamed or moved.
        $keepsCode = $location instanceof ProductLocation && $this->input('code') === $location->code;

        return [
            'name' => 'required|string|max:255',
            // Scans and imports find a location by its code.
            'code' => ['required', 'string', 'max:50', ...($keepsCode ? [] : [Rule::unique('product_locations', 'code')->where('organization_id', $organizationId)->whereNull('deleted_at')->ignore($location)])],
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
