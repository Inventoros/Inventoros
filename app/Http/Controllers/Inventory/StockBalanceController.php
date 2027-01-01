<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inventory;

use App\Domains\Stock\Services\StockBalanceService;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Controllers\Controller;
use App\Support\SpreadsheetSafety;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StockBalanceController extends Controller
{
    private const FILTERS = ['search', 'warehouse_id', 'location_id', 'out_of_stock', 'include_zero', 'sort_by', 'sort_dir', 'per_page', 'page'];

    public function index(Request $request, StockBalanceService $stock, WarehouseAccessService $access): Response
    {
        $filters = $this->filters($request);
        if (! array_key_exists('warehouse_id', $filters)) {
            // The warehouse picked in the header, while it still exists and
            // the user still works in it (someone else may have deleted it or
            // removed their access since).
            $active = $request->session()->get('active_warehouse_id');
            $filters['warehouse_id'] = $active !== null
                && $access->accessibleWarehousesQuery($request->user())->whereKey((int) $active)->exists()
                ? $active : null;
        }

        return Inertia::render('Stock/Index', ['balances' => $stock->paginate($request->user(), $filters), 'filters' => $filters]);
    }

    public function api(Request $request, StockBalanceService $stock): JsonResponse
    {
        return response()->json($stock->paginate($request->user(), $this->filters($request)));
    }

    public function export(Request $request, StockBalanceService $stock): StreamedResponse
    {
        $query = $stock->query($request->user(), $this->filters($request));

        return response()->streamDownload(function () use ($query): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['SKU', 'Product', 'Variant', 'Warehouse', 'Location', 'On hand', 'Reserved', 'Available', 'In transit'], escape: '');
            foreach ($query->cursor() as $row) {
                $cells = [$row->sku, $row->product_name, $row->variant_title, $row->warehouse_name, $row->location_name, (int) $row->on_hand, (int) $row->reserved, (int) $row->available, (int) $row->in_transit];
                fputcsv($output, array_map(SpreadsheetSafety::neutralise(...), $cells), escape: '');
            }
            fclose($output);
        }, 'warehouse-stock-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * The query-string filters, each a scalar of the expected kind: a list or
     * a non-numeric id is a field error rather than a server error.
     *
     * @return array<string, mixed>
     */
    private function filters(Request $request): array
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:1000'],
            'warehouse_id' => ['nullable', 'integer'],
            'location_id' => ['nullable', 'integer'],
            'out_of_stock' => ['nullable', 'string', 'max:10'],
            'include_zero' => ['nullable', 'string', 'max:10'],
            'sort_by' => ['nullable', 'string', 'max:50'],
            'sort_dir' => ['nullable', 'string', 'max:10'],
            'per_page' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer'],
        ]);

        return $request->only(self::FILTERS);
    }
}
