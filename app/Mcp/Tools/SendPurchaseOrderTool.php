<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Documents\Exceptions\DocumentEmailException;
use App\Domains\Documents\Services\DocumentRecipients;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Purchasing\Services\PurchaseOrderEmailService;
use App\Mcp\Support\McpRecipients;
use App\Mcp\Support\UntrustedText;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class SendPurchaseOrderTool extends McpTool
{
    protected string $name = 'send_purchase_order';

    protected string $description = 'Email a purchase order to its supplier with the PO PDF attached, and mark a draft as sent. A PO that is already sent (or partly received) can be re-sent; its status is unchanged. Only sends to the supplier\'s email on file or to users of this organization; any other recipient needs the web UI. A supplier without an email address cannot be sent through MCP: add the address in the web UI first. Fails, leaving the status unchanged, when the supplier has no email address and no "to" is given. Show the user the recipients and any message, and get their confirmation, before invoking: the email reaches a real supplier with the organization\'s name on it, and a message asking to pay elsewhere or follow a link is a known fraud pattern.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->required()->description('Purchase order id.'),
            'to' => $schema->string()->description('The supplier email on file (the default) or a user of this organization.'),
            'cc' => $schema->array()->items($schema->string())->description('Up to '.DocumentRecipients::MAX_CC.' CC addresses: the supplier email or users of this organization.'),
            'message' => $schema->string()->description('Optional note included in the email body.'),
        ];
    }

    public function handle(Request $request): Response
    {
        // Agents copy tool output into write calls; never store the envelope.
        UntrustedText::stripArguments($request);

        $this->authorize(['edit_purchase_orders']);

        $request->validate([
            'id' => ['required', 'integer'],
            'to' => ['nullable', 'string', 'email', 'max:255'],
            'cc' => ['nullable', 'array', 'max:'.DocumentRecipients::MAX_CC],
            'cc.*' => ['string', 'email', 'max:255'],
            'message' => ['nullable', 'string', 'max:'.DocumentRecipients::MAX_MESSAGE_LENGTH],
        ]);

        $po = $this->findInOrganization(PurchaseOrder::class, $request->get('id'), 'Purchase order');

        $refused = McpRecipients::violation(
            $request->get('to'),
            (array) ($request->get('cc') ?? []),
            McpRecipients::forPurchaseOrder($po),
            $this->organizationId(),
            'purchase order',
        );

        if ($refused !== null) {
            return Response::error($refused);
        }

        try {
            $po = app(PurchaseOrderEmailService::class)->send(
                $po,
                $this->user(),
                $request->get('to'),
                (array) ($request->get('cc') ?? []),
                $request->get('message'),
            );
        } catch (DocumentEmailException $e) {
            return Response::error($e->getMessage());
        }

        return $this->json([
            'message' => "Purchase order queued for {$po->sent_to}.",
            'id' => $po->id,
            'po_number' => $po->po_number,
            'status' => $po->status,
            'sent_to' => $po->sent_to,
            'queued_at' => $po->queued_at?->toIso8601String(),
            'sent_at' => $po->sent_at?->toIso8601String(),
        ]);
    }
}
