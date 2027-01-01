<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\PurchaseOrder;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates receiving quantities and optional per-receipt destinations.
 */
final class ReceivePurchaseOrderRequest extends FormRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'max:500'],
            // A line of the purchase order being received, not of any other.
            'items.*.id' => ['required', Rule::exists('purchase_order_items', 'id')->where('purchase_order_id', $this->purchaseOrderId())],
            'items.*.quantity_to_receive' => ['required', 'integer', 'min:0'],
            'items.*.receiving_location_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** The id of the purchase order in the URL. */
    private function purchaseOrderId(): int
    {
        $purchaseOrder = $this->route('purchase_order') ?? $this->route('purchaseOrder');

        return $purchaseOrder instanceof Model ? (int) $purchaseOrder->getKey() : (int) $purchaseOrder;
    }
}
