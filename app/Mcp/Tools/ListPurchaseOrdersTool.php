<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Mcp\Support\UntrustedText;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListPurchaseOrdersTool extends McpTool
{
    protected string $name = 'list_purchase_orders';

    private const SORTS = ['created_at', 'updated_at', 'order_date', 'po_number', 'status', 'total'];

    protected string $description = 'List purchase orders. Filter by status, supplier, or free-text search on PO number / supplier name.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->description('PO number or supplier name substring.'),
            'status' => $schema->string()->enum(['draft', 'sent', 'partial', 'received', 'cancelled'])->description('Restrict to a status.'),
            'supplier_id' => $schema->integer()->description('Restrict to one supplier.'),
            'sort_by' => $schema->string()->enum(['created_at', 'updated_at', 'order_date', 'po_number', 'status', 'total'])->description('Sort column.'),
            'sort_dir' => $schema->string()->enum(['asc', 'desc'])->description('Sort direction (default desc).'),
            ...$this->paginationSchema($schema),
        ];
    }

    public function handle(Request $request): Response
    {
        // Agents copy labelled names into searches.
        UntrustedText::stripArguments($request);

        $this->authorize(['view_purchase_orders']);

        $request->validate($this->listRules(self::SORTS, [
            'status' => ['nullable', 'string', 'in:draft,sent,partial,received,cancelled'],
            'supplier_id' => ['nullable', 'integer'],
        ]));

        $query = PurchaseOrder::with(['supplier'])
            ->withCount('items')
            ->forOrganization($this->organizationId())
            ->when($request->get('search'), fn ($q, $s) => $q->search($s))
            ->when($request->get('status'), fn ($q, $s) => $q->byStatus($s))
            ->when($request->get('supplier_id'), fn ($q, $id) => $q->bySupplier($id));

        $paginator = $this->paginate($this->sort($query, $request, self::SORTS, 'order_date'), $request);

        return $this->paginated($paginator, fn (PurchaseOrder $po) => [
            'id' => $po->id,
            'po_number' => $po->po_number,
            'status' => $po->status,
            'supplier' => $po->supplier ? ['id' => $po->supplier->id, 'name' => $this->untrusted($po->supplier->name)] : null,
            'order_date' => $po->order_date?->toIso8601String(),
            'expected_date' => $po->expected_date?->toIso8601String(),
            'total' => $po->total,
            'currency' => $po->currency,
            'item_count' => $po->items_count ?? 0,
        ]);
    }
}
