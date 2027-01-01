<?php

declare(strict_types=1);

namespace App\GraphQL\Types;

use App\GraphQL\Support\OrganizationExists;
use GraphQL\Type\Definition\Type;
use Rebing\GraphQL\Support\InputType;

class OrderItemInputType extends InputType
{
    protected $attributes = [
        'name' => 'OrderItemInput',
        'description' => 'Input type for creating order items',
    ];

    public function fields(): array
    {
        return [
            'product_id' => [
                'type' => Type::nonNull(Type::int()),
                'description' => 'The product ID',
                'rules' => ['required', 'integer', OrganizationExists::rule('products')->whereNull('deleted_at')],
            ],
            'product_variant_id' => [
                'type' => Type::int(),
                'description' => 'The specific variant ID (required for variant-tracked products)',
                'rules' => ['nullable', 'integer', OrganizationExists::rule('product_variants')],
            ],
            'quantity' => [
                'type' => Type::nonNull(Type::int()),
                'description' => 'Quantity to order',
                'rules' => ['required', 'integer', 'min:1'],
            ],
            'unit_price' => [
                'type' => Type::float(),
                'description' => 'Unit price; when omitted, the product price in the order currency (an error if the product has none)',
                'rules' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            ],
            'discount_type' => [
                'type' => Type::string(),
                'description' => 'Line discount type: percent or fixed',
                'rules' => ['nullable', 'string', 'in:percent,fixed'],
            ],
            'discount_value' => [
                'type' => Type::float(),
                'description' => 'Line discount: a percentage (0-100) or an amount up to the line subtotal',
                'rules' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999'],
            ],
            'tax' => [
                'type' => Type::float(),
                'description' => 'Tax amount for this line item, kept as sent when the line has no tax_rate',
                'rules' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            ],
            'tax_rate' => [
                'type' => Type::float(),
                'description' => 'Tax rate in percent (0-100). The server computes the line tax from it, after discounts, and ignores tax',
                'rules' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:100'],
            ],
        ];
    }
}
