<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Platform\Exceptions\BusinessRuleException;
use App\Domains\Stock\Models\StockTransfer;
use App\Domains\Stock\Services\StockTransferService;
use App\Mcp\Support\UntrustedText;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class TransitionStockTransferTool extends McpTool
{
    protected string $name = 'transition_stock_transfer';

    protected string $description = 'Prepare (reserve source stock), ship (remove source stock), complete (receive into destination), or cancel an unshipped warehouse transfer. Requires transfer_stock and access to the warehouse performing the action.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->required()->description('Stock transfer id.'),
            'action' => $schema->string()->enum(['prepare', 'ship', 'complete', 'cancel'])->required(),
            'tracking_number' => $schema->string()->description('Tracking number when shipping.'),
            'shipping_method' => $schema->string()->description('Shipping service when shipping.'),
        ];
    }

    public function handle(Request $request): Response
    {
        // Agents copy tool output into write calls; never store the envelope.
        UntrustedText::stripArguments($request);

        $this->authorize(['transfer_stock']);
        $data = $request->validate([
            'id' => ['required', 'integer'], 'action' => ['required', 'in:prepare,ship,complete,cancel'],
            'tracking_number' => ['nullable', 'string', 'max:255'], 'shipping_method' => ['nullable', 'string', 'max:255'],
        ]);
        $transfer = $this->findInOrganization(StockTransfer::class, $data['id'], 'Stock transfer');
        $service = app(StockTransferService::class);
        try {
            $result = $data['action'] === 'ship'
                ? $service->ship($transfer, $this->user(), array_intersect_key($data, array_flip(['tracking_number', 'shipping_method'])))
                : $service->{$data['action']}($transfer, $this->user());
        } catch (BusinessRuleException $error) {
            return Response::error($error->getMessage());
        }

        return $this->json(['id' => $result->id, 'transfer_number' => $result->transfer_number, 'status' => $result->status]);
    }
}
