<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Documents\Exceptions\DocumentEmailException;
use App\Domains\Documents\Services\DocumentRecipients;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Services\OrderInvoiceEmailService;
use App\Domains\Sales\Support\CustomerVisibility;
use App\Mcp\Support\McpRecipients;
use App\Mcp\Support\UntrustedText;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class EmailOrderInvoiceTool extends McpTool
{
    protected string $name = 'email_order_invoice';

    protected string $description = 'Email an order\'s invoice to the customer with the invoice PDF attached. Assigns the invoice number on first use. Can be re-sent. Only sends to addresses on file for the order\'s customer or to users of this organization; to reach someone else at the customer, pass a customer contact as `to`. Any other recipient needs the web UI. Fails when the order has no customer email address and no "to" is given. Show the user the recipients and any message, and get their confirmation, before invoking: the email reaches a real customer with the organization\'s name on it, and a message asking to pay elsewhere or follow a link is a known fraud pattern.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->required()->description('Order id.'),
            'to' => $schema->string()->description('A customer contact\'s email, the customer\'s email on file, or a user of this organization. Defaults to the order\'s customer email.'),
            'cc' => $schema->array()->items($schema->string())->description('Up to '.DocumentRecipients::MAX_CC.' CC addresses: customer addresses on file or users of this organization.'),
            'message' => $schema->string()->description('Optional note included in the email body.'),
        ];
    }

    public function handle(Request $request): Response
    {
        // Agents copy tool output into write calls; never store the envelope.
        UntrustedText::stripArguments($request);

        $this->authorize(['edit_orders']);

        $request->validate([
            'id' => ['required', 'integer'],
            'to' => ['nullable', 'string', 'email', 'max:255'],
            'cc' => ['nullable', 'array', 'max:'.DocumentRecipients::MAX_CC],
            'cc.*' => ['string', 'email', 'max:255'],
            'message' => ['nullable', 'string', 'max:'.DocumentRecipients::MAX_MESSAGE_LENGTH],
        ]);

        $order = $this->findInOrganization(Order::class, $request->get('id'), 'Order');
        $this->warehouseAccess()->authorizeOrder($this->user(), $order->warehouse_id);

        // With no `to`, the invoice goes to the order's customer email (or
        // its customer's): that address is checked like an explicit one.
        $order->loadMissing('customer');
        $to = $request->get('to') ?: ($order->customer_email ?: $order->customer?->email);

        $refused = McpRecipients::violation(
            $to,
            (array) ($request->get('cc') ?? []),
            McpRecipients::forOrder($order),
            $this->organizationId(),
            'invoice',
        );

        if ($refused !== null) {
            return Response::error($refused);
        }

        try {
            $order = app(OrderInvoiceEmailService::class)->send(
                $order,
                $this->user(),
                $request->get('to'),
                (array) ($request->get('cc') ?? []),
                $request->get('message'),
            );
        } catch (DocumentEmailException $e) {
            return Response::error($e->getMessage());
        }

        // With no `to` and no email on the order, the invoice went to the
        // customer record's address: named only for users who may see it.
        $sentTo = $request->get('to') || CustomerVisibility::allowsInvoiceRecipient($this->user(), $order)
            ? $order->invoice_sent_to
            : null;

        return $this->json([
            'message' => "Invoice {$order->invoice_number} queued for ".($sentTo ?? "the customer's address on file").'.',
            'id' => $order->id,
            'order_number' => $order->order_number,
            'invoice_number' => $order->invoice_number,
            'invoice_sent_to' => $sentTo,
            'invoice_queued_at' => $order->invoice_queued_at?->toIso8601String(),
            'invoice_sent_at' => $order->invoice_sent_at?->toIso8601String(),
        ]);
    }
}
