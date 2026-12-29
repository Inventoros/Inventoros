<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domains\Sales\Models\ReturnOrder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ReturnOrder
 */
class ReturnOrderResource extends JsonResource
{
    /**
     * Transform the return order resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'return_number' => $this->return_number,
            'order_id' => $this->order_id,
            'type' => $this->type,
            'status' => $this->status,
            'reason' => $this->reason,
            // `notes` is what the customer portal shows; `internal_notes`
            // is for staff only.
            'notes' => $this->notes,
            'internal_notes' => $this->internal_notes,
            'refund_amount' => $this->refund_amount,
            'processed_by' => $this->processed_by,
            'completed_at' => $this->completed_at?->toIso8601String(),
            'order' => $this->whenLoaded('order', fn () => $this->order ? [
                'id' => $this->order->id,
                'order_number' => $this->order->order_number,
                'customer_name' => $this->order->customer_name,
            ] : null),
            'processor' => $this->whenLoaded('processor', fn () => $this->processor ? [
                'id' => $this->processor->id,
                'name' => $this->processor->name,
            ] : null),
            'items' => ReturnOrderItemResource::collection($this->whenLoaded('items')),
            'items_count' => $this->whenCounted('items'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
