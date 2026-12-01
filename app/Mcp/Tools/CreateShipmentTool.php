<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Fulfillment\Exceptions\ShippingException;
use App\Domains\Fulfillment\Services\ShipmentService;
use App\Domains\Fulfillment\Services\TrackingUrls;
use App\Domains\Sales\Models\Order;
use App\Mcp\Support\McpRecipients;
use App\Mcp\Support\ShipmentPayload;
use App\Mcp\Support\UntrustedText;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class CreateShipmentTool extends McpTool
{
    protected string $name = 'create_shipment';

    protected string $description = 'Record a shipment for a sales order with manually entered tracking (label bought elsewhere). Omit items to ship every unit not yet in a shipment. With mark_shipped the order moves to shipped once all its units have shipped, which can email the customer. A tracking_url must be on a known carrier\'s site (UPS, USPS, FedEx, DHL, Canada Post, Purolator); omit it to build one. The customer is emailed only at an address on file for the customer, never at one typed for an order created through MCP. Confirm the order and tracking number with the user first.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'order_id' => $schema->integer()->required()->description('The sales order to ship.'),
            'carrier_name' => $schema->string()->description('Carrier, for example UPS, USPS, FedEx, Canada Post.'),
            'service' => $schema->string()->description('Service level, for example Ground.'),
            'tracking_number' => $schema->string()->description('Carrier tracking number.'),
            'tracking_url' => $schema->string()->description('Tracking page URL. Built automatically for common carriers when omitted.'),
            'cost' => $schema->number()->description('What the shipment cost.'),
            'items' => $schema->array()->description('Lines to ship: [{order_item_id, quantity}]. Omit to ship everything remaining.'),
            'mark_shipped' => $schema->boolean()->description('Mark the shipment shipped now (default false).'),
            'notify_customer' => $schema->boolean()->description('Email the customer their tracking details when it ships. Defaults to the organization setting.'),
        ];
    }

    public function handle(Request $request): Response
    {
        // Agents copy tool output into write calls; never store the envelope.
        UntrustedText::stripArguments($request);

        $this->authorize(['create_shipments']);

        $validated = $request->validate([
            'order_id' => ['required', 'integer'],
            'carrier_name' => ['nullable', 'string', 'max:100'],
            'service' => ['nullable', 'string', 'max:100'],
            'tracking_number' => ['nullable', 'string', 'max:100'],
            'tracking_url' => ['nullable', 'url:https,http', 'max:2048'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'items' => ['nullable', 'array', 'max:500'],
            'items.*.order_item_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:0'],
            'mark_shipped' => ['nullable', 'boolean'],
            'notify_customer' => ['nullable', 'boolean'],
        ]);

        $order = $this->findInOrganization(Order::class, $validated['order_id'], 'Order');

        // The shipped email goes to the customer with the tracking link as
        // its button. An agent steered by planted text must not choose
        // where that link points, nor send it to an address it typed itself
        // (the McpRecipients rule for invoices and purchase orders).
        if (! empty($validated['tracking_url']) && ! TrackingUrls::isKnownCarrierUrl($validated['tracking_url'])) {
            return Response::error('tracking_url must be an https link on a known carrier\'s site (UPS, USPS, FedEx, DHL, Canada Post, Purolator). Omit it to build one from the carrier and tracking number, or set it in the web app.');
        }

        if (! McpRecipients::allowsOrderCustomerEmail($order)) {
            $validated['notify_customer'] = false;
        }

        $service = app(ShipmentService::class);

        try {
            $shipment = $service->create($order, ['carrier' => 'manual'] + $validated, $this->user());

            if (! empty($validated['mark_shipped'])) {
                $shipment = $service->markShipped($shipment, $this->user());
            }
        } catch (ShippingException $e) {
            return Response::error($e->getMessage());
        }

        return $this->json([
            'message' => 'Shipment recorded.',
            'shipment' => ShipmentPayload::from($shipment->fresh()),
            'order_status' => $order->fresh()->status->value,
        ]);
    }
}
