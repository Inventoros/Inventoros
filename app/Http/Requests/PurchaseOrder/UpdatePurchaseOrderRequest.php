<?php

declare(strict_types=1);

namespace App\Http\Requests\PurchaseOrder;

use App\Domains\Currency\Support\Currencies;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Purchasing\Services\PurchaseOrderExchangeRates;
use App\Http\Requests\Concerns\ValidatesVariantLines;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a purchase order edit (web surface). supplier_id and product_id are
 * org-scoped so an edit can't point a PO at another tenant's supplier/product
 * (the web store path re-fetched via forOrganization, but update wrote the id
 * directly — a cross-tenant supplier could then be read via a PO report).
 */
final class UpdatePurchaseOrderRequest extends FormRequest
{
    use ValidatesVariantLines;

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('currency'))) {
            $this->merge(['currency' => strtoupper(trim($this->input('currency')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $organizationId = $this->user()->organization_id;
        $purchaseOrder = $this->route('purchaseOrder');

        return [
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('organization_id', $organizationId)],
            'order_date' => 'required|date',
            'expected_date' => 'nullable|date|after_or_equal:order_date',
            // A supported currency or the organization's, in capitals.
            'currency' => ['required', 'string', Rule::in([
                ...Currencies::currencyCodes(Organization::currencyFor((int) $organizationId)),
                // An older purchase order keeps the currency it was raised in.
                ...($purchaseOrder instanceof Model ? [strtoupper(trim((string) $purchaseOrder->getAttribute('currency')))] : []),
            ])],
            'shipping' => 'nullable|numeric|decimal:0,2|min:0',
            'tax' => 'nullable|numeric|decimal:0,2|min:0',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            // A line of this purchase order; a new line has no id.
            'items.*.id' => ['nullable', Rule::exists('purchase_order_items', 'id')
                ->where('purchase_order_id', $purchaseOrder instanceof Model ? $purchaseOrder->getKey() : (int) $purchaseOrder)],
            'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('organization_id', $organizationId)],
            'items.*.product_variant_id' => ['nullable', 'integer', Rule::exists('product_variants', 'id')->where('organization_id', $organizationId)->whereNull('deleted_at')],
            'items.*.quantity' => 'required|integer|min:1|max:2147483647',
            'items.*.unit_cost' => 'required|numeric|decimal:0,2|min:0',
            'items.*.supplier_sku' => 'nullable|string|max:255',
            // A line's tax rate in percent: the server computes its tax and
            // ignores a sent amount. Without a rate, tax is an amount kept as sent.
            'items.*.tax_rate' => 'nullable|numeric|decimal:0,3|min:0|max:100',
            'items.*.tax' => 'nullable|numeric|decimal:0,2|min:0',
            // Optional: enter a rate (manual), accept a stale one (confirm) or
            // take the provider's again (auto). Needs
            // override_purchase_order_exchange_rate for manual and confirm.
            ...PurchaseOrderExchangeRates::rules(),
        ];
    }
}
