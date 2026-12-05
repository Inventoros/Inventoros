<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domains\Organizations\Support\OrganizationCalendar;
use App\Domains\Stock\Models\ProductBatch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ProductBatch
 */
class ProductBatchResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $organization = $request->user()?->organization;
        if ($organization?->id !== $this->organization_id) {
            $organization = $this->organization;
        }

        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'batch_number' => $this->batch_number,
            'quantity' => $this->quantity,
            'manufactured_date' => $this->manufactured_date?->toDateString(),
            'expiry_date' => $this->expiry_date?->toDateString(),
            'is_expired' => $this->isExpired(OrganizationCalendar::today($organization)),
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
