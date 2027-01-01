<?php

declare(strict_types=1);

namespace App\Domains\Fulfillment\Services;

use App\Domains\Fulfillment\Enums\ShipmentStatus;
use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Fulfillment\Models\ShippingSetting;
use App\Domains\Organizations\Models\User;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Models\OrderItem;
use App\Domains\Stock\Models\Warehouse;
use App\Domains\Stock\Services\WarehouseAccessService;

/**
 * The shipping props for the order detail page: the order's shipments and
 * what the "Ship" modal needs (lines with remaining quantities, carriers,
 * warehouses, default addresses and parcel). Both are null for users without
 * view_shipments, so the page hides the section entirely.
 */
final class OrderShippingPanel
{
    public function __construct(
        private readonly ShipmentService $shipments,
        private readonly CarrierManager $carriers,
    ) {}

    /**
     * @return array{shipments: array<int, array<string, mixed>>|null, shipping: array<string, mixed>|null}
     */
    public function forOrder(Order $order, User $user): array
    {
        if (! $user->hasPermission('view_shipments')) {
            return ['shipments' => null, 'shipping' => null];
        }

        $organizationId = (int) $order->organization_id;
        $settings = ShippingSetting::forOrganization($organizationId);
        $remaining = $this->shipments->remainingQuantities($order);

        $accessibleWarehouses = app(WarehouseAccessService::class)->accessibleWarehouseIds($user);
        $canAccess = fn (?int $id) => $accessibleWarehouses === null
            || ($id !== null && in_array($id, $accessibleWarehouses, true));
        $canPrint = $user->hasPermission('view_orders') && $canAccess($order->warehouse_id);

        // Only shipments from the user's warehouses, as on the shipments
        // endpoints: a shipment with no warehouse is outside every assignment.
        $shipments = Shipment::where('order_id', $order->id)
            ->when($accessibleWarehouses !== null, fn ($query) => $query->whereIn('warehouse_id', $accessibleWarehouses))
            ->with('items.orderItem.variant', 'warehouse')
            ->latest('id')
            ->get()
            ->map(fn (Shipment $s) => $s->toPublicArray() + [
                'can_print_packing_slip' => $canPrint && $s->status !== ShipmentStatus::CANCELLED,
            ])
            ->all();

        // Ship-from choices: the user's active warehouses. The default (the
        // order's warehouse, else the shipping default) and its address only
        // when the user may ship from it.
        $warehouses = Warehouse::where('organization_id', $organizationId)
            ->where('is_active', true)
            ->tap(fn ($query) => app(WarehouseAccessService::class)->scopeWarehouses($query, $user, 'id'))
            ->orderBy('name')
            ->get(['id', 'name']);
        $warehouseId = $order->warehouse_id ?? $settings->default_warehouse_id;
        $mayShipFrom = $warehouseId === null || $canAccess((int) $warehouseId);
        $releaseDate = $order->awaitingReleaseUntil();

        return [
            'shipments' => $shipments,
            'shipping' => [
                // An order waiting for approval, or held on backorder, cannot
                // ship (ShipmentService refuses it too); the panel or the
                // page's held banner says why instead of offering Ship.
                'canCreate' => $user->hasPermission('create_shipments') && ! $order->isPendingApproval() && $releaseDate === null
                    && $order->backordered_at === null,
                'awaitingApproval' => $order->isPendingApproval(),
                // Y-m-d of the latest preorder release date, or null. The
                // order cannot ship before it (ShipmentService refuses too).
                'awaitingRelease' => $releaseDate?->toDateString(),
                'carriers' => $this->carriers->available($organizationId),
                'lines' => OrderItem::where('order_id', $order->id)->with('variant')->orderBy('id')->get()
                    ->map(fn (OrderItem $item) => [
                        'order_item_id' => $item->id,
                        'product_name' => $item->product_name,
                        'variant_title' => $item->variant?->title,
                        'sku' => $item->sku,
                        'quantity' => (int) $item->quantity,
                        'remaining' => $remaining[$item->id] ?? 0,
                    ])->all(),
                'warehouses' => $warehouses->toArray(),
                'defaultWarehouseId' => $mayShipFrom ? $warehouseId : null,
                'toAddress' => $this->shipments->defaultToAddress($order),
                'fromAddress' => $mayShipFrom ? $this->shipments->defaultFromAddress($order, $warehouseId) : null,
                'parcel' => $settings->default_parcel ?? (object) [],
                'notifyCustomers' => (bool) $settings->notify_customers,
                'customerEmail' => $order->customer_email,
            ],
        ];
    }
}
