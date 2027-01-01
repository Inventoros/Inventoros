<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inventory;

use App\Domains\Catalog\Models\Product;
use App\Domains\Currency\Support\Money;
use App\Http\Controllers\Controller;
use App\Support\SpreadsheetSafety;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Controller for bulk product operations.
 *
 * Handles bulk delete, category update, price adjustment,
 * and export operations on multiple products at once.
 */
class BulkProductController extends Controller
{
    /** The largest price the decimal(10, 2) price column holds. */
    private const MAX_PRICE = '99999999.99';

    /**
     * Bulk delete selected products.
     *
     * @return RedirectResponse
     */
    public function bulkDelete(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:products,id',
        ]);

        $organizationId = $request->user()->organization_id;

        $products = Product::forOrganization($organizationId)
            ->whereIn('id', $validated['ids'])
            ->get();
        $count = $products->count();

        // One model at a time, so each deletion fires product_deleted (and is
        // logged) like a single delete does.
        DB::transaction(fn () => $products->each->delete());

        return redirect()->route('products.index')
            ->with('success', __(':count product(s) deleted successfully.', ['count' => $count]));
    }

    /**
     * Bulk update category for selected products.
     *
     * @return RedirectResponse
     */
    public function bulkUpdateCategory(Request $request)
    {
        $organizationId = $request->user()->organization_id;

        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:products,id',
            // Org-scope the category like every other FK reference, so a user
            // can't point their products at another organization's category
            // (which then leaks that category's name into their lists/exports).
            'category_id' => ['required', 'integer', Rule::exists('product_categories', 'id')->where('organization_id', $organizationId)],
        ]);

        $products = Product::forOrganization($organizationId)
            ->whereIn('id', $validated['ids'])
            ->get();
        $count = $products->count();

        // Saved model by model so each change fires product_updated.
        DB::transaction(fn () => $products->each->update(['category_id' => $validated['category_id']]));

        return redirect()->route('products.index')
            ->with('success', __(':count product(s) category updated successfully.', ['count' => $count]));
    }

    /**
     * Bulk update price for selected products.
     *
     * Supports percentage (multiply) and fixed (add/subtract) adjustments.
     *
     * @return RedirectResponse
     */
    public function bulkUpdatePrice(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:products,id',
            'type' => 'required|in:percentage,fixed',
            // A plain decimal: the exact money math takes no exponent form.
            'value' => 'required|numeric|decimal:0,4',
        ]);

        $organizationId = $request->user()->organization_id;

        $products = Product::forOrganization($organizationId)
            ->whereIn('id', $validated['ids'])
            ->get();

        $newPrices = [];
        foreach ($products as $product) {
            // Exact decimal math, rounded half up to the cent: float math
            // stores 0.115 just below the half and rounds it down. The new
            // price is rounded once, so decreases round the same way.
            $currentPrice = (string) $product->price;

            $newPrice = $validated['type'] === 'percentage'
                ? Money::multiply($currentPrice, bcadd('1', bcdiv((string) $validated['value'], '100', 8), 8))
                : Money::add($currentPrice, (string) $validated['value']);

            // The price column is decimal(10, 2): refuse the whole change
            // rather than fail part way with a database error.
            if (Money::compare($newPrice, self::MAX_PRICE) > 0) {
                return redirect()->back()->withErrors(['value' => __('The new price of :name would be above :max. No prices were changed.', [
                    'name' => $product->name,
                    'max' => number_format((float) self::MAX_PRICE, 2),
                ])]);
            }

            // Ensure price does not go below zero
            $newPrices[$product->id] = Money::isNegative($newPrice) ? '0.00' : $newPrice;
        }

        DB::transaction(function () use ($products, $newPrices) {
            foreach ($products as $product) {
                $product->price = $newPrices[$product->id];
                $product->save();
            }
        });

        return redirect()->route('products.index')
            ->with('success', __(':count product(s) price updated successfully.', ['count' => $products->count()]));
    }

    /**
     * Bulk export selected products as CSV.
     */
    public function bulkExport(Request $request): StreamedResponse
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:products,id',
        ]);

        $organizationId = $request->user()->organization_id;

        $products = Product::with(['category', 'location'])
            ->forOrganization($organizationId)
            ->whereIn('id', $validated['ids'])
            ->get();

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="products-export-'.now()->format('Y-m-d').'.csv"',
        ];

        return response()->streamDownload(function () use ($products) {
            $handle = fopen('php://output', 'w');

            // CSV header row
            fputcsv($handle, [
                'ID',
                'SKU',
                'Name',
                'Description',
                'Price',
                'Purchase Price',
                'Currency',
                'Stock',
                'Min Stock',
                'Max Stock',
                'Category',
                'Location',
                'Barcode',
                'Active',
                'Created At',
            ], escape: '');

            foreach ($products as $product) {
                fputcsv($handle, SpreadsheetSafety::neutraliseRow([
                    $product->id,
                    $product->sku,
                    $product->name,
                    $product->description,
                    $product->price,
                    $product->purchase_price,
                    $product->currency,
                    $product->stock,
                    $product->min_stock,
                    $product->max_stock,
                    $product->category?->name,
                    $product->location?->name,
                    $product->barcode,
                    $product->is_active ? 'Yes' : 'No',
                    $product->created_at?->toDateTimeString(),
                ]), escape: '');
            }

            fclose($handle);
        }, 'products-export-'.now()->format('Y-m-d').'.csv', $headers);
    }
}
