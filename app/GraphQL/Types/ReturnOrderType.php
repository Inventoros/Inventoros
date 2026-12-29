<?php

declare(strict_types=1);

namespace App\GraphQL\Types;

use App\Domains\Sales\Models\ReturnOrder;
use App\Domains\Sales\Support\OrderVisibility;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\GraphQL\Support\ListResourceLimits;
use GraphQL\Type\Definition\Type;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\Type as GraphQLType;

class ReturnOrderType extends GraphQLType
{
    protected $attributes = [
        'name' => 'ReturnOrder',
        'description' => 'A return (RMA) against a sales order',
        'model' => ReturnOrder::class,
    ];

    public function fields(): array
    {
        return [
            'id' => ['type' => Type::nonNull(Type::int()), 'description' => 'The ID of the return'],
            'return_number' => ['type' => Type::nonNull(Type::string()), 'description' => 'Return number'],
            'order_id' => ['type' => Type::nonNull(Type::int()), 'description' => 'The order being returned against'],
            'type' => ['type' => Type::nonNull(Type::string()), 'description' => 'return or exchange'],
            'status' => ['type' => Type::nonNull(Type::string()), 'description' => 'pending, approved, received, completed or rejected'],
            'reason' => ['type' => Type::string(), 'description' => 'Reason for the return'],
            'notes' => ['type' => Type::string(), 'description' => 'Notes shown to the customer in the portal, including any rejection reason'],
            'internal_notes' => ['type' => Type::string(), 'description' => 'Staff-only notes, never shown to the customer'],
            'refund_amount' => ['type' => Type::float(), 'description' => 'Refund amount'],
            'completed_at' => [
                'type' => Type::string(),
                'description' => 'Completion timestamp',
                'resolve' => fn (ReturnOrder $r) => $r->completed_at?->toIso8601String(),
            ],
            // What REST returns of the order to anyone who may see the return.
            'order_number' => [
                'type' => Type::string(),
                'description' => 'Number of the order being returned against',
                'resolve' => fn (ReturnOrder $r) => $r->order?->order_number,
            ],
            'customer_name' => [
                'type' => Type::string(),
                'description' => 'Customer name on the order being returned against',
                'resolve' => fn (ReturnOrder $r) => $r->order?->customer_name,
            ],
            'order' => [
                'type' => GraphQL::type('Order'),
                'description' => 'The sales order. Null unless the user and token hold view_orders and the user may open the order (its warehouse)',
                'resolve' => fn (ReturnOrder $r) => OrderVisibility::allows(auth()->user())
                    && $r->order !== null
                    && app(WarehouseAccessService::class)->canAccessOrder(auth()->user(), $r->order->warehouse_id)
                        ? $r->order : null,
            ],
            'items' => [
                'type' => Type::listOf(GraphQL::type('ReturnOrderItem')),
                'description' => 'Returned lines (at most 100 entries).',
                'resolve' => fn (ReturnOrder $r) => ListResourceLimits::relation($r, 'items'),
            ],
            'created_at' => [
                'type' => Type::string(),
                'description' => 'Creation timestamp',
                'resolve' => fn (ReturnOrder $r) => $r->created_at?->toIso8601String(),
            ],
            'updated_at' => [
                'type' => Type::string(),
                'description' => 'Last update timestamp',
                'resolve' => fn (ReturnOrder $r) => $r->updated_at?->toIso8601String(),
            ],
        ];
    }
}
