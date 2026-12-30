<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Purchasing\Support\SupplierVisibility;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetPurchaseOrderTool extends McpTool
{
    protected string $name = 'get_purchase_order';

    protected string $description = 'Fetch a single purchase order with supplier and line items. The supplier email is included only for users who may send purchase orders (edit_purchase_orders) or view suppliers.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->required()->description('Purchase order id.'),
        ];
    }

    public function handle(Request $request): Response
    {
        $this->authorize(['view_purchase_orders']);

        $request->validate(['id' => ['required', 'integer']]);

        $po = $this->findInOrganization(PurchaseOrder::query()->with(['supplier', 'items']), $request->get('id'), 'Purchase order');

        return $this->json([
            'id' => $po->id,
            'po_number' => $po->po_number,
            'status' => $po->status,
            // The email send_purchase_order defaults to, for users who may
            // send purchase orders or see supplier details.
            'supplier' => $po->supplier ? [
                'id' => $po->supplier->id,
                'name' => $this->untrusted($po->supplier->name),
                ...(SupplierVisibility::allowsPurchaseOrderEmail($this->user()) ? ['email' => $po->supplier->email] : []),
            ] : null,
            'order_date' => $po->order_date?->toIso8601String(),
            'expected_date' => $po->expected_date?->toIso8601String(),
            'received_date' => $po->received_date?->toIso8601String(),
            'subtotal' => $po->subtotal,
            'tax' => $po->tax,
            'shipping' => $po->shipping,
            'total' => $po->total,
            'currency' => $po->currency,
            // Rate snapshot and totals in the organization currency; status
            // not_recorded means a foreign-currency PO with no rate.
            'exchange_rate' => $po->exchangeRateSummary(),
            'notes' => $this->untrusted($po->notes),
            'items' => $po->items->map(fn ($i) => [
                'id' => $i->id,
                'product_id' => $i->product_id,
                'product_name' => $this->untrusted($i->product_name),
                'sku' => $i->sku,
                'supplier_sku' => $i->supplier_sku,
                'quantity_ordered' => $i->quantity_ordered,
                'quantity_received' => $i->quantity_received,
                'remaining_quantity' => $i->remaining_quantity,
                'unit_cost' => $i->unit_cost,
                'subtotal' => $i->subtotal,
                // Percent the line was taxed at; null when its tax is an
                // amount as given.
                'tax_rate' => $i->tax_rate,
                'tax' => $i->tax,
                'total' => $i->total,
            ])->all(),
            // Taxable amount and tax per line tax rate (with the amounts in
            // the organization currency), then one entry with a null rate
            // for tax entered as an amount.
            'tax_breakdown' => $po->taxBreakdown(),
        ]);
    }
}
