<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Support\PaymentVisibility;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetOrderTool extends McpTool
{
    protected string $name = 'get_order';

    protected string $description = 'Fetch a single order with all line items.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->required()->description('Order id.'),
        ];
    }

    public function handle(Request $request): Response
    {
        $this->authorize(['view_orders']);

        $request->validate(['id' => ['required', 'integer']]);

        $order = $this->findInOrganization(Order::query()->with('items'), $request->get('id'), 'Order');
        $this->warehouseAccess()->authorizeOrder($this->user(), $order->warehouse_id);

        $payload = [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'customer_name' => $this->untrusted($order->customer_name),
            'customer_email' => $order->customer_email,
            'customer_address' => $this->untrusted($order->customer_address),
            'status' => $order->status,
            'subtotal' => $order->subtotal,
            'discount_type' => $order->discount_type?->value,
            'discount_value' => $order->discount_value,
            'discount_amount' => $order->discount_amount,
            'tax' => $order->tax,
            'shipping' => $order->shipping,
            'total' => $order->total,
            'currency' => $order->currency,
            'order_date' => $order->order_date?->toIso8601String(),
            'shipped_at' => $order->shipped_at?->toIso8601String(),
            'delivered_at' => $order->delivered_at?->toIso8601String(),
            'notes' => $this->untrusted($order->notes),
            'items' => $order->items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product_name' => $this->untrusted($item->product_name),
                'sku' => $item->sku,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'subtotal' => $item->subtotal,
                'discount_amount' => $item->discount_amount,
                'net_amount' => $item->netAmount(),
                'tax_rate' => $item->tax_rate,
                'tax' => $item->tax,
                'total' => $item->total,
            ])->all(),
            'tax_breakdown' => $order->taxBreakdown(),
        ];

        // Payment position only for tokens that may see payments.
        if (PaymentVisibility::allows($this->user())) {
            $payload['amount_paid'] = $order->amount_paid;
            $payload['balance_due'] = $order->balanceDue();
            $payload['payment_status'] = $order->payment_status?->value;
        }

        return $this->json($payload);
    }
}
