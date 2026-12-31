<?php

declare(strict_types=1);

namespace App\Http\Requests\Product;

use App\Domains\Catalog\Enums\BarcodeType;
use App\Domains\Catalog\Rules\BarcodeMatchesType;
use App\Domains\Stock\Rules\AccessibleProductLocation;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Requests\Concerns\ValidatesProductSuppliers;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a new product created through the web (Inertia) surface.
 *
 * Rules are unchanged from the previous inline validation in
 * Inventory\ProductController::store, including the
 * `product_store_validation_rules` plugin filter so plugins can still adjust
 * the ruleset.
 */
final class StoreProductRequest extends FormRequest
{
    use ValidatesProductSuppliers;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $organizationId = $this->user()->organization_id;

        // Hook: Modify validation rules before validation
        return apply_filters('product_store_validation_rules', [
            'type' => 'sometimes|string|in:standard,kit,assembly',
            'sku' => ['required', 'string', 'max:255', Rule::unique('products', 'sku')->where('organization_id', $organizationId)],
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            // Money columns are decimal(10, 2) and counts 32-bit integers:
            // larger values are a database error on MySQL and PostgreSQL.
            'price' => 'required|numeric|min:0|max:99999999.99',
            'purchase_price' => 'nullable|numeric|min:0|max:99999999.99',
            // Percent the product is sold at; the price stays net of it.
            'tax_rate' => 'nullable|numeric|decimal:0,3|min:0|max:100',
            'currency' => 'required|string|max:3',
            'price_in_currencies' => 'nullable|array',
            'price_in_currencies.*.currency' => 'required|string|max:3',
            'price_in_currencies.*.price' => 'required|numeric|min:0|max:99999999.99',
            'stock' => 'required|integer|min:0|max:2147483647',
            'min_stock' => 'required|integer|min:0|max:2147483647',
            'max_stock' => 'nullable|integer|min:0|max:2147483647',
            'reorder_point' => 'nullable|integer|min:0|max:2147483647',
            'reorder_quantity' => 'nullable|integer|min:0|max:2147483647',
            'allow_backorder' => 'boolean',
            'release_date' => 'nullable|date',
            'barcode' => ['nullable', 'string', 'max:255', new BarcodeMatchesType($this->input('barcode_type'))],
            'barcode_type' => ['nullable', Rule::enum(BarcodeType::class)],
            'notes' => 'nullable|string',
            'category_id' => ['nullable', Rule::exists('product_categories', 'id')->where('organization_id', $organizationId)],
            // In one of the user's warehouses; opening stock needs one.
            'location_id' => [Rule::requiredIf(fn () => (int) $this->input('stock') > 0 && app(WarehouseAccessService::class)->isRestricted($this->user())), 'nullable', Rule::exists('product_locations', 'id')->where('organization_id', $organizationId), new AccessibleProductLocation($this->user())],
            'is_active' => 'boolean',
            'images' => 'nullable|array|max:5',
            'images.*.file' => 'nullable',
            'images.*.preview' => 'nullable|string',
            'images.*.name' => 'nullable|string',
            'has_variants' => 'boolean',
            'tracking_type' => 'nullable|string|in:none,batch,serial',
            'verify_serial_scan' => 'nullable|string|in:required,optional',
            'options' => 'nullable|array|max:3',
            'options.*.name' => 'required_with:options|string|max:255',
            'options.*.values' => 'required_with:options|array|min:1',
            'options.*.values.*' => 'string|max:255',
            'variants' => 'nullable|array',
            'variants.*.option_values' => 'required_with:variants|array',
            'variants.*.sku' => 'nullable|string|max:255',
            'variants.*.barcode' => 'nullable|string|max:255',
            'variants.*.price' => 'nullable|numeric|min:0|max:99999999.99',
            'variants.*.purchase_price' => 'nullable|numeric|min:0|max:99999999.99',
            'variants.*.stock' => 'nullable|integer|min:0|max:2147483647',
            'variants.*.min_stock' => 'nullable|integer|min:0|max:2147483647',
            'variants.*.is_active' => 'boolean',
        ] + $this->productSupplierRules($organizationId), $this);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'location_id.required' => 'Choose a location in one of your warehouses for the opening stock.',
        ];
    }
}
