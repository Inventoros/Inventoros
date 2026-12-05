<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Fulfillment\Enums\ShipmentStatus;
use App\Domains\Fulfillment\Models\Shipment;
use App\Mcp\Support\ShipmentPayload;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListShipmentsTool extends McpTool
{
    protected string $name = 'list_shipments';

    protected string $description = 'List shipments (carrier, tracking number and link, status, packed lines), optionally for one order or status. Returns paginated results, newest first.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'order_id' => $schema->integer()->description('Restrict to one sales order.'),
            'status' => $schema->string()->enum(ShipmentStatus::values())->description('Restrict to a status.'),
            ...$this->paginationSchema($schema),
        ];
    }

    public function handle(Request $request): Response
    {
        $this->authorize(['view_shipments']);

        $request->validate([
            'order_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', Rule::in(ShipmentStatus::values())],
        ]);

        $query = Shipment::where('organization_id', $this->organizationId())
            ->with('items.orderItem', 'warehouse')
            ->when($request->get('order_id'), fn ($q, $id) => $q->where('order_id', $id))
            ->when($request->get('status'), fn ($q, $status) => $q->where('status', $status))
            ->latest('id');

        return $this->paginated($this->paginate($query, $request), fn (Shipment $s) => ShipmentPayload::from($s));
    }
}
