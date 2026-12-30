<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domains\Catalog\Support\ProductVisibility;
use App\Domains\Purchasing\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Supplier
 */
class SupplierResource extends JsonResource
{
    /**
     * Transform the supplier resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'contact_name' => $this->contact_name,
            'email' => $this->email,
            'phone' => $this->phone,
            'address' => $this->address,
            'city' => $this->city,
            'state' => $this->state,
            'zip_code' => $this->zip_code,
            'country' => $this->country,
            'full_address' => $this->full_address,
            'website' => $this->website,
            'payment_terms' => $this->payment_terms,
            'currency' => $this->currency,
            'notes' => $this->notes,
            'metadata' => $this->metadata,
            'is_active' => $this->is_active,
            'rating' => $this->rating,
            'products_count' => $this->whenCounted('products'),
            // Without view_products (user and token) each product is named only.
            'products' => $this->whenLoaded('products', fn () => ProductVisibility::allows($request->user())
                ? ProductResource::collection($this->products)
                : $this->products->map(fn ($product) => $product->only(ProductVisibility::SUMMARY_FIELDS))->values()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
