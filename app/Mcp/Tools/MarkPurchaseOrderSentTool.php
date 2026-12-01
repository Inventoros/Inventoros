<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Documents\Exceptions\DocumentEmailException;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Purchasing\Services\PurchaseOrderEmailService;
use App\Mcp\Support\UntrustedText;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class MarkPurchaseOrderSentTool extends McpTool
{
    protected string $name = 'mark_purchase_order_sent';

    protected string $description = 'Mark a draft purchase order as sent WITHOUT emailing the supplier, for orders already placed another way (the supplier\'s website, a phone call). The PO can then be received. Only drafts with at least one item; a draft that needs approval must be approved first. Use send_purchase_order instead to email the PO to the supplier.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->required()->description('Purchase order id.'),
        ];
    }

    public function handle(Request $request): Response
    {
        UntrustedText::stripArguments($request);

        $this->authorize(['edit_purchase_orders']);

        $request->validate([
            'id' => ['required', 'integer'],
        ]);

        $po = $this->findInOrganization(PurchaseOrder::class, $request->get('id'), 'Purchase order');

        try {
            $po = app(PurchaseOrderEmailService::class)->markSent($po, $this->user());
        } catch (DocumentEmailException $e) {
            return Response::error($e->getMessage());
        }

        return $this->json([
            'message' => "Purchase order {$po->po_number} marked as sent. No email was sent.",
            'id' => $po->id,
            'po_number' => $po->po_number,
            'status' => $po->status,
        ]);
    }
}
