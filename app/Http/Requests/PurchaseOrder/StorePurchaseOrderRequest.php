<?php

declare(strict_types=1);

namespace App\Http\Requests\PurchaseOrder;

use App\Domains\Currency\Support\Currencies;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Purchasing\Models\Supplier;
use App\Domains\Purchasing\Services\PurchaseOrderExchangeRates;
use App\Http\Requests\Concerns\ValidatesVariantLines;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a new purchase order (web surface). supplier_id and product_id are
 * org-scoped so a PO can't reference another tenant's supplier/product.
 */
final class StorePurchaseOrderRequest extends FormRequest
{
    use ValidatesVariantLines;

    /**
     * The currencies a purchase order may be raised in: the supported ones,
     * the organization's and the chosen supplier's own (which may be any
     * code, such as one entered over the API or before the organization
     * changed its currency).
     *
     * @param  list<string>  $extra
     * @return list<string>
     */
    public static function currencyCodes(int $organizationId, mixed $supplierId, array $extra = []): array
    {
        $supplierCurrency = is_numeric($supplierId)
            ? Supplier::withoutGlobalScopes()->whereKey((int) $supplierId)->where('organization_id', $organizationId)->value('currency')
            : null;

        return array_values(array_unique(array_filter(
            [
                ...Currencies::currencyCodes(Organization::currencyFor($organizationId)),
                ...array_map(fn ($code) => strtoupper(trim((string) $code)), [$supplierCurrency, ...$extra]),
            ],
            fn (string $code) => $code !== '',
        )));
    }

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

        return [
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('organization_id', $organizationId)],
            'order_date' => 'required|date',
            'expected_date' => 'nullable|date|after_or_equal:order_date',
            // A supported currency, the organization's or the supplier's, in capitals.
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}\z/', Rule::in(self::currencyCodes((int) $organizationId, $this->input('supplier_id')))],
            'shipping' => 'nullable|numeric|decimal:0,2|min:0',
            'tax' => 'nullable|numeric|decimal:0,2|min:0',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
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
