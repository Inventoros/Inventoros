<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Manufacturing\Models\WorkOrder;
use App\Mcp\Support\UntrustedText;
use App\Support\Search;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListWorkOrdersTool extends McpTool
{
    protected string $name = 'list_work_orders';

    private const SORTS = ['created_at', 'updated_at', 'work_order_number', 'status', 'quantity'];

    protected string $description = 'List manufacturing work orders. Filter by status or search by WO number / product.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->description('Substring of WO number, product name, or SKU.'),
            'status' => $schema->string()->enum(['draft', 'pending', 'in_progress', 'completed', 'cancelled'])->description('Restrict to a status.'),
            'sort_by' => $schema->string()->enum(['created_at', 'updated_at', 'work_order_number', 'status', 'quantity'])->description('Sort column.'),
            'sort_dir' => $schema->string()->enum(['asc', 'desc'])->description('Sort direction (default desc).'),
            ...$this->paginationSchema($schema),
        ];
    }

    public function handle(Request $request): Response
    {
        // Agents copy labelled names into searches.
        UntrustedText::stripArguments($request);

        $this->authorize(['manage_stock']);

        $request->validate($this->listRules(self::SORTS, [
            'status' => ['nullable', 'string', 'in:draft,pending,in_progress,completed,cancelled'],
        ]));

        $query = WorkOrder::with(['product:id,name,sku', 'creator:id,name'])
            ->forOrganization($this->organizationId())
            ->accessibleTo($this->user())
            ->when($request->get('search'), function ($q, $s) {
                $q->where(function ($q) use ($s) {
                    Search::apply($q, ['work_order_number'], $s)
                        ->orWhereHas('product', function ($q2) use ($s) {
                            Search::apply($q2, ['name', 'sku'], $s);
                        });
                });
            })
            ->when($request->get('status'), fn ($q, $s) => $q->byStatus($s));

        $paginator = $this->paginate($this->sort($query, $request, self::SORTS), $request);

        return $this->paginated($paginator, fn (WorkOrder $w) => [
            'id' => $w->id,
            'work_order_number' => $w->work_order_number,
            'status' => $w->status,
            'quantity' => $w->quantity,
            'quantity_produced' => $w->quantity_produced,
            'product' => $w->product ? ['id' => $w->product->id, 'name' => $this->untrusted($w->product->name), 'sku' => $w->product->sku] : null,
            'creator' => $w->creator ? ['id' => $w->creator->id, 'name' => $this->untrusted($w->creator->name)] : null,
            'started_at' => $w->started_at?->toIso8601String(),
            'completed_at' => $w->completed_at?->toIso8601String(),
        ]);
    }
}
