<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domains\Catalog\Support\ProductVisibility;
use App\Domains\Purchasing\Models\PurchaseOrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PurchaseOrderItem
 */
class PurchaseOrderItemResource extends JsonResource
{
    /**
     * Transform the purchase order item resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'product_variant_id' => $this->product_variant_id,
            'receiving_location_id' => $this->receiving_location_id,
            'replenishment_policy_id' => $this->replenishment_policy_id,
            'product_name' => $this->product_name,
            'sku' => $this->sku,
            'supplier_sku' => $this->supplier_sku,
            'quantity_ordered' => $this->quantity_ordered,
            'quantity_received' => $this->quantity_received,
            'remaining_quantity' => $this->remaining_quantity,
            'is_fully_received' => $this->isFullyReceived(),
            'unit_cost' => $this->unit_cost,
            // Quantity x unit cost, before tax. Unit costs are net.
            'subtotal' => $this->subtotal,
            // Percent the line was taxed at; null when its tax is an amount
            // as given.
            'tax_rate' => $this->tax_rate,
            'tax' => $this->tax,
            // Subtotal plus tax.
            'total' => $this->total,
            'notes' => $this->notes,
            'metadata' => $this->metadata,
            // Without view_products (user and token) the product is named only.
            'product' => $this->whenLoaded('product', fn () => ProductVisibility::forPayload(
                $request->user(),
                $this->product,
                fn () => new ProductResource($this->product),
            )),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
