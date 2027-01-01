<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Domains\Currency\Support\Currencies;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Purchasing\Services\PurchaseOrderService;
use App\Domains\Purchasing\Support\PurchaseOrderCurrencies;
use App\GraphQL\Concerns\RequiresPermissions;
use GraphQL\Error\Error;
use GraphQL\Type\Definition\Type;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\Mutation;

class UpdatePurchaseOrderMutation extends Mutation
{
    use RequiresPermissions;

    protected $attributes = [
        'name' => 'updatePurchaseOrder',
        'description' => 'Update an editable purchase order. Only the fields passed are changed; passing `items` replaces the lines.',
    ];

    protected function permissions(): array
    {
        return ['edit_purchase_orders'];
    }

    public function type(): Type
    {
        return GraphQL::type('PurchaseOrder');
    }

    public function args(): array
    {
        return [
            'id' => ['type' => Type::nonNull(Type::int()), 'description' => 'The ID of the purchase order'],
            'supplier_id' => ['type' => Type::int(), 'description' => 'The supplier'],
            'order_date' => ['type' => Type::string(), 'description' => 'Order date (YYYY-MM-DD)'],
            'expected_date' => ['type' => Type::string(), 'description' => 'Expected delivery date (YYYY-MM-DD)'],
            'currency' => ['type' => Type::string(), 'description' => 'Three-letter currency code, any capitals: one of the configured currencies ('.Currencies::configuredList().'), the organization\'s or the supplier\'s own'],
            'shipping' => ['type' => Type::float(), 'description' => 'Shipping cost'],
            'tax' => ['type' => Type::float(), 'description' => 'Tax'],
            'notes' => ['type' => Type::string(), 'description' => 'Notes'],
            'exchange_rate_mode' => ['type' => Type::string(), 'description' => 'For a currency other than the organization\'s: auto (provider rate), manual (use exchange_rate) or confirm (accept a stale provider rate). manual and confirm need override_purchase_order_exchange_rate'],
            'exchange_rate' => ['type' => Type::string(), 'description' => 'Exchange rate as a decimal string (1 PO currency = this many organization currency), for exchange_rate_mode manual'],
            'items' => ['type' => Type::listOf(Type::nonNull(GraphQL::type('PurchaseOrderItemInput'))), 'description' => 'Replacement lines'],
        ];
    }

    protected function rules(array $args = []): array
    {
        $current = isset($args['id'])
            ? PurchaseOrder::forOrganization($this->organizationId())->whereKey($args['id'])->first(['currency', 'supplier_id'])
            : null;

        return PurchaseOrderArgs::rules(
            $this->organizationId(),
            creating: false,
            supplierId: $args['supplier_id'] ?? $current?->supplier_id,
            currentCurrency: $current?->currency,
        );
    }

    public function resolve($root, array $args)
    {
        $purchaseOrder = PurchaseOrder::forOrganization($this->organizationId())->find($args['id'])
            ?? throw new Error('Purchase order not found');

        $data = collect($args)->except('id')->all();
        if (isset($data['currency'])) {
            $data['currency'] = PurchaseOrderCurrencies::normalise($data['currency']);
        }

        $updated = $this->attempt(fn () => app(PurchaseOrderService::class)->update($purchaseOrder, $this->organizationId(), $data, $this->actor()));

        return $updated->load(['supplier', 'items']);
    }
}
