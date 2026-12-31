<?php

declare(strict_types=1);

namespace App\Http\Requests\StockTransfer;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a new stock transfer (web surface). Locations, products and
 * variants must be live records of the user's organization.
 */
final class StoreStockTransferRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $organizationId = $this->user()->organization_id;
        // Live rows of the user's organization only.
        $exists = fn (string $table) => Rule::exists($table, 'id')->where('organization_id', $organizationId)->whereNull('deleted_at');

        return [
            'from_location_id' => ['required', 'integer', $exists('product_locations')],
            'to_location_id' => [
                'required',
                'integer',
                $exists('product_locations'),
                'different:from_location_id',
            ],
            'notes' => 'nullable|string|max:1000',
            'shipping_method' => 'nullable|string|max:255',
            'tracking_number' => 'nullable|string|max:255',
            'estimated_arrival' => 'nullable|date',
            'items' => 'required|array|min:1',
            'items.*.product_id' => ['required', 'integer', $exists('products')],
            'items.*.product_variant_id' => ['nullable', 'integer', $exists('product_variants')],
            'items.*.quantity' => 'required|integer|min:1|max:2147483647',
            'items.*.notes' => 'nullable|string|max:500',
        ];
    }
}
