<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domains\Catalog\Models\Product;
use App\Domains\Purchasing\Models\ProductSupplier;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Product
 */
class ProductResource extends JsonResource
{
    /**
     * Transform the product resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'name' => $this->name,
            'display_name' => $this->display_name,
            'description' => $this->description,
            'price' => $this->price,
            'display_price' => $this->display_price,
            'selling_price' => $this->selling_price,
            'purchase_price' => $this->purchase_price,
            // Percent the product is sold at (null when not set). price and
            // selling_price are net of it.
            'tax_rate' => $this->tax_rate,
            'currency' => $this->currency,
            'price_in_currencies' => $this->price_in_currencies,
            'stock' => $this->stock,
            'total_stock' => $this->total_stock,
            // Held by stock reservations, and on hand less that (shown
            // through the product_available_quantity filter).
            'reserved_stock' => $this->reserved_stock,
            'available_stock' => $this->available_stock,
            'min_stock' => $this->min_stock,
            'max_stock' => $this->max_stock,
            'barcode' => $this->barcode,
            'barcode_type' => $this->barcode_type,
            'notes' => $this->notes,
            'image' => $this->image,
            'images' => $this->images,
            'image_urls' => $this->resource->imageUrls(api: true),
            'thumbnail' => $this->thumbnail,
            'is_active' => $this->is_active,
            'has_variants' => $this->has_variants,
            'allow_backorder' => (bool) $this->allow_backorder,
            // Y-m-d; a future date makes the product a preorder.
            'release_date' => $this->release_date?->toDateString(),
            'is_preorder' => $this->resource->isPreorder(),
            'tracking_type' => $this->tracking_type?->value,
            // Verify asks for the serial: null or 'required' (yes), 'optional'.
            'verify_serial_scan' => $this->verify_serial_scan,
            'metadata' => $this->metadata,
            'is_low_stock' => $this->isLowStock(),
            'is_out_of_stock' => $this->isOutOfStock(),
            'profit' => $this->profit,
            'profit_margin' => $this->profit_margin,
            'price_range' => $this->when($this->has_variants, $this->price_range),
            'category' => new ProductCategoryResource($this->whenLoaded('category')),
            'location' => new ProductLocationResource($this->whenLoaded('location')),
            'options' => ProductOptionResource::collection($this->whenLoaded('options')),
            'variants' => ProductVariantResource::collection($this->whenLoaded('variants')),
            'suppliers' => $this->whenLoaded('suppliers', fn () => $this->suppliers->map(fn ($supplier) => [
                'id' => $supplier->id,
                'name' => $supplier->name,
                'code' => $supplier->code,
                'supplier_sku' => $supplier->pivot->supplier_sku,
                'cost_price' => $supplier->pivot->cost_price !== null ? (float) $supplier->pivot->cost_price : null,
                'cost_currency' => ProductSupplier::costCurrencyOf($supplier),
                'lead_time_days' => $supplier->pivot->lead_time_days,
                'minimum_order_quantity' => $supplier->pivot->minimum_order_quantity,
                'is_primary' => (bool) $supplier->pivot->is_primary,
            ])->values()),
            'variants_count' => $this->when($this->has_variants, fn () => $this->variants()->count()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
