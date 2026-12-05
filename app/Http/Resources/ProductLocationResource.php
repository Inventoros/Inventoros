<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domains\Stock\Models\ProductLocation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ProductLocation
 */
class ProductLocationResource extends JsonResource
{
    /**
     * Transform the product location resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'description' => $this->description,
            'aisle' => $this->aisle,
            'shelf' => $this->shelf,
            'bin' => $this->bin,
            'warehouse_id' => $this->warehouse_id,
            'capacity' => $this->capacity,
            'full_location' => $this->full_location,
            'is_active' => $this->is_active,
            'products_count' => $this->whenCounted('products'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
