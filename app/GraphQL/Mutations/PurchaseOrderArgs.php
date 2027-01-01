<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Domains\Purchasing\Services\PurchaseOrderExchangeRates;
use App\Domains\Purchasing\Support\PurchaseOrderCurrencies;
use Illuminate\Validation\Rule;

/**
 * Purchase order validation for the GraphQL mutations, mirroring the REST
 * Store/UpdatePurchaseOrderRequest: supplier and products must belong to the
 * caller's organization.
 */
final class PurchaseOrderArgs
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(int $organizationId, bool $creating, mixed $supplierId = null, ?string $currentCurrency = null): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'supplier_id' => [$required, 'integer', Rule::exists('suppliers', 'id')->where('organization_id', $organizationId)],
            'order_date' => [$required, 'date'],
            'expected_date' => ['nullable', 'date'],
            // A configured currency, the organization's or the supplier's (an
            // older purchase order keeps its own), in any capitals; resolvers
            // store it upper-cased.
            'currency' => [$required, 'string', PurchaseOrderCurrencies::rule($organizationId, $supplierId, [$currentCurrency])],
            'shipping' => ['nullable', 'numeric', 'decimal:0,2', 'min:0'],
            'tax' => ['nullable', 'numeric', 'decimal:0,2', 'min:0'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => [$required, 'array', 'min:1', 'max:500'],
            'items.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('organization_id', $organizationId)->whereNull('deleted_at')],
            'items.*.product_variant_id' => ['nullable', 'integer', Rule::exists('product_variants', 'id')->where('organization_id', $organizationId)],
            ...PurchaseOrderExchangeRates::rules(),
        ];
    }
}
