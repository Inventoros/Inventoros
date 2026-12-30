<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Sales\Models\Order;
use App\Mcp\Support\UntrustedText;
use App\Support\Search;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListOrdersTool extends McpTool
{
    protected string $name = 'list_orders';

    private const SORTS = ['created_at', 'updated_at', 'order_number', 'customer_name', 'total', 'status', 'order_date'];

    protected string $description = 'List sales orders with optional filters (status, source, warehouse, date range, free-text customer search). Returns paginated results.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->description('Match against order number, customer name or email.'),
            'status' => $schema->string()->enum(['pending', 'processing', 'shipped', 'delivered', 'cancelled'])->description('Restrict to a status.'),
            'warehouse_id' => $schema->integer()->description('Restrict to one warehouse.'),
            'source' => $schema->string()->description('Restrict to one source (e.g. "api", "web").'),
            'date_from' => $schema->string()->description('ISO date inclusive lower bound on order_date.'),
            'date_to' => $schema->string()->description('ISO date inclusive upper bound on order_date.'),
            'sort_by' => $schema->string()->enum(['created_at', 'updated_at', 'order_number', 'customer_name', 'total', 'status', 'order_date'])->description('Sort column.'),
            'sort_dir' => $schema->string()->enum(['asc', 'desc'])->description('Sort direction (default: desc).'),
            ...$this->paginationSchema($schema),
        ];
    }

    public function handle(Request $request): Response
    {
        // Agents copy labelled names into searches.
        UntrustedText::stripArguments($request);

        $this->authorize(['view_orders']);

        $request->validate($this->listRules(self::SORTS, [
            'status' => ['nullable', 'string', 'in:pending,processing,shipped,delivered,cancelled'],
            'warehouse_id' => ['nullable', 'integer'],
            'source' => ['nullable', 'string', 'max:50'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]));

        $orgId = $this->organizationId();

        $query = Order::withCount('items')
            ->forOrganization($orgId)
            ->tap(fn ($query) => $this->warehouseAccess()->scopeOrders($query, $this->user()))
            ->when($request->get('warehouse_id'), fn ($q, $id) => $q->where('warehouse_id', $id))
            ->when($request->get('search'), function ($q, $search) {
                $q->where(function ($q) use ($search) {
                    Search::apply($q, ['order_number', 'customer_name', 'customer_email', 'external_id', 'external_reference', 'metadata->channel_order_number', 'metadata->shopify->name'], $search);
                });
            })
            ->when($request->get('status'), fn ($q, $status) => $q->byStatus($status))
            ->when($request->get('source'), fn ($q, $source) => $q->bySource($source))
            ->when($request->get('date_from'), fn ($q, $d) => $q->where('order_date', '>=', $d))
            ->when($request->get('date_to'), fn ($q, $d) => $q->where('order_date', '<=', $d));

        $paginator = $this->paginate($this->sort($query, $request, self::SORTS), $request);

        return $this->paginated($paginator, fn (Order $o) => [
            'id' => $o->id,
            'order_number' => $o->order_number,
            'channel_order_number' => $o->channel_order_number,
            'customer_name' => $this->untrusted($o->customer_name),
            'customer_email' => $o->customer_email,
            'status' => $o->status,
            'total' => $o->total,
            'currency' => $o->currency,
            'item_count' => $o->items_count ?? 0,
            'order_date' => $o->order_date?->toIso8601String(),
            'created_at' => $o->created_at?->toIso8601String(),
        ]);
    }
}
