<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inventory;

use App\Domains\Catalog\Models\Product;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Domains\Stock\Services\WarehouseStockLevelService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Product\UpdateWarehouseStockLevelsRequest;
use Illuminate\Http\RedirectResponse;

/**
 * Saves a product's per-warehouse stock thresholds from the product page.
 */
class ProductWarehouseLevelController extends Controller
{
    public function update(UpdateWarehouseStockLevelsRequest $request, Product $product, WarehouseAccessService $access, WarehouseStockLevelService $stockLevels): RedirectResponse
    {
        if ($product->organization_id !== $request->user()->organization_id) {
            abort(403, 'Unauthorized action.');
        }

        $levels = $request->validated()['levels'];

        // Every warehouse in the submission must be one the user can access.
        foreach ($levels as $level) {
            $access->authorizeWarehouse($request->user(), (int) $level['warehouse_id']);
        }

        $stockLevels->save($product, $levels);

        return redirect()->back()->with('success', __('Warehouse stock levels saved.'));
    }
}
