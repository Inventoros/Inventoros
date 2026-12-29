<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Sales\Services\OrderFulfillmentPlanner;
use App\Mcp\Support\UntrustedText;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class PlanOrderFulfillmentTool extends McpTool
{
    protected string $name = 'plan_order_fulfillment';

    protected string $description = 'Compare the warehouses you can access for an order that has not been created yet, without reserving or changing stock. Shows which warehouses can fill every line, shortages, incoming transfers and suggested bin transfers. Kit lines are planned through their components. Items need product_id, product_variant_id for products sold by variant, and a positive integer quantity. At most 100 lines; returns up to 10 warehouses.';

    public function schema(JsonSchema $schema): array
    {
        return ['items' => $schema->array()->description('Order lines: product_id, product_variant_id (required for products sold by variant), quantity.')->required()];
    }

    public function handle(Request $request): Response
    {
        // Planning shows stock across warehouses, so it needs both.
        if (! $this->allows('create_orders') || ! $this->allows('view_products')) {
            throw new AuthorizationException('Token lacks a required permission: create_orders and view_products are both needed.');
        }
        $data = $request->validate(OrderFulfillmentPlanner::rules());

        $plan = app(OrderFulfillmentPlanner::class)->plan($this->user(), $data['items']);
        foreach ($plan['candidates'] as &$candidate) {
            $candidate = UntrustedText::wrapKeys($candidate, ['warehouse_name']);
            $candidate['lines'] = array_map(fn (array $line) => UntrustedText::wrapKeys($line, ['product_name', 'variant_title']), $candidate['lines']);
            $candidate['transfers'] = array_map(fn (array $transfer) => UntrustedText::wrapKeys($transfer, ['from_location_name', 'from_warehouse_name']), $candidate['transfers']);
        }
        unset($candidate);

        return $this->json($plan);
    }
}
