<?php

declare(strict_types=1);

namespace App\Http\Requests\Order;

use App\Domains\Sales\Enums\DiscountType;
use App\Http\Requests\Concerns\ValidatesVariantLines;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates an order edit through the web (Inertia) surface.
 *
 * Rules are unchanged from the previous inline validation in
 * Order\OrderController::update; org-scoped existence checks read the
 * authenticated user's organization.
 */
final class UpdateOrderRequest extends FormRequest
{
    use ValidatesVariantLines;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $organizationId = $this->user()->organization_id;

        return [
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('organization_id', $organizationId)->whereNull('deleted_at')],
            'customer_name' => 'required|string|max:255',
            'customer_email' => 'nullable|email|max:255',
            // TEXT columns: 16,000 characters fit its 64 KB on MySQL in any
            // character set.
            'customer_address' => $this->textRule('customer_address', $this->route('order')?->customer_address),
            'status' => 'required|in:pending,processing,shipped,delivered,cancelled',
            // A TIMESTAMP column: MySQL and MariaDB hold 1970 to January 2038.
            'order_date' => 'required|date|after_or_equal:1970-01-02|before:2038-01-19',
            'shipping' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            'tax' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            'discount_type' => ['nullable', Rule::in(DiscountType::values())],
            'discount_value' => 'nullable|numeric|decimal:0,2|min:0|max:99999999',
            'notes' => $this->textRule('notes', $this->route('order')?->notes),
            'items' => 'required|array|min:1',
            // A line of this order: an id from any other order, including
            // another organization's, is refused rather than confirmed to exist.
            'items.*.id' => ['nullable', 'integer', Rule::exists('order_items', 'id')->where('order_id', $this->route('order')?->getKey())],
            'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('organization_id', $organizationId)],
            'items.*.product_variant_id' => ['nullable', 'integer', Rule::exists('product_variants', 'id')->where('organization_id', $organizationId)],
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

    /**
     * At most 16,000 characters, unless the value is the one already saved:
     * PostgreSQL and SQLite hold longer TEXT, and a longer value written
     * elsewhere can still be saved unchanged.
     *
     * @return array<int, string>
     */
    private function textRule(string $field, ?string $saved): array
    {
        return $saved !== null && $this->input($field) === $saved
            ? ['nullable', 'string']
            : ['nullable', 'string', 'max:16000'];
    }
}
