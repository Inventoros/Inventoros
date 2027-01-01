<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\ProductLocation;

use App\Domains\Stock\Models\ProductLocation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a product location update via the REST API. Rules unchanged from
 * Api\ProductLocationController::update (name is `sometimes`).
 */
final class UpdateProductLocationRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $location = $this->route('location');
        // A code kept unchanged is not checked again: a location saved before
        // codes were unique can still be renamed or moved.
        $keepsCode = $location instanceof ProductLocation && $this->input('code') === $location->code;

        return [
            'name' => ['sometimes', 'string', 'max:255'],
            // Scans and imports find a location by its code, as on the web form.
            'code' => ['nullable', 'string', 'max:255', ...($keepsCode ? [] : [Rule::unique('product_locations', 'code')->where('organization_id', $this->user()->organization_id)->whereNull('deleted_at')->ignore($location)])],
            'description' => ['nullable', 'string'],
            'aisle' => ['nullable', 'string', 'max:255'],
            'shelf' => ['nullable', 'string', 'max:255'],
            'bin' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
            'capacity' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            // Optional: the warehouse this location belongs to (same org).
            'warehouse_id' => ['nullable', 'integer', Rule::exists('warehouses', 'id')->where('organization_id', $this->user()->organization_id)->whereNull('deleted_at')],
        ];
    }
}
