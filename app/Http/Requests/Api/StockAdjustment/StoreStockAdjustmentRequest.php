<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\StockAdjustment;

use App\Http\Requests\Concerns\ValidatesAdjustmentVariant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validates a new stock adjustment via the REST API. Rules unchanged from
 * Api\StockAdjustmentController::store; product existence is org-scoped.
 */
final class StoreStockAdjustmentRequest extends FormRequest
{
    use ValidatesAdjustmentVariant;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $organizationId = $this->user()->organization_id;

        return [
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('organization_id', $organizationId)->whereNull('deleted_at')],
            // Optional: adjust one variant's stock (the variant ledger) rather
            // than the product total. Must belong to product_id.
            'product_variant_id' => [
                'nullable',
                'integer',
                Rule::exists('product_variants', 'id')
                    ->where('organization_id', $organizationId)
                    ->whereNull('deleted_at'),
            ],
            // A signed change, never zero (as on the web form, GraphQL and
            // MCP), within the 32-bit stock columns.
            'quantity' => ['required', 'integer', 'not_in:0', 'between:-2147483648,2147483647'],
            'type' => ['required', 'string', 'in:manual,count,damage,return,transfer'],
            'reason' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            // Optional: apply the adjustment to a specific location bin so the
            // per-location breakdown stays in step with the total. Omitted =
            // adjust the total only (leaves the breakdown untouched).
            'location_id' => [
                'nullable',
                'integer',
                Rule::exists('product_locations', 'id')
                    ->where('organization_id', $organizationId)
                    ->whereNull('deleted_at'),
            ],
        ];
    }

    /**
     * Same variant checks as the web form: a product sold by variant needs
     * one, and it must belong to the product; an optional location targets
     * that variant's bin.
     *
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->validateAdjustmentVariant($validator),
        ];
    }
}
