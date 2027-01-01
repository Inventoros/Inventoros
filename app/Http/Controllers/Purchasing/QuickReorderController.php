<?php

declare(strict_types=1);

namespace App\Http\Controllers\Purchasing;

use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Purchasing\Services\ReorderService;
use App\Http\Controllers\Controller;
use App\Http\Requests\PurchaseOrder\QuickReorderRequest;
use Illuminate\Http\RedirectResponse;

/**
 * "Create PO" on the dashboard reorder suggestions and the low-stock report.
 *
 * Turns the selected products into DRAFT purchase orders, one per primary
 * supplier, at the same suggested quantity the scheduled reorder check uses.
 * Products without a primary supplier are skipped and named back to the user.
 */
class QuickReorderController extends Controller
{
    public function __construct(private readonly ReorderService $reorder) {}

    public function store(QuickReorderRequest $request): RedirectResponse
    {
        $user = $request->user();
        $organizationId = (int) $user->organization_id;

        $products = $this->reorder->productsWithPrimarySupplier($organizationId)
            ->whereIn('id', $request->validated('product_ids'))
            ->orderBy('name')
            ->get();

        $requiresVariants = $products->filter(fn ($product) => $this->reorder->requiresVariantSelection($product));
        $products = $products->reject(fn ($product) => $this->reorder->requiresVariantSelection($product));

        ['groups' => $groups, 'withoutSupplier' => $withoutSupplier] = $this->reorder->groupByPrimarySupplier($products);

        $missingMessage = $withoutSupplier === []
            ? null
            : __('Skipped, no primary supplier: :products. Link a supplier on the product to reorder it.', ['products' => $this->reorder->describe($withoutSupplier)]);

        if ($requiresVariants->isNotEmpty()) {
            $missingMessage = trim(($missingMessage ?? '').' '.__('Skipped products requiring variant selection: :products. Create a purchase order and choose the exact variant SKUs.', [
                'products' => $this->reorder->describe($requiresVariants),
            ]));
        }

        if ($groups === []) {
            return back()->with('error', $missingMessage ?? __('Select at least one product to reorder.'));
        }

        $orders = [];
        foreach ($groups as $group) {
            $orders[] = $this->reorder->createDraftPurchaseOrder(
                organizationId: $organizationId,
                supplierId: $group['supplier']->id,
                products: $group['products'],
                userId: $user->id,
                notes: 'Created from reorder suggestions',
                activityAction: 'quick_reorder',
                activityDescription: 'Draft purchase order',
            );
        }

        $numbers = collect($orders)->pluck('po_number')->implode(', ');
        $success = count($orders) === 1
            ? __('Draft purchase order :number created.', ['number' => $numbers])
            : __(':count draft purchase orders created: :numbers.', ['count' => count($orders), 'numbers' => $numbers]);

        if (count($orders) === 1) {
            $po = $orders[0];
            $target = $user->hasPermission('edit_purchase_orders')
                ? route('purchase-orders.edit', $po)
                : route('purchase-orders.show', $po);
        } else {
            $target = route('purchase-orders.index', ['status' => PurchaseOrder::STATUS_DRAFT]);
        }

        $response = redirect()->to($target)->with('success', $success);

        return $missingMessage ? $response->with('warning', $missingMessage) : $response;
    }
}
