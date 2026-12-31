<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Product;

use App\Domains\Catalog\Enums\BarcodeType;
use App\Domains\Catalog\Rules\BarcodeMatchesType;
use App\Domains\Stock\Rules\AccessibleProductLocation;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Requests\Concerns\ValidatesProductSuppliers;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a new product via the REST API. Rules unchanged from the previous
 * inline validation in Api\ProductController::store.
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

        return [
            // Unique in the organization, as on the web form: a duplicate
            // would otherwise hit the database's unique index as a 500.
            'sku' => ['required', 'string', 'max:255', Rule::unique('products', 'sku')->where('organization_id', $organizationId)],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'selling_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'purchase_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            // Tax rate in percent the product is sold at (e.g. 27 for 27% VAT).
            // price and selling_price stay net (tax exclusive); null clears it.
            'tax_rate' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:100'],
            'currency' => ['nullable', 'string', 'max:3'],
            'stock' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'min_stock' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'max_stock' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'barcode' => ['nullable', 'string', 'max:255', new BarcodeMatchesType($this->input('barcode_type'))],
            'barcode_type' => ['nullable', Rule::enum(BarcodeType::class)],
            'notes' => ['nullable', 'string'],
            'category_id' => ['nullable', 'integer', Rule::exists('product_categories', 'id')->where('organization_id', $organizationId)],
            // In one of the user's warehouses; opening stock needs one.
            'location_id' => [Rule::requiredIf(fn () => (int) $this->input('stock') > 0 && app(WarehouseAccessService::class)->isRestricted($this->user())), 'nullable', 'integer', Rule::exists('product_locations', 'id')->where('organization_id', $organizationId), new AccessibleProductLocation($this->user())],
            'is_active' => ['nullable', 'boolean'],
            'allow_backorder' => ['sometimes', 'boolean'],
            'release_date' => ['sometimes', 'nullable', 'date'],
            'tracking_type' => ['nullable', 'string', 'in:none,batch,serial'],
            'verify_serial_scan' => ['nullable', 'string', 'in:required,optional'],
            'metadata' => ['nullable', 'array'],

            // Variants, options, and base64 images are processed by
            // ProductService (shared with the web surface).
            'images' => ['nullable', 'array', 'max:5'],
            'images.*.preview' => ['nullable', 'string'],
            'images.*.name' => ['nullable', 'string'],
            'has_variants' => ['boolean'],
            'options' => ['nullable', 'array', 'max:3'],
            'options.*.name' => ['required_with:options', 'string', 'max:255'],
            'options.*.values' => ['required_with:options', 'array', 'min:1'],
            'options.*.values.*' => ['string', 'max:255'],
            'variants' => ['nullable', 'array'],
            'variants.*.option_values' => ['required_with:variants', 'array'],
            'variants.*.sku' => ['nullable', 'string', 'max:255'],
            'variants.*.barcode' => ['nullable', 'string', 'max:255'],
            'variants.*.price' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'variants.*.purchase_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'variants.*.stock' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'variants.*.min_stock' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'variants.*.is_active' => ['boolean'],
        ] + $this->productSupplierRules($organizationId);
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
