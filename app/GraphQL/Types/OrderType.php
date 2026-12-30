<?php

declare(strict_types=1);

namespace App\GraphQL\Types;

use App\Domains\Fulfillment\Support\ShipmentVisibility;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Support\CustomerVisibility;
use App\Domains\Sales\Support\PaymentVisibility;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\GraphQL\Support\ListResourceLimits;
use GraphQL\Type\Definition\Type;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\Type as GraphQLType;

class OrderType extends GraphQLType
{
    protected $attributes = [
        'name' => 'Order',
        'description' => 'An order in the system',
        'model' => Order::class,
    ];

    public function fields(): array
    {
        return [
            'id' => [
                'type' => Type::nonNull(Type::int()),
                'description' => 'The ID of the order',
            ],
            'order_number' => [
                'type' => Type::nonNull(Type::string()),
                'description' => 'Unique order number',
            ],
            'source' => [
                'description' => 'Order source (api, web, etc.)',
                'type' => Type::string(),
            ],
            'channel_order_number' => [
                'description' => 'Human-readable sales-channel order number',
                'type' => Type::string(),
            ],
            'external_id' => [
                'type' => Type::string(),
                'description' => 'External system ID',
            ],
            'customer_name' => [
                'type' => Type::string(),
                'description' => 'Customer name',
            ],
            'customer_email' => [
                'type' => Type::string(),
                'description' => 'Customer email',
            ],
            'customer_address' => [
                'type' => Type::string(),
                'description' => 'Customer address',
            ],
            'status' => [
                'type' => Type::nonNull(Type::string()),
                'description' => 'Order status',
                // Cast to an enum on the model; GraphQL strings need the value.
                'resolve' => fn (Order $order) => $order->status instanceof \BackedEnum ? $order->status->value : $order->status,
            ],
            'approval_status' => [
                'type' => Type::string(),
                'description' => 'Approval status',
                'resolve' => fn (Order $order) => $order->approval_status instanceof \BackedEnum ? $order->approval_status->value : $order->approval_status,
            ],
            'invoice_number' => [
                'type' => Type::string(),
                'description' => 'Invoice number, assigned the first time the invoice is generated',
            ],
            'invoice_issued_at' => [
                'type' => Type::string(),
                'description' => 'When the invoice number was assigned',
                'resolve' => fn (Order $order) => $order->invoice_issued_at?->toIso8601String(),
            ],
            'invoice_sent_at' => [
                'type' => Type::string(),
                'description' => 'When the invoice was last emailed to the customer',
                'resolve' => fn (Order $order) => $order->invoice_sent_at?->toIso8601String(),
            ],
            'invoice_sent_to' => [
                // The customer record's address when the order has none of
                // its own: null unless the user and token hold view_customers.
                'privacy' => fn (mixed $order): bool => $order instanceof Order && CustomerVisibility::allowsInvoiceRecipient(auth()->user(), $order),
                'type' => Type::string(),
                'description' => 'Address the invoice was last emailed to. Null when it is not the order\'s own email and the user lacks view_customers',
            ],
            'subtotal' => [
                'type' => Type::float(),
                'description' => 'Subtotal amount',
            ],
            'discount_type' => [
                'type' => Type::string(),
                'description' => 'Order-level discount type: percent or fixed (null when none)',
                'resolve' => fn (Order $order) => $order->discount_type?->value,
            ],
            'discount_value' => [
                'type' => Type::float(),
                'description' => 'Order-level discount as entered (a percentage or an amount)',
            ],
            'discount_amount' => [
                'type' => Type::float(),
                'description' => 'Total discount (line discounts plus the order discount); subtotal - discount_amount + tax + shipping = total',
            ],
            'tax' => [
                'type' => Type::float(),
                'description' => 'Tax amount',
            ],
            'shipping' => [
                'type' => Type::float(),
                'description' => 'Shipping cost',
            ],
            'total' => [
                'type' => Type::float(),
                'description' => 'Total amount',
            ],
            'amount_paid' => [
                'type' => Type::float(),
                'description' => 'Net amount paid (payments minus refunds). Null without view_payments.',
                'resolve' => fn (Order $order) => self::canViewPayments() ? (float) $order->amount_paid : null,
            ],
            'balance_due' => [
                'type' => Type::float(),
                'description' => 'Amount still owed. Null without view_payments.',
                'resolve' => fn (Order $order) => self::canViewPayments() ? (float) $order->balanceDue() : null,
            ],
            'payment_status' => [
                'type' => Type::string(),
                'description' => 'unpaid, partial, paid, overpaid or refunded. Null without view_payments.',
                'resolve' => fn (Order $order) => self::canViewPayments() ? $order->payment_status?->value : null,
            ],
            'payments' => [
                'type' => Type::listOf(GraphQL::type('OrderPayment')),
                'description' => 'Payments and refunds, voided ones included. Null without view_payments. (at most 100 entries).',
                'resolve' => fn (Order $order) => self::canViewPayments() ? $order->payments()->orderBy('paid_at')->orderBy('id')->limit(ListResourceLimits::MAX_RESULTS)->get() : null,
            ],
            'shipments' => [
                'type' => Type::listOf(GraphQL::type('Shipment')),
                'description' => 'Shipments for this order, newest first, cancelled ones included. Null without view_shipments. A user limited to some warehouses sees only shipments from those warehouses. (at most 100 entries).',
                'resolve' => fn (Order $order) => ShipmentVisibility::allows(auth()->user())
                    ? app(WarehouseAccessService::class)
                        ->scopeWarehouses($order->shipments()->with(ListResourceLimits::eager('items.orderItem')), auth()->user(), 'shipments.warehouse_id')
                        ->latest('id')->limit(ListResourceLimits::MAX_RESULTS)->get()
                    : null,
            ],
            'currency' => [
                'type' => Type::string(),
                'description' => 'Currency code',
            ],
            'order_date' => [
                'type' => Type::string(),
                'description' => 'Order date',
                'resolve' => fn (Order $order) => $order->order_date?->toIso8601String(),
            ],
            'shipped_at' => [
                'type' => Type::string(),
                'description' => 'Shipped timestamp',
                'resolve' => fn (Order $order) => $order->shipped_at?->toIso8601String(),
            ],
            'delivered_at' => [
                'type' => Type::string(),
                'description' => 'Delivered timestamp',
                'resolve' => fn (Order $order) => $order->delivered_at?->toIso8601String(),
            ],
            'notes' => [
                'type' => Type::string(),
                'description' => 'Order notes',
            ],
            'items' => [
                'type' => Type::listOf(GraphQL::type('OrderItem')),
                'description' => 'Order line items (at most 100 entries).',
                'resolve' => fn (Order $order) => ListResourceLimits::relation($order, 'items'),
            ],
            'items_count' => [
                'type' => Type::int(),
                'description' => 'Number of line items',
                'resolve' => fn (Order $order) => $order->items()->count(),
            ],
            'created_at' => [
                'type' => Type::string(),
                'description' => 'Creation timestamp',
                'resolve' => fn (Order $order) => $order->created_at?->toIso8601String(),
            ],
            'updated_at' => [
                'type' => Type::string(),
                'description' => 'Last update timestamp',
                'resolve' => fn (Order $order) => $order->updated_at?->toIso8601String(),
            ],
        ];
    }

    private static function canViewPayments(): bool
    {
        // Role AND token abilities, like the REST view_payments routes.
        return PaymentVisibility::allows(auth()->user());
    }
}
