<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductCategory;
use App\Domains\Catalog\Services\ProductService;
use App\Domains\Currency\Support\CurrencyTotals;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Support\OrganizationCalendar;
use App\Domains\Platform\Models\ActivityLog;
use App\Domains\Platform\Services\PluginUIService;
use App\Domains\Purchasing\Services\ReorderService;
use App\Domains\Reporting\Services\InventoryAnalyticsService;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Support\CustomerVisibility;
use App\Domains\Sales\Support\PaymentVisibility;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Models\StockTransfer;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Controllers\Controller;
use App\Support\SchedulerHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller for the admin dashboard.
 *
 * Displays main dashboard with statistics, recent activity,
 * and plugin integration points.
 */
class DashboardController extends Controller
{
    /**
     * Display the admin dashboard.
     */
    public function index(): Response|RedirectResponse
    {
        $user = auth()->user();
        $orgId = $user->organization_id;
        if ($orgId === null) {
            return to_route('organizations.none');
        }

        // A dashboard tile must not disclose what the page it summarises would
        // refuse to show. Every figure below is gated on the permission that
        // already guards its own screen: products and orders on their index
        // routes, and the two money aggregates on view_reports, because
        // reports.inventory-valuation and reports.sales-analysis show exactly
        // those numbers and sit behind permission:view_reports.
        //
        // Gating happens here rather than in the template so the values never
        // enter the Inertia payload. It also stops the queries running at all
        // for a user who could not be shown the answer.
        $canViewProducts = $user->hasPermission(Permission::VIEW_PRODUCTS);
        $canViewOrders = $user->hasPermission(Permission::VIEW_ORDERS);
        $canViewReports = $user->hasPermission(Permission::VIEW_REPORTS);
        $canViewActivity = $user->hasPermission(Permission::VIEW_ACTIVITY_LOG);
        // The stock movement chart summarises the stock adjustments ledger,
        // so it needs what that page needs (manage_stock) as well.
        $canViewMovements = $canViewProducts && $user->hasPermission(Permission::MANAGE_STOCK);
        // Receivables are a money aggregate (view_reports, like the others)
        // built from payments (view_payments, like reports.receivables).
        $canViewReceivables = $canViewReports && $user->hasPermission(Permission::VIEW_PAYMENTS);

        // Consolidate the five product-level aggregates (count, active stock
        // value, low-stock count) into one selectRaw round-trip and the three
        // order-level aggregates (count, pending count, month revenue) into
        // another. Categories and locations stay as separate counts because
        // they live in different tables.
        // order_date is a calendar day (stored at UTC midnight); the month is
        // the one today falls in for the organization.
        $today = Carbon::parse(OrganizationCalendar::today($user->organization)->toDateString());
        $monthStart = $today->copy()->startOfMonth();
        $monthEnd = $today->copy()->endOfMonth();

        // The product round-trip carries both the counts (view_products) and
        // the valuation (view_reports), so it runs when either is held and the
        // individual figures are picked out below. Same for orders.
        $productAgg = ($canViewProducts || $canViewReports)
            ? Product::where('organization_id', $orgId)
                ->selectRaw('
                    COUNT(*) as total_count,
                    SUM(CASE WHEN '.Product::lowStockSql().' THEN 1 ELSE 0 END) as low_stock_count
                ')
                ->first()
            : null;

        // Order and money totals count the orders the user may open (their
        // warehouses' and those with none), as the orders and receivables
        // pages list them. A user without a warehouse restriction sees all.
        $accessibleOrders = fn ($query) => app(WarehouseAccessService::class)->scopeOrders($query, $user);

        $orderAgg = ($canViewOrders || $canViewReports)
            ? Order::where('organization_id', $orgId)
                ->tap($accessibleOrders)
                ->selectRaw('
                    COUNT(*) as total_count,
                    SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending_count
                ', ['pending'])
                ->first()
            : null;

        $stats = [];

        if ($canViewProducts) {
            $stats['totalProducts'] = (int) ($productAgg->total_count ?? 0);
            $stats['lowStockProducts'] = (int) ($productAgg->low_stock_count ?? 0);
            $stats['categories'] = ProductCategory::where('organization_id', $orgId)->count();
            // Locations in the user's warehouses, like the locations page.
            $stats['locations'] = ProductLocation::where('organization_id', $orgId)
                ->tap(fn ($query) => app(WarehouseAccessService::class)->scopeLocations($query, $user))
                ->count();
        }

        if ($canViewOrders) {
            $stats['totalOrders'] = (int) ($orderAgg->total_count ?? 0);
            $stats['pendingOrders'] = (int) ($orderAgg->pending_count ?? 0);
        }

        // Money tiles never add up amounts in different currencies. Each
        // headline figure is the organization's currency only; the per-
        // currency breakdown (that currency first, then any other with an
        // amount) travels in stats.byCurrency for the tile to list.
        $currency = Organization::currencyFor($orgId);
        $byCurrency = [];
        $money = function (string $key, iterable $amounts) use (&$stats, &$byCurrency, $currency): void {
            $byCurrency[$key] = CurrencyTotals::list($amounts, $currency);
            $stats[$key] = $byCurrency[$key][0]['amount'];
        };

        if ($canViewReports) {
            // Each product's value is worked out in a subquery and summed
            // outside it. Summing the correlated variant subqueries inside a
            // grouped query fails on some MariaDB releases.
            $productValues = Product::where('organization_id', $orgId)
                ->where('is_active', true)
                ->selectRaw('currency, '.Product::stockValueSql('price').' as stock_value');
            $money('totalValue', DB::query()->fromSub($productValues->toBase(), 'product_values')
                ->groupBy('currency')
                ->selectRaw('currency, COALESCE(SUM(stock_value), 0) as amount')
                ->pluck('amount', 'currency'));

            // Cancelled orders are not sales (as in reports.sales-analysis).
            $money('revenueThisMonth', Order::where('organization_id', $orgId)
                ->tap($accessibleOrders)
                ->where('status', '!=', 'cancelled')
                ->where('order_date', '>=', $monthStart)
                ->where('order_date', '<=', $monthEnd)
                ->groupBy('currency')
                ->selectRaw('currency, COALESCE(SUM(total), 0) as amount')
                ->pluck('amount', 'currency'));

            // The trend compares this month up to today with the same days of
            // last month (the 1st through today's day of the month, capped at
            // its last day): like with like, not a part month against a whole
            // one, and orders dated later this month count on neither side.
            $money('revenueMonthToDate', Order::where('organization_id', $orgId)
                ->tap($accessibleOrders)
                ->where('status', '!=', 'cancelled')
                ->where('order_date', '>=', $monthStart)
                ->where('order_date', '<=', $today->copy()->endOfDay())
                ->groupBy('currency')
                ->selectRaw('currency, COALESCE(SUM(total), 0) as amount')
                ->pluck('amount', 'currency'));
            $lastMonthStart = $monthStart->copy()->subMonthNoOverflow();
            $lastMonthCutoff = $lastMonthStart->copy()
                ->addDays($today->day - 1)
                ->endOfDay()
                ->min($lastMonthStart->copy()->endOfMonth());
            $money('revenueSamePeriodLastMonth', Order::where('organization_id', $orgId)
                ->tap($accessibleOrders)
                ->where('status', '!=', 'cancelled')
                ->where('order_date', '>=', $lastMonthStart)
                ->where('order_date', '<=', $lastMonthCutoff)
                ->groupBy('currency')
                ->selectRaw('currency, COALESCE(SUM(total), 0) as amount')
                ->pluck('amount', 'currency'));
        }

        // Stock idle for 90 days (no sale and no outbound movement), at cost.
        // It is the dead stock report's headline, so it takes that report's
        // permissions; one aggregate query, skipped entirely otherwise.
        if ($canViewReports && $canViewProducts && $canViewOrders) {
            $deadStock = app(InventoryAnalyticsService::class)->deadStockSummary($orgId, 90, now());
            $money('deadStockValue', array_column($deadStock['values_by_currency'], 'amount', 'currency'));
            $stats['deadStockCount'] = $deadStock['product_count'];
        }

        if ($canViewReceivables) {
            // What customers still owe on live orders. Overpaid orders owe
            // nothing (they don't offset others) and cancelled orders are out,
            // as are untracked orders from before payment tracking.
            $money('outstandingReceivables', Order::where('organization_id', $orgId)
                ->tap($accessibleOrders)
                ->where('status', '!=', 'cancelled')
                ->where('payment_status', '!=', 'untracked')
                ->whereColumn('total', '>', 'amount_paid')
                ->groupBy('currency')
                ->selectRaw('currency, SUM(total - amount_paid) as amount')
                ->pluck('amount', 'currency'));
        }

        if ($byCurrency !== []) {
            $stats['byCurrency'] = $byCurrency;
        }

        // Hook: Allow plugins to modify stats
        $stats = apply_filters('dashboard_stats_data', $stats, $user);

        // Action: Stats calculated
        do_action('dashboard_stats_calculated', $stats, $user);

        // Alias kept for plugins written against the name the guide used.
        do_action('dashboard_stats', $stats, $user);

        // Get recent products, with effective_stock: a product sold by
        // variant keeps its stock on the variants, not in products.stock.
        $recentProducts = ! $canViewProducts ? collect() : Product::where('organization_id', $user->organization_id)
            ->withEffectiveStock()
            ->with(['category', 'location'])
            ->latest()
            ->limit(5)
            ->get()
            ->each->append('image_urls');

        // Get low stock products
        $lowStockProducts = ! $canViewProducts ? collect() : Product::where('organization_id', $user->organization_id)
            ->whereRaw(Product::lowStockSql())
            ->withEffectiveStock()
            ->with(['category', 'location'])
            ->orderBy('effective_stock', 'asc')
            ->limit(5)
            ->get()
            ->each->append('image_urls');

        // Recent orders: the ones most recently entered (created_at), so a
        // backdated or imported order just added still shows; each row
        // displays its order date.
        // Only orders the user may open (their warehouses' and those with
        // none), and the invoice address only where the order page shows it.
        $recentOrders = ! $canViewOrders ? collect() : Order::where('organization_id', $user->organization_id)
            ->tap(fn ($query) => app(WarehouseAccessService::class)->scopeOrders($query, $user))
            ->with('items')
            ->latest('created_at')
            ->latest('id')
            ->limit(5)
            ->get();
        PaymentVisibility::hideOnOrders($user, $recentOrders);
        $recentOrders->reject(fn (Order $order) => CustomerVisibility::allowsInvoiceRecipient($user, $order))
            ->each->makeHidden('invoice_sent_to');

        // Get stock value by category. This is reports.category-performance
        // in miniature, so it takes the same permission that page does.
        // Start from the same active products as the valuation tile. A left
        // join keeps uncategorized stock in the breakdown, excludes deleted
        // products through the model scope, and prevents another tenant's
        // category name from entering the payload through a legacy bad link.
        // Values are summed outside the per-product query, as for the tile.
        $stockByCategory = ! $canViewReports ? collect() : DB::query()->fromSub(
            Product::where('products.organization_id', $orgId)
                ->where('products.is_active', true)
                ->leftJoin('product_categories', function ($join) use ($orgId) {
                    $join->on('products.category_id', '=', 'product_categories.id')
                        ->where('product_categories.organization_id', $orgId);
                })
                ->selectRaw('product_categories.id as category_id, product_categories.name as category_name, products.currency as currency, '.Product::stockValueSql('price').' as stock_value')
                ->toBase(),
            'product_values'
        )
            ->selectRaw('category_name as name, category_id as id, currency, COALESCE(SUM(stock_value), 0) as value, COUNT(*) as count')
            ->groupBy('category_id', 'category_name', 'currency')
            ->get()
            // One row per category. Its value is in the organization's
            // currency; `values` lists every currency's own total (the
            // organization's first) rather than adding them together.
            ->groupBy(fn ($row) => $row->id ?? 'uncategorized')
            ->map(function ($rows) use ($currency) {
                $values = CurrencyTotals::list($rows->pluck('value', 'currency'), $currency);

                return [
                    'id' => $rows->first()->id === null ? null : (int) $rows->first()->id,
                    'name' => $rows->first()->name,
                    'value' => $values[0]['amount'],
                    'values' => $values,
                    'count' => (int) $rows->sum('count'),
                ];
            })
            ->values();

        // Get recent activity logs
        $recentActivity = ! $canViewActivity ? collect() : ActivityLog::where('organization_id', $user->organization_id)
            ->with('user')
            ->latest()
            ->limit(10)
            ->get()
            ->map(function ($log) {
                return [
                    'id' => $log->id,
                    // The acting user may have been deleted (or be a system
                    // action with no user); don't 500 the whole dashboard.
                    'user' => $log->user?->name ?? 'System',
                    'action' => $log->action,
                    'description' => $log->description,
                    'created_at' => $log->created_at->diffForHumans(),
                ];
            });

        // Get reorder suggestions (products below reorder point)
        $reorder = app(ReorderService::class);
        $reorderSuggestions = ! $canViewProducts ? collect() : Product::where('organization_id', $user->organization_id)
            ->active()
            ->needsReorder()
            ->withExists('variants')
            ->withEffectiveStock()
            ->with(array_merge(['category'], ReorderService::primarySupplierEagerLoad()))
            ->orderBy('effective_stock', 'asc')
            ->limit(10)
            ->get()
            ->map(function ($product) use ($reorder) {
                $primarySupplier = $reorder->primarySupplier($product);

                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'stock' => $product->total_stock,
                    'reorder_point' => $product->reorder_point,
                    'reorder_quantity' => $product->reorder_quantity,
                    'suggested_quantity' => $reorder->suggestedQuantity($product, $primarySupplier),
                    // Warehouses whose own reorder point triggered this.
                    'warehouses' => array_column($reorder->warehouseShortfalls($product), 'warehouse_name'),
                    'category' => $product->category?->name,
                    'supplier' => $primarySupplier?->name,
                    'supplier_id' => $primarySupplier?->id,
                    'can_quick_reorder' => ! $reorder->requiresVariantSelection($product),
                ];
            });

        // Stock movement over the last 30 days: units in and units out per
        // day, one entry for every day so the chart has no gaps. Moves that
        // add or remove nothing are left out: location transfers (recorded
        // with a zero quantity), kit assembly (components out, kit in), and
        // opening balances entered when a product is created. A `transfer`
        // typed adjustment posted through the API does change stock, so it
        // counts. `total` (net) is kept for plugins that read it.
        $stockMovements = collect();
        if ($canViewMovements) {
            // The organization's last 30 days, not the server's: each day
            // starts at midnight in its time zone. A day's number is found
            // by comparing created_at with where each day starts, which
            // every database does alike.
            $localToday = OrganizationCalendar::today($user->organization);
            $days = collect(range(29, 0))->map(fn (int $daysAgo) => $localToday->subDays($daysAgo));
            $starts = $days->map(fn ($day) => $day->setTimezone(config('app.timezone'))->toDateTimeString());
            $dayNumber = 'CASE';
            for ($i = 1; $i < 30; $i++) {
                $dayNumber .= ' WHEN created_at < ? THEN '.($i - 1);
            }
            $dayNumber .= ' ELSE 29 END';

            // Movements at the user's warehouses only, like the stock
            // adjustments page.
            $byDay = StockAdjustment::where('organization_id', $user->organization_id)
                ->tap(fn ($query) => app(WarehouseAccessService::class)->scopeByLocation($query, $user, 'stock_adjustments.location_id'))
                ->where('created_at', '>=', $starts[0])
                ->where(fn ($query) => $query->whereNull('reference_type')->orWhere('reference_type', '!=', (new StockTransfer)->getMorphClass()))
                ->whereNotIn('type', ['assembly_consumption', 'assembly_production', 'assembly_reversal', ProductService::OPENING_STOCK_TYPE])
                ->selectRaw($dayNumber.' as day_number', $starts->slice(1)->values()->all())
                ->selectRaw('COALESCE(SUM(CASE WHEN adjustment_quantity > 0 THEN adjustment_quantity ELSE 0 END), 0) as units_in')
                ->selectRaw('COALESCE(SUM(CASE WHEN adjustment_quantity < 0 THEN -adjustment_quantity ELSE 0 END), 0) as units_out')
                ->groupBy('day_number')
                ->get()
                ->keyBy(fn ($row) => (int) $row->day_number);

            $stockMovements = $days->map(function ($day, int $number) use ($byDay) {
                $in = (int) ($byDay[$number]->units_in ?? 0);
                $out = (int) ($byDay[$number]->units_out ?? 0);

                return ['date' => $day->toDateString(), 'in' => $in, 'out' => $out, 'total' => $in - $out];
            });
        }

        // Get top products by value
        $topProducts = ! $canViewProducts ? collect() : Product::where('organization_id', $user->organization_id)
            ->where('is_active', true)
            ->whereRaw(Product::effectiveStockSql().' > 0')
            ->selectRaw('id, name, sku, currency, price, '.Product::effectiveStockSql().' as stock, '.Product::stockValueSql('price').' as total_value')
            // Values in different currencies don't rank against each other:
            // products in the organization's currency first, then each other
            // currency's, highest value first within a currency. Each row
            // carries its currency.
            ->orderByRaw('CASE WHEN UPPER(currency) = ? THEN 0 ELSE 1 END', [$currency])
            ->orderByRaw('UPPER(currency)')
            ->orderByRaw(Product::stockValueSql('price').' DESC')
            ->limit(5)
            ->get()
            ->each(function (Product $product) use ($currency) {
                $product->currency = filled($product->currency) ? strtoupper(trim((string) $product->currency)) : $currency;
            });

        // Get widget preferences (default: all visible)
        $defaultWidgets = [
            'stats_overview' => true,
            'revenue_chart' => true,
            'stock_movements' => true,
            'low_stock_alerts' => true,
            'recent_orders' => true,
            'recent_products' => true,
            'top_products' => true,
            'stock_by_category' => true,
            'reorder_suggestions' => true,
        ];
        $widgetPreferences = $user->dashboard_widgets ?? $defaultWidgets;
        // Merge with defaults to ensure any new widgets are visible by default
        $widgetPreferences = array_merge($defaultWidgets, $widgetPreferences);

        // Widget preferences are a display choice, not an access control: the
        // user sets them, so a preference alone can never be what keeps a
        // figure hidden. Turn off anything the permissions do not allow, so a
        // withheld card disappears rather than rendering an empty state that
        // implies the organisation has no orders.
        $widgetAllowed = [
            'stats_overview' => $canViewProducts || $canViewOrders || $canViewReports,
            'revenue_chart' => $canViewProducts || $canViewOrders || $canViewReports,
            'stock_movements' => $canViewMovements,
            'low_stock_alerts' => $canViewProducts,
            'recent_orders' => $canViewOrders,
            'recent_products' => $canViewProducts,
            'top_products' => $canViewProducts,
            'stock_by_category' => $canViewReports,
            'reorder_suggestions' => $canViewProducts,
        ];

        foreach ($widgetAllowed as $widget => $allowed) {
            $widgetPreferences[$widget] = $widgetPreferences[$widget] && $allowed;
        }

        $data = [
            'generatedAt' => now()->toIso8601String(),
            'stats' => $stats,
            // The organization's currency: what the headline money figures are in.
            'currency' => $currency,
            'recentProducts' => $recentProducts,
            'lowStockProducts' => $lowStockProducts,
            'reorderSuggestions' => $reorderSuggestions,
            'recentOrders' => $recentOrders,
            'stockByCategory' => $stockByCategory,
            'recentActivity' => $recentActivity,
            'can' => [
                'viewProducts' => $canViewProducts,
                'viewOrders' => $canViewOrders,
                'viewReports' => $canViewReports,
            ],
            'stockMovements' => $stockMovements,
            // Scheduler / queue health, for the people who can fix the cron.
            'systemWarnings' => $user->is_admin ? app(SchedulerHealth::class)->warnings() : [],
            'topProducts' => $topProducts,
            'widgetPreferences' => $widgetPreferences,
            // Plugin widgets (register_dashboard_widget), gated like the figures
            // above: a widget the user may not see is absent, not empty.
            'pluginWidgets' => app(PluginUIService::class)->getVisibleDashboardWidgets($user),
            'pluginComponents' => [
                'header' => get_page_components('dashboard', 'header'),
                'beforeStats' => get_page_components('dashboard', 'before-stats'),
                'afterStats' => get_page_components('dashboard', 'after-stats'),
                'beforeContent' => get_page_components('dashboard', 'before-content'),
                'afterContent' => get_page_components('dashboard', 'after-content'),
                'widgets' => get_page_components('dashboard', 'widgets'),
                'footer' => get_page_components('dashboard', 'footer'),
            ],
        ];

        // Hook: Allow plugins to modify all dashboard data
        $data = apply_filters('dashboard_page_data', $data, $user);

        // Action: Dashboard viewed
        do_action('dashboard_viewed', $user);

        return Inertia::render('Dashboard', $data);
    }

    /**
     * Update the user's dashboard widget preferences.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function updateWidgets(Request $request): JsonResponse
    {
        $validWidgetKeys = [
            'stats_overview',
            'revenue_chart',
            'stock_movements',
            'low_stock_alerts',
            'recent_orders',
            'recent_products',
            'top_products',
            'stock_by_category',
            'reorder_suggestions',
        ];

        $request->validate([
            'widgets' => ['required', 'array'],
            'widgets.*' => ['boolean'],
        ]);

        // Ensure only valid widget keys are present
        $submittedKeys = array_keys($request->input('widgets'));
        $invalidKeys = array_diff($submittedKeys, $validWidgetKeys);

        if (! empty($invalidKeys)) {
            return response()->json([
                'message' => 'Invalid widget keys: '.implode(', ', $invalidKeys),
                'errors' => ['widgets' => ['Contains invalid widget keys.']],
            ], 422);
        }

        $user = $request->user();
        $user->update([
            'dashboard_widgets' => $request->input('widgets'),
        ]);

        return response()->json(['success' => true]);
    }
}
