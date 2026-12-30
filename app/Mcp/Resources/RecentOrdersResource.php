<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Domains\Sales\Models\Order;
use App\Mcp\Concerns\AuthenticatesMcpRequest;
use App\Mcp\Support\UntrustedText;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Resource;

class RecentOrdersResource extends Resource
{
    use AuthenticatesMcpRequest;

    protected string $description = 'The 25 most recent sales orders for the authenticated organization, with status and totals. Useful for "what just happened?" questions.';

    protected string $uri = 'inventoros://orders/recent';

    protected string $mimeType = 'application/json';

    public function handle(Request $request): Response
    {
        // resources/read turns any exception into a logged internal error,
        // so a refusal is answered here, with its reason.
        try {
            $this->authorize(['view_orders']);
        } catch (AuthorizationException $e) {
            return Response::error($e->getMessage());
        }

        $orders = Order::query()
            ->forOrganization($this->organizationId())
            ->tap(fn ($query) => $this->warehouseAccess()->scopeOrders($query, $this->user()))
            ->withCount('items')
            ->orderByDesc('created_at')
            ->limit(25)
            ->get(['id', 'order_number', 'customer_name', 'status', 'total', 'currency', 'created_at']);

        return Response::json(UntrustedText::withNotice([
            'count' => $orders->count(),
            'generated_at' => now()->toIso8601String(),
            'orders' => $orders->map(fn (Order $o) => [
                'id' => $o->id,
                'order_number' => $o->order_number,
                // Often typed by a storefront shopper.
                'customer_name' => UntrustedText::wrap($o->customer_name),
                'status' => $o->status,
                'total' => $o->total,
                'currency' => $o->currency,
                'item_count' => $o->items_count ?? 0,
                'created_at' => $o->created_at?->toIso8601String(),
            ])->all(),
        ]));
    }
}
