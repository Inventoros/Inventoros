<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\PurchaseOrder;

use App\Domains\Purchasing\Services\PurchaseOrderExchangeRates;
use App\Domains\Purchasing\Support\PurchaseOrderCurrencies;
use App\Http\Requests\Concerns\ValidatesVariantLines;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a purchase order update via the REST API. Rules unchanged from
 * Api\PurchaseOrderController::update (header fields + items are `sometimes`).
 */
final class UpdatePurchaseOrderRequest extends FormRequest
{
    use ValidatesVariantLines;

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('currency'))) {
            $this->merge(['currency' => PurchaseOrderCurrencies::normalise($this->input('currency'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $organizationId = $this->user()->organization_id;

        return [
            'supplier_id' => ['sometimes', Rule::exists('suppliers', 'id')->where('organization_id', $organizationId)],
            'order_date' => ['sometimes', 'date'],
            'expected_date' => ['nullable', 'date', 'after_or_equal:order_date'],
            // A configured currency, the organization's or the supplier's, in
            // capitals; an older purchase order keeps the one it was raised in.
            'currency' => ['sometimes', 'string', PurchaseOrderCurrencies::rule(
                (int) $organizationId,
                $this->input('supplier_id', $this->purchaseOrder() instanceof Model ? $this->purchaseOrder()->getAttribute('supplier_id') : null),
                $this->purchaseOrder() instanceof Model ? [(string) $this->purchaseOrder()->getAttribute('currency')] : [],
            )],
            'shipping' => ['nullable', 'numeric', 'decimal:0,2', 'min:0'],
            'tax' => ['nullable', 'numeric', 'decimal:0,2', 'min:0'],
            'notes' => ['nullable', 'string'],
            'items' => ['sometimes', 'array', 'min:1', 'max:500'],
            // A line of this purchase order; a new line has no id.
            'items.*.id' => ['nullable', Rule::exists('purchase_order_items', 'id')->where('purchase_order_id', $this->purchaseOrderId())],
            'items.*.product_id' => ['required_with:items', Rule::exists('products', 'id')->where('organization_id', $organizationId)->whereNull('deleted_at')],
            'items.*.product_variant_id' => ['nullable', 'integer', Rule::exists('product_variants', 'id')->where('organization_id', $organizationId)->whereNull('deleted_at')],
            'items.*.quantity' => ['required_with:items', 'integer', 'min:1', 'max:2147483647'],
            'items.*.unit_cost' => ['required_with:items', 'numeric', 'decimal:0,2', 'min:0'],
            'items.*.supplier_sku' => ['nullable', 'string', 'max:255'],
            // A line's tax rate in percent: the server computes its tax and
            // ignores a sent amount. Without a rate, tax is an amount kept as sent.
            'items.*.tax_rate' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:100'],
            'items.*.tax' => ['nullable', 'numeric', 'decimal:0,2', 'min:0'],
            // Optional: enter a rate (manual), accept a stale one (confirm) or
            // take the provider's again (auto). Needs
            // override_purchase_order_exchange_rate for manual and confirm.
            ...PurchaseOrderExchangeRates::rules(),
        ];
    }

    /**
     * The variant stays optional on the REST API so existing clients that
     * send product-only lines keep working; when sent it must still match.
     */
    protected function requiresVariantForVariantProducts(): bool
    {
        return false;
    }

    /** The purchase order in the URL. */
    private function purchaseOrder(): mixed
    {
        return $this->route('purchase_order') ?? $this->route('purchaseOrder');
    }

    /** The id of the purchase order in the URL. */
    private function purchaseOrderId(): int
    {
        $purchaseOrder = $this->purchaseOrder();

        return $purchaseOrder instanceof Model ? (int) $purchaseOrder->getKey() : (int) $purchaseOrder;
    }
}
