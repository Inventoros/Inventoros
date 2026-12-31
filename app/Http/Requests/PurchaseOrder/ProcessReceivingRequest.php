<?php

declare(strict_types=1);

namespace App\Http\Requests\PurchaseOrder;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates the receiving form and optional per-receipt bin selections.
 */
final class ProcessReceivingRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $purchaseOrder = $this->route('purchaseOrder');

        return [
            'items' => 'required|array',
            // A line of the purchase order being received, not of any other.
            'items.*.id' => ['required', Rule::exists('purchase_order_items', 'id')
                ->where('purchase_order_id', $purchaseOrder instanceof Model ? $purchaseOrder->getKey() : (int) $purchaseOrder)],
            'items.*.quantity_to_receive' => 'required|integer|min:0',
            'items.*.receiving_location_id' => 'nullable|integer|min:1',
        ];
    }
}
