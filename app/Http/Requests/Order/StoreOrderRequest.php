<?php

declare(strict_types=1);

namespace App\Http\Requests\Order;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Sales\Enums\DiscountType;
use App\Http\Requests\Concerns\ValidatesVariantLines;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a new sales order created through the web (Inertia) surface.
 *
 * Rules are unchanged from the previous inline validation in
 * Order\OrderController::store; org-scoped existence checks read the
 * authenticated user's organization.
 */
final class StoreOrderRequest extends FormRequest
{
    use ValidatesVariantLines;

    /**
     * The currencies an order can be placed in: the supported list plus the
     * organization's own, whatever it is.
     *
     * @return array<int, string>
     */
    public static function currencyCodes(int $organizationId): array
    {
        return array_values(array_unique(array_merge(
            [Organization::currencyFor($organizationId)],
            array_keys((array) config('currencies.supported', [])),
        )));
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('currency'))) {
            $this->merge(['currency' => strtoupper(trim($this->input('currency')))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $organizationId = $this->user()->organization_id;

        return [
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('organization_id', $organizationId)->whereNull('deleted_at')],
            // Blank means the organization's currency (OrderService).
            'currency' => ['nullable', 'string', Rule::in(self::currencyCodes((int) $organizationId))],
            'customer_name' => 'required|string|max:255',
            'customer_email' => 'nullable|email|max:255',
            // TEXT columns: 16,000 characters fit its 64 KB on MySQL in any
            // character set.
            'customer_address' => 'nullable|string|max:16000',
            'status' => 'required|in:pending,processing,shipped,delivered,cancelled',
            // A TIMESTAMP column: MySQL and MariaDB hold 1970 to January 2038.
            'order_date' => 'required|date|after_or_equal:1970-01-02|before_or_equal:2038-01-18',
            'shipping' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            'tax' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            'discount_type' => ['nullable', Rule::in(DiscountType::values())],
            'discount_value' => 'nullable|numeric|decimal:0,2|min:0|max:99999999',
            'notes' => 'nullable|string|max:16000',
            'warehouse_id' => ['nullable', Rule::exists('warehouses', 'id')->where('organization_id', $organizationId)],
            'items' => 'required|array|min:1',
            // A deleted product cannot be sold on a new order.
            'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('organization_id', $organizationId)->whereNull('deleted_at')],
            'items.*.product_variant_id' => ['nullable', Rule::exists('product_variants', 'id')->where('organization_id', $organizationId)],
            'items.*.quantity' => 'required|integer|min:1|max:2147483647',
            'items.*.unit_price' => 'required|numeric|decimal:0,2|min:0|max:99999999.99',
            'items.*.discount_type' => ['nullable', Rule::in(DiscountType::values())],
            'items.*.discount_value' => 'nullable|numeric|decimal:0,2|min:0|max:99999999',
            // A line's tax rate in percent: the server computes its tax. Without
            // a rate, a line's tax is the amount sent (imported lines keep theirs).
            'items.*.tax_rate' => 'nullable|numeric|decimal:0,3|min:0|max:100',
            'items.*.tax' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
        ];
    }
}
