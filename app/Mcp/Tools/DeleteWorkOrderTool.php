<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Manufacturing\Models\WorkOrder;
use App\Domains\Manufacturing\Services\WorkOrderService;
use App\Domains\Platform\Exceptions\InvalidStateException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class DeleteWorkOrderTool extends McpTool
{
    protected string $name = 'delete_work_order';

    protected string $description = 'Delete a draft or cancelled work order. Work orders that have started or completed (and so moved stock) cannot be deleted.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->required()->description('Work order id.'),
        ];
    }

    public function handle(Request $request): Response
    {
        $this->authorize(['manage_stock']);

        $request->validate(['id' => ['required', 'integer']]);

        $wo = $this->findInOrganization(WorkOrder::class, $request->get('id'), 'Work order');

        try {
            app(WorkOrderService::class)->delete($wo, $this->user());
        } catch (InvalidStateException $e) {
            return Response::error($e->getMessage());
        }

        return $this->json([
            'message' => "Work order {$wo->work_order_number} deleted.",
            'id' => $wo->id,
        ]);
    }
}
