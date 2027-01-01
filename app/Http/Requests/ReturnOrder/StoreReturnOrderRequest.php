<?php

declare(strict_types=1);

namespace App\Http\Requests\ReturnOrder;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a new return order (web surface). Rules unchanged from the previous
 * inline validation in Order\ReturnOrderController::store.
 */
final class StoreReturnOrderRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $organizationId = $this->user()->organization_id;

        // The order (not deleted), its lines and their products are this
        // organization's, and the lines are the order's: an id of another
        // organization's record is refused like one that does not exist.
        return [
            'order_id' => ['required', 'integer', Rule::exists('orders', 'id')->where('organization_id', $organizationId)->whereNull('deleted_at')],
            'type' => 'required|in:return,exchange',
            'reason' => 'required|string|max:1000',
            'notes' => 'nullable|string|max:2000',
            'internal_notes' => 'nullable|string|max:2000',
            'items' => 'required|array|min:1',
            'items.*.order_item_id' => ['required', 'distinct', Rule::exists('order_items', 'id')->where('order_id', (int) $this->input('order_id'))->where(fn ($lines) => $lines->whereIn('order_id', fn ($orders) => $orders->select('id')->from('orders')->where('organization_id', $organizationId)))],
            'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('organization_id', $organizationId)],
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.condition' => 'required|in:new,used,damaged',
            'items.*.restock' => 'required|boolean',
        ];
    }
}
