<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Approvals\Exceptions\ApprovalException;
use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Purchasing\Models\PurchaseOrder;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

class SubmitPurchaseOrderForApprovalTool extends McpTool
{
    protected string $name = 'submit_purchase_order_for_approval';

    protected string $description = 'Submit a draft purchase order for approval. Only needed when the organization requires approval for this PO (sending it fails with an approval error otherwise). Approvers are notified; the PO cannot be edited or sent until one of them decides.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->required()->description('Purchase order id.'),
        ];
    }

    public function handle(Request $request): Response
    {
        $this->authorize(['edit_purchase_orders']);

        $request->validate(['id' => ['required', 'integer']]);

        $po = $this->findInOrganization(PurchaseOrder::class, $request->get('id'), 'Purchase order');

        try {
            $po = app(ApprovalService::class)->submitPurchaseOrder($po, $this->user());
        } catch (ApprovalException $e) {
            return Response::error($e->getMessage());
        }

        return $this->json([
            'message' => "Purchase order {$po->po_number} submitted for approval.",
            'id' => $po->id,
            'po_number' => $po->po_number,
            'approval_status' => $po->approval_status,
        ]);
    }
}
