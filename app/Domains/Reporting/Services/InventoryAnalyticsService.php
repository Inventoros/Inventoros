<?php

declare(strict_types=1);

namespace App\Domains\Reporting\Services;

use App\Domains\Catalog\Models\Product;
use App\Domains\Currency\Support\CurrencyTotals;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Stock\Services\WarehouseAccessService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Aggregates behind the analytics reports: dead stock, inventory turnover,
 * profit margin, sales by location, valuation by location and ABC analysis.
 *
 * Every figure is computed with aggregate SQL (GROUP BY / SUM / MAX over
 * joined subqueries), never by hydrating rows and looping in PHP. Row lists
 * are capped at reports.max_rows; headline totals are computed over the full
 * set so a capped list never under-reports them. The SQL uses only CASE,
 * COALESCE, MAX, SUM and COUNT, with dates compared as bound parameters, so
 * it runs unchanged on SQLite, MySQL and PostgreSQL.
 *
 * "Sales" throughout means order lines on non-cancelled, non-deleted orders
 * dated inside the period.
 */
class InventoryAnalyticsService
{
    public const DEAD_STOCK_DAYS = [30, 60, 90, 180];

    public const DEAD_STOCK_BASES = ['both', 'sales', 'movement'];

    /** Cumulative revenue share (percent) at which class A and class B end. */
    public const ABC_A_THRESHOLD = 80.0;

    public const ABC_B_THRESHOLD = 95.0;

    /**
     * Cost of goods sold uses order_items.unit_cost, the unit cost recorded
     * when the line was sold (see OrderItem::costAtSale). Lines that predate
     * that column were backfilled from the then-current cost and carry
     * unit_cost_backfilled_at; the reports count those units separately so
     * the pages can flag them as estimates. Lines with no recorded cost count
     * as zero cost and are flagged as missing.
     */
    public const COST_BASIS = 'cost_at_sale';

    /**
     * Per-line cost aggregates of the turnover query.
     */
    private const LINE_COST_AGGREGATES = '
        COALESCE(SUM(order_items.quantity * COALESCE(order_items.unit_cost, 0)), 0) as cogs,
        COALESCE(SUM(CASE WHEN order_items.unit_cost IS NULL THEN order_items.quantity ELSE 0 END), 0) as units_without_cost,
        COALESCE(SUM(CASE WHEN order_items.unit_cost_backfilled_at IS NOT NULL THEN order_items.quantity ELSE 0 END), 0) as units_estimated_cost
    ';

    /**
     * Figures of the sold lines (soldLines() as `sold_lines`) in one currency. A
     * cost recorded in another currency (a dollar product sold in euros) is
     * not comparable, so it counts as missing rather than being subtracted.
     */
    private const SOLD_LINE_AGGREGATES = '
        COALESCE(SUM(sold_lines.quantity), 0) as units,
        COALESCE(SUM(sold_lines.net_revenue), 0) as revenue,
        COALESCE(SUM(CASE WHEN sold_lines.cost_currency = sold_lines.currency THEN sold_lines.quantity * COALESCE(sold_lines.unit_cost, 0) ELSE 0 END), 0) as cogs,
        COALESCE(SUM(CASE WHEN sold_lines.unit_cost IS NULL OR sold_lines.cost_currency <> sold_lines.currency THEN sold_lines.quantity ELSE 0 END), 0) as units_without_cost,
        COALESCE(SUM(CASE WHEN sold_lines.unit_cost_backfilled_at IS NOT NULL AND sold_lines.cost_currency = sold_lines.currency THEN sold_lines.quantity ELSE 0 END), 0) as units_estimated_cost
    ';

    /**
     * A product that keeps its units on its variants, as in
     * Product::effectiveStockSql().
     */
    private const SELLS_BY_VARIANT = '(products.has_variants = TRUE AND EXISTS (SELECT 1 FROM product_variants hv WHERE hv.product_id = products.id AND hv.deleted_at IS NULL))';

    public function maxRows(): int
    {
        return max(1, (int) config('reports.max_rows', 10000));
    }

    // ----------------------------------------------------------------------
    // Dead stock / slow-moving
    // ----------------------------------------------------------------------

    /**
     * Active products with stock on hand and no sale and/or no outbound
     * movement (negative stock adjustment) in the last $days days. Products
     * created inside the window are excluded: they have not had $days days to
     * sell yet.
     *
     * @param  string  $basis  'both' (neither a sale nor an outbound movement), 'sales' or 'movement'
     * @return array{rows: array<int, array<string, mixed>>, summary: array{product_count: int, total_units: int, total_value: float}, truncated: bool}
     */
    public function deadStock(int $organizationId, int $days, string $basis, CarbonInterface $asOf): array
    {
        $base = $this->deadStockBase($organizationId, $days, $basis, $asOf);
        $summary = $this->deadStockSummaryFrom($base, $organizationId);
        $baseCurrency = $summary['currency'];

        $rows = (clone $base)
            ->orderByDesc('tied_up_value')
            ->orderBy('products.id')
            ->limit($this->maxRows())
            ->get()
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'name' => $row->name,
                'sku' => $row->sku,
                'category' => $row->category,
                'location' => $row->location,
                'stock' => (int) $row->stock,
                'unit_cost' => $row->purchase_price === null ? null : (float) $row->purchase_price,
                'cost_missing' => $row->purchase_price === null,
                'tied_up_value' => round((float) $row->tied_up_value, 2),
                // Unit cost and value are in the product's currency.
                'currency' => filled($row->currency) ? strtoupper(trim((string) $row->currency)) : $baseCurrency,
                'last_sale_at' => $row->last_sale_at,
                'last_outbound_at' => $row->last_outbound_at,
            ])
            ->all();

        return [
            'rows' => $rows,
            'summary' => $summary,
            'truncated' => $summary['product_count'] > count($rows),
        ];
    }

    /**
     * Headline dead-stock figures only (one aggregate query), for the
     * dashboard tile.
     *
     * @return array{product_count: int, total_units: int, currency: string, total_value: float, values_by_currency: array<int, array{currency: string, amount: float}>}
     */
    public function deadStockSummary(int $organizationId, int $days, CarbonInterface $asOf): array
    {
        return $this->deadStockSummaryFrom($this->deadStockBase($organizationId, $days, 'both', $asOf), $organizationId);
    }

    private function deadStockBase(int $organizationId, int $days, string $basis, CarbonInterface $asOf): Builder
    {
        $asOf = CarbonImmutable::instance($asOf);
        $cutoff = $asOf->subDays($days);

        $lastSale = $this->salesLines($organizationId, null, $asOf)
            ->whereNotNull('order_items.product_id')
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id as product_id, MAX(orders.order_date) as last_sale_at');

        $lastOutbound = DB::table('stock_adjustments')
            ->where('organization_id', $organizationId)
            ->where('adjustment_quantity', '<', 0)
            ->where('created_at', '<=', $asOf)
            ->groupBy('product_id')
            ->selectRaw('product_id, MAX(created_at) as last_outbound_at');

        $query = DB::table('products')
            ->leftJoinSub($lastSale, 'ls', 'ls.product_id', '=', 'products.id')
            ->leftJoinSub($lastOutbound, 'lo', 'lo.product_id', '=', 'products.id')
            ->leftJoin('product_categories', 'product_categories.id', '=', 'products.category_id')
            ->leftJoin('product_locations', 'product_locations.id', '=', 'products.location_id')
            ->where('products.organization_id', $organizationId)
            ->whereNull('products.deleted_at')
            ->where('products.is_active', true)
            // A product sold by variant counts its active variants' stock.
            ->whereRaw(Product::effectiveStockSql().' > 0')
            ->where('products.created_at', '<=', $cutoff)
            ->selectRaw('
                products.id,
                products.name,
                products.sku,
                product_categories.name as category,
                product_locations.name as location,
                '.Product::effectiveStockSql().' as stock,
                products.purchase_price,
                products.currency,
                '.Product::stockValueSql('purchase_price').' as tied_up_value,
                ls.last_sale_at,
                lo.last_outbound_at
            ');

        if ($basis === 'both' || $basis === 'sales') {
            $query->where(fn (Builder $q) => $q->whereNull('ls.last_sale_at')->orWhere('ls.last_sale_at', '<', $cutoff));
        }

        if ($basis === 'both' || $basis === 'movement') {
            $query->where(fn (Builder $q) => $q->whereNull('lo.last_outbound_at')->orWhere('lo.last_outbound_at', '<', $cutoff));
        }

        return $query;
    }

    /**
     * Counts across every product, value per product currency: total_value
     * is the organization's currency only and values_by_currency lists each
     * currency's own total (that currency first), so amounts in different
     * currencies are never added together.
     *
     * @return array{product_count: int, total_units: int, currency: string, total_value: float, values_by_currency: array<int, array{currency: string, amount: float}>}
     */
    private function deadStockSummaryFrom(Builder $base, int $organizationId): array
    {
        $groups = DB::query()
            ->fromSub(clone $base, 'dead')
            ->groupBy('currency')
            ->selectRaw('currency, COUNT(*) as product_count, COALESCE(SUM(stock), 0) as total_units, COALESCE(SUM(tied_up_value), 0) as total_value')
            ->get();

        $currency = Organization::currencyFor($organizationId);
        $values = CurrencyTotals::list($groups->pluck('total_value', 'currency'), $currency);

        return [
            'product_count' => (int) $groups->sum('product_count'),
            'total_units' => (int) $groups->sum('total_units'),
            'currency' => $currency,
            'total_value' => $values[0]['amount'],
            'values_by_currency' => $values,
        ];
    }

    // ----------------------------------------------------------------------
    // Inventory turnover
    // ----------------------------------------------------------------------

    /**
     * Turnover = COGS / average inventory value; days of inventory =
     * period days / turnover.
     *
     * Average inventory approximation: the product's on-hand units at the
     * END of the period are reconstructed as current stock minus the net of
     * every stock adjustment recorded after the period; units at the START
     * are that closing figure minus the net of adjustments inside the period.
     * Average units = (opening + closing) / 2, each clamped at zero, valued at
     * the current purchase price (the value of stock on hand). Stock changes
     * that bypassed the adjustment ledger are not reflected. A product sold
     * by variant adds up its active variants, each reconstructed from its own
     * stock and adjustments and valued at its own cost (else the product's).
     *
     * COGS = the sum of each sold line's quantity x its unit cost recorded at
     * sale (see COST_BASIS).
     *
     * Money is in the product's currency and never added across currencies:
     * rows carry their `currency` (a category has one per currency), the
     * summary is in the organization's and lists each in `by_currency`.
     * Counts cover every currency.
     *
     * @return array{products: array<int, array<string, mixed>>, categories: array<int, array<string, mixed>>, summary: array<string, mixed>, truncated: bool}
     */
    public function inventoryTurnover(int $organizationId, ReportPeriod $period): array
    {
        $sold = $this->salesLines($organizationId, $period->from, $period->to)
            ->whereNotNull('order_items.product_id')
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id as product_id, SUM(order_items.quantity) as units_sold, '.self::LINE_COST_AGGREGATES);

        $adjustments = DB::table('stock_adjustments')
            ->where('organization_id', $organizationId)
            ->whereNull('product_variant_id')
            ->where('created_at', '>=', $period->startsAt())
            ->groupBy('product_id')
            ->selectRaw(
                'product_id,
                SUM(CASE WHEN created_at > ? THEN adjustment_quantity ELSE 0 END) as after_net,
                SUM(CASE WHEN created_at <= ? THEN adjustment_quantity ELSE 0 END) as within_net',
                [$period->endsAt(), $period->endsAt()]
            );

        $variantAdjustments = DB::table('stock_adjustments')
            ->where('organization_id', $organizationId)
            ->whereNotNull('product_variant_id')
            ->where('created_at', '>=', $period->startsAt())
            ->groupBy('product_variant_id')
            ->selectRaw(
                'product_variant_id,
                SUM(CASE WHEN created_at > ? THEN adjustment_quantity ELSE 0 END) as after_net,
                SUM(CASE WHEN created_at <= ? THEN adjustment_quantity ELSE 0 END) as within_net',
                [$period->endsAt(), $period->endsAt()]
            );

        $clamped = fn (string $units) => "(CASE WHEN {$units} < 0 THEN 0 ELSE {$units} END)";
        $closing = '(products.stock - COALESCE(adj.after_net, 0))';
        $closingClamped = $clamped($closing);
        $openingClamped = $clamped("({$closing} - COALESCE(adj.within_net, 0))");
        $cost = 'COALESCE(products.purchase_price, 0)';

        $variantClosing = '(product_variants.stock - COALESCE(vadj.after_net, 0))';
        $variantClosingClamped = $clamped($variantClosing);
        $variantOpeningClamped = $clamped("({$variantClosing} - COALESCE(vadj.within_net, 0))");

        $variantStock = DB::table('product_variants')
            ->join('products as vp', 'vp.id', '=', 'product_variants.product_id')
            ->leftJoinSub($variantAdjustments, 'vadj', 'vadj.product_variant_id', '=', 'product_variants.id')
            ->where('vp.organization_id', $organizationId)
            ->where('product_variants.is_active', true)
            ->whereNull('product_variants.deleted_at')
            ->groupBy('product_variants.product_id')
            ->selectRaw("
                product_variants.product_id as product_id,
                SUM({$variantOpeningClamped}) as opening_units,
                SUM({$variantClosingClamped}) as closing_units,
                SUM((({$variantOpeningClamped} + {$variantClosingClamped}) / 2.0) * COALESCE(product_variants.purchase_price, vp.purchase_price, 0)) as average_value,
                MAX(CASE WHEN vadj.product_variant_id IS NULL THEN 0 ELSE 1 END) as adjusted
            ");

        $byVariant = fn (string $column, string $own) => '(CASE WHEN '.self::SELLS_BY_VARIANT." THEN COALESCE(variant_stock.{$column}, 0) ELSE {$own} END)";
        $currency = Organization::currencyFor($organizationId);

        $base = DB::table('products')
            ->leftJoinSub($sold, 'sold', 'sold.product_id', '=', 'products.id')
            ->leftJoinSub($adjustments, 'adj', 'adj.product_id', '=', 'products.id')
            ->leftJoinSub($variantStock, 'variant_stock', 'variant_stock.product_id', '=', 'products.id')
            ->leftJoin('product_categories', 'product_categories.id', '=', 'products.category_id')
            ->where('products.organization_id', $organizationId)
            ->whereNull('products.deleted_at')
            ->where(fn (Builder $q) => $q
                ->where('sold.units_sold', '>', 0)
                // A product sold by variant counts its active variants' stock.
                ->orWhereRaw(Product::effectiveStockSql().' > 0')
                ->orWhereNotNull('adj.product_id')
                ->orWhere('variant_stock.adjusted', 1))
            ->selectRaw("
                products.id,
                products.name,
                products.sku,
                products.category_id,
                product_categories.name as category,
                COALESCE(sold.units_sold, 0) as units_sold,
                {$this->currencySql('products.currency')} as currency,
                {$byVariant('opening_units', $openingClamped)} as opening_units,
                {$byVariant('closing_units', $closingClamped)} as closing_units,
                {$byVariant('average_value', "((({$openingClamped}) + ({$closingClamped})) / 2.0) * {$cost}")} as average_value,
                COALESCE(sold.cogs, 0) as cogs,
                COALESCE(sold.units_without_cost, 0) as units_without_cost,
                COALESCE(sold.units_estimated_cost, 0) as units_estimated_cost
            ", [$currency]);

        $days = $period->days();

        $products = $this->baseCurrencyFirst(DB::query()->fromSub(clone $base, 't'), 't.currency', $currency)
            ->orderByDesc('t.cogs')
            ->orderBy('t.id')
            ->limit($this->maxRows())
            ->get()
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'name' => $row->name,
                'sku' => $row->sku,
                'category' => $row->category,
                'currency' => $row->currency,
                'units_sold' => (int) $row->units_sold,
                'opening_units' => round((float) $row->opening_units, 2),
                'closing_units' => round((float) $row->closing_units, 2),
            ] + $this->turnoverFigures((float) $row->cogs, (float) $row->average_value, $days))
            ->all();

        $categories = $this->baseCurrencyFirst(DB::query()->fromSub(clone $base, 't'), 't.currency', $currency)
            ->groupBy('t.category_id', 't.category', 't.currency')
            ->selectRaw('t.category_id as category_id, t.category as category, t.currency as currency, COUNT(*) as products, SUM(t.units_sold) as units_sold, SUM(t.cogs) as cogs, SUM(t.average_value) as average_value')
            ->orderByDesc('cogs')
            ->limit($this->maxRows())
            ->get()
            ->map(fn ($row) => [
                'category_id' => $row->category_id === null ? null : (int) $row->category_id,
                'category' => $row->category,
                'currency' => $row->currency,
                'products' => (int) $row->products,
                'units_sold' => (int) $row->units_sold,
            ] + $this->turnoverFigures((float) $row->cogs, (float) $row->average_value, $days))
            ->all();

        $totals = $this->baseCurrencyFirst(DB::query()->fromSub(clone $base, 't'), 't.currency', $currency)
            ->groupBy('t.currency')
            ->selectRaw('t.currency as currency, COUNT(*) as products, COALESCE(SUM(t.cogs), 0) as cogs, COALESCE(SUM(t.average_value), 0) as average_value,
                COALESCE(SUM(t.units_without_cost), 0) as units_without_cost, COALESCE(SUM(t.units_estimated_cost), 0) as units_estimated_cost')
            ->get();
        $byCurrency = $this->withBaseCurrency(
            $totals->map(fn ($row) => [
                'currency' => $row->currency,
                'products' => (int) $row->products,
            ] + $this->turnoverFigures((float) $row->cogs, (float) $row->average_value, $days))->all(),
            ['currency' => $currency, 'products' => 0] + $this->turnoverFigures(0.0, 0.0, $days),
        );

        return [
            'products' => $products,
            'categories' => $categories,
            'summary' => [
                'products' => (int) $totals->sum('products'),
                'period_days' => $days,
                'units_without_cost' => (int) $totals->sum('units_without_cost'),
                'units_estimated_cost' => (int) $totals->sum('units_estimated_cost'),
                'by_currency' => $byCurrency,
            ] + $byCurrency[0],
            'truncated' => (int) $totals->sum('products') > count($products),
            'cost_basis' => self::COST_BASIS,
        ];
    }

    /** @return array{cogs: float, average_value: float, turnover: float|null, days_of_inventory: float|null} */
    private function turnoverFigures(float $cogs, float $averageValue, int $days): array
    {
        $ratio = $averageValue > 0 ? $cogs / $averageValue : null;

        return [
            'cogs' => round($cogs, 2),
            'average_value' => round($averageValue, 2),
            'turnover' => $ratio === null ? null : round($ratio, 2),
            'days_of_inventory' => $ratio !== null && $ratio > 0 ? round($days / $ratio, 1) : null,
        ];
    }

    // ----------------------------------------------------------------------
    // Profit margin
    // ----------------------------------------------------------------------

    /**
     * Revenue (what the goods were sold for: after line and order discounts,
     * before tax and shipping; see soldLines()), COGS at the unit cost
     * recorded at sale (see COST_BASIS), gross margin and margin % per product
     * and per category. Lines with no recorded cost count as zero cost and are
     * flagged; backfilled (estimated) costs are counted and flagged too.
     *
     * Money is never added across currencies: there is a row per product (or
     * category) and order currency, the organization's first, and the summary
     * is in the organization's with each currency in `by_currency`. Counts
     * in the summary cover every currency.
     *
     * @return array{products: array<int, array<string, mixed>>, categories: array<int, array<string, mixed>>, summary: array<string, mixed>, cost_basis: string, truncated: bool}
     */
    public function profitMargin(int $organizationId, ReportPeriod $period, ?User $viewer = null): array
    {
        $currency = Organization::currencyFor($organizationId);
        $lines = fn () => $this->baseCurrencyFirst(
            DB::query()->fromSub($this->soldLines($organizationId, $period, $currency, $viewer), 'sold_lines'),
            'sold_lines.currency',
            $currency,
        );

        $products = $lines()
            ->groupBy('sold_lines.product_id', 'sold_lines.currency')
            ->selectRaw('
                sold_lines.product_id as product_id,
                sold_lines.currency as currency,
                COALESCE(MAX(sold_lines.product_name), MAX(sold_lines.line_name)) as name,
                COALESCE(MAX(sold_lines.product_sku), MAX(sold_lines.line_sku)) as sku,
                MAX(sold_lines.category) as category,
                '.self::SOLD_LINE_AGGREGATES)
            ->orderByDesc('revenue')
            ->limit($this->maxRows())
            ->get()
            ->map(fn ($row) => [
                'product_id' => $row->product_id === null ? null : (int) $row->product_id,
                'name' => $row->name,
                'sku' => $row->sku,
                'category' => $row->category,
                'currency' => $row->currency,
            ] + $this->marginFigures($row))
            ->all();

        $categories = $lines()
            ->groupBy('sold_lines.category_id', 'sold_lines.category', 'sold_lines.currency')
            ->selectRaw('sold_lines.category_id as category_id, sold_lines.category as category, sold_lines.currency as currency, '.self::SOLD_LINE_AGGREGATES)
            ->orderByDesc('revenue')
            ->limit($this->maxRows())
            ->get()
            ->map(fn ($row) => [
                'category_id' => $row->category_id === null ? null : (int) $row->category_id,
                'category' => $row->category,
                'currency' => $row->currency,
            ] + $this->marginFigures($row))
            ->all();

        $totals = $lines()
            ->groupBy('sold_lines.currency')
            ->selectRaw('sold_lines.currency as currency, COUNT(DISTINCT sold_lines.product_id) as products, '.self::SOLD_LINE_AGGREGATES)
            ->get();
        $byCurrency = $this->withBaseCurrency(
            $totals->map(fn ($row) => ['currency' => $row->currency] + $this->marginFigures($row))->all(),
            ['currency' => $currency] + $this->marginFigures((object) [
                'units' => 0, 'revenue' => 0, 'cogs' => 0, 'units_without_cost' => 0, 'units_estimated_cost' => 0,
            ]),
        );
        $withoutCost = (int) $totals->sum('units_without_cost');
        $estimatedCost = (int) $totals->sum('units_estimated_cost');

        return [
            'products' => $products,
            'categories' => $categories,
            'summary' => [
                'units' => (int) $totals->sum('units'),
                'units_without_cost' => $withoutCost,
                'cost_missing' => $withoutCost > 0,
                'units_estimated_cost' => $estimatedCost,
                'cost_estimated' => $estimatedCost > 0,
                'by_currency' => $byCurrency,
            ] + $byCurrency[0],
            'cost_basis' => self::COST_BASIS,
            'truncated' => (int) $totals->sum('products') > count($products),
        ];
    }

    /** @return array{units: int, revenue: float, cogs: float, margin: float, margin_pct: float|null, units_without_cost: int, cost_missing: bool, units_estimated_cost: int, cost_estimated: bool} */
    private function marginFigures(object $row): array
    {
        $revenue = (float) $row->revenue;
        $cogs = (float) $row->cogs;
        $margin = $revenue - $cogs;
        $missing = (int) $row->units_without_cost;

        return [
            'units' => (int) $row->units,
            'revenue' => round($revenue, 2),
            'cogs' => round($cogs, 2),
            'margin' => round($margin, 2),
            'margin_pct' => $revenue > 0 ? round($margin / $revenue * 100, 2) : null,
            'units_without_cost' => $missing,
            'cost_missing' => $missing > 0,
            'units_estimated_cost' => (int) $row->units_estimated_cost,
            'cost_estimated' => (int) $row->units_estimated_cost > 0,
        ];
    }

    // ----------------------------------------------------------------------
    // Sales by warehouse / location
    // ----------------------------------------------------------------------

    /**
     * Sales (order totals, as on the Sales Analysis report) by the order's
     * warehouse, and units + line totals by the sold product's assigned
     * location, each with the previous equal-length period and its delta %.
     * One row per warehouse (or location) and order currency, the
     * organization's currency first: sales in different currencies are never
     * added together.
     *
     * @param  array<int, int>|null  $warehouseIds  The viewer's accessible warehouses
     *                                              (WarehouseAccessService::accessibleWarehouseIds); null = unrestricted.
     *                                              A restricted viewer sees only those warehouses and their locations,
     *                                              never the "no warehouse" groups.
     * @return array{byWarehouse: array<int, array<string, mixed>>, byLocation: array<int, array<string, mixed>>, previousPeriod: array{date_from: string, date_to: string}}
     */
    public function salesByLocation(int $organizationId, ReportPeriod $period, ?array $warehouseIds = null): array
    {
        $previous = $period->previous();
        $currency = Organization::currencyFor($organizationId);
        $orderCurrency = $this->currencySql('orders.currency');

        $warehouses = fn (ReportPeriod $p) => $this->baseCurrencyFirst(DB::query()->fromSub($this->salesOrders($organizationId, $p->from, $p->to)
            ->leftJoin('warehouses', function (JoinClause $join) use ($organizationId) {
                $join->on('warehouses.id', '=', 'orders.warehouse_id')
                    ->where('warehouses.organization_id', '=', $organizationId);
            })
            ->when($warehouseIds !== null, fn (Builder $q) => $q->whereIn('orders.warehouse_id', $warehouseIds))
            ->selectRaw("orders.warehouse_id as id, warehouses.name as name, {$orderCurrency} as currency, orders.total as total", [$currency]), 'sales'), 'sales.currency', $currency)
            ->groupBy('sales.id', 'sales.name', 'sales.currency')
            ->selectRaw('sales.id as id, sales.name as name, sales.currency as currency, COUNT(*) as orders, COALESCE(SUM(sales.total), 0) as revenue')
            ->orderByDesc('revenue')
            ->limit($this->maxRows())
            ->get();

        $locations = fn (ReportPeriod $p) => $this->baseCurrencyFirst(DB::query()->fromSub($this->salesLines($organizationId, $p->from, $p->to)
            ->leftJoin('products', function (JoinClause $join) use ($organizationId) {
                $join->on('products.id', '=', 'order_items.product_id')
                    ->where('products.organization_id', '=', $organizationId);
            })
            ->leftJoin('product_locations', function (JoinClause $join) use ($organizationId) {
                $join->on('product_locations.id', '=', 'products.location_id')
                    ->where('product_locations.organization_id', '=', $organizationId);
            })
            ->leftJoin('warehouses', function (JoinClause $join) use ($organizationId) {
                $join->on('warehouses.id', '=', 'product_locations.warehouse_id')
                    ->where('warehouses.organization_id', '=', $organizationId);
            })
            ->when($warehouseIds !== null, fn (Builder $q) => $q->whereIn('product_locations.warehouse_id', $warehouseIds))
            ->selectRaw("product_locations.id as id, product_locations.name as name, warehouses.name as warehouse, {$orderCurrency} as currency, orders.id as order_id, order_items.quantity as quantity, order_items.total as total", [$currency]), 'sales'), 'sales.currency', $currency)
            ->groupBy('sales.id', 'sales.name', 'sales.warehouse', 'sales.currency')
            ->selectRaw('sales.id as id, sales.name as name, sales.warehouse as warehouse, sales.currency as currency, COUNT(DISTINCT sales.order_id) as orders, COALESCE(SUM(sales.quantity), 0) as units, COALESCE(SUM(sales.total), 0) as revenue')
            ->orderByDesc('revenue')
            ->limit($this->maxRows())
            ->get();

        return [
            'byWarehouse' => $this->mergeWithPrevious($warehouses($period), $warehouses($previous), 'warehouse_id', false),
            'byLocation' => $this->mergeWithPrevious($locations($period), $locations($previous), 'location_id', true),
            'previousPeriod' => $previous->toFilters(),
        ];
    }

    /**
     * Headline sales figures for a period, with the same basis as the Sales
     * Analysis summary (orders dated in the period, cancelled ones left out).
     * With a viewer, only the orders they may open (their warehouses' and
     * those with none).
     *
     * @return array{total_orders: int, total_revenue: float, total_items_sold: int, average_order_value: float}
     */
    public function salesSummary(int $organizationId, ReportPeriod $period, ?string $currency = null, ?User $viewer = null): array
    {
        $accessible = fn (Builder $query) => $viewer === null ? $query : app(WarehouseAccessService::class)->scopeOrders($query, $viewer);

        $orders = DB::table('orders')
            ->where('organization_id', $organizationId)
            ->whereNull('deleted_at')
            ->where('status', '!=', 'cancelled')
            ->whereBetween('order_date', [$period->from, $period->to])
            ->tap($accessible)
            // Revenue (and the average) only in $currency when one is given:
            // amounts in different currencies are never added together.
            ->selectRaw(
                $currency === null
                    ? 'COUNT(*) as total_orders, COUNT(*) as currency_orders, COALESCE(SUM(total), 0) as total_revenue'
                    : 'COUNT(*) as total_orders, SUM(CASE WHEN UPPER(COALESCE(currency, ?)) = ? THEN 1 ELSE 0 END) as currency_orders, COALESCE(SUM(CASE WHEN UPPER(COALESCE(currency, ?)) = ? THEN total ELSE 0 END), 0) as total_revenue',
                $currency === null ? [] : [strtoupper($currency), strtoupper($currency), strtoupper($currency), strtoupper($currency)],
            )
            ->first();

        $items = (int) DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.organization_id', $organizationId)
            ->whereNull('orders.deleted_at')
            ->where('orders.status', '!=', 'cancelled')
            ->whereBetween('orders.order_date', [$period->from, $period->to])
            ->tap($accessible)
            ->sum('order_items.quantity');

        $count = (int) $orders->total_orders;
        $currencyCount = (int) $orders->currency_orders;
        $revenue = (float) $orders->total_revenue;

        return [
            'total_orders' => $count,
            'total_revenue' => round($revenue, 2),
            'total_items_sold' => $items,
            'average_order_value' => $currencyCount > 0 ? round($revenue / $currencyCount, 2) : 0.0,
        ];
    }

    public static function deltaPct(float $current, float $previous): ?float
    {
        if ($previous == 0.0) {
            return null;
        }

        return round(($current - $previous) / abs($previous) * 100, 1);
    }

    /**
     * @param  Collection<int, object>  $current
     * @param  Collection<int, object>  $previous
     * @return array<int, array<string, mixed>>
     */
    private function mergeWithPrevious($current, $previous, string $idKey, bool $withUnits): array
    {
        $key = fn ($row) => ($row->id === null ? 'none' : (string) $row->id).'|'.$row->currency;
        $previousByKey = $previous->keyBy($key);

        $rows = [];
        foreach ($current as $row) {
            $rows[$key($row)] = $row;
        }
        // Keep groups that sold only in the previous period, so a location
        // whose sales dropped to zero shows as -100% rather than vanishing.
        foreach ($previous as $row) {
            if (! isset($rows[$key($row)])) {
                $rows[$key($row)] = (object) ['id' => $row->id, 'name' => $row->name, 'warehouse' => $row->warehouse ?? null, 'currency' => $row->currency, 'orders' => 0, 'units' => 0, 'revenue' => 0];
            }
        }

        return array_values(array_map(function ($row) use ($previousByKey, $key, $idKey, $withUnits) {
            $prev = $previousByKey->get($key($row));
            $revenue = round((float) $row->revenue, 2);
            $prevRevenue = $prev === null ? 0.0 : round((float) $prev->revenue, 2);

            $out = [
                $idKey => $row->id === null ? null : (int) $row->id,
                'name' => $row->name,
                'currency' => $row->currency,
                'orders' => (int) $row->orders,
                'revenue' => $revenue,
                'previous_orders' => $prev === null ? 0 : (int) $prev->orders,
                'previous_revenue' => $prevRevenue,
                'delta_pct' => self::deltaPct($revenue, $prevRevenue),
            ];

            if ($withUnits) {
                $out['warehouse'] = $row->warehouse ?? null;
                $out['units'] = (int) $row->units;
                $out['previous_units'] = $prev === null ? 0 : (int) $prev->units;
            }

            return $out;
        }, $rows));
    }

    // ----------------------------------------------------------------------
    // Valuation by location
    // ----------------------------------------------------------------------

    /**
     * On-hand units and their cost / retail value per stock location, from the
     * per-location stock tables. Units a product holds beyond its per-location
     * allocations are reported as one unallocated row (location_id null). A
     * product sold by variant counts its active variants, each from its own
     * bins and at its own price and cost, as the valuation totals do.
     *
     * @param  array<int, int>|null  $warehouseIds  The viewer's accessible warehouses; null = unrestricted.
     *                                              A restricted viewer sees only locations in those
     *                                              warehouses and no unallocated row.
     * @return array<int, array<string, mixed>>
     */
    public function valuationByLocation(int $organizationId, ?array $warehouseIds = null): array
    {
        $currency = Organization::currencyFor($organizationId);

        $products = fn (JoinClause $join, string $key) => $join->on('products.id', '=', $key)
            ->where('products.organization_id', '=', $organizationId)
            ->whereNull('products.deleted_at')
            ->where('products.is_active', '=', true);

        $bins = DB::table('product_location_stocks')
            ->join('products', fn (JoinClause $join) => $products($join, 'product_location_stocks.product_id'))
            ->where('product_location_stocks.organization_id', $organizationId)
            ->whereRaw('NOT '.self::SELLS_BY_VARIANT)
            ->selectRaw('products.id as product_id, products.currency as currency, product_location_stocks.location_id as location_id,
                product_location_stocks.quantity as quantity, COALESCE(products.purchase_price, 0) as unit_cost, COALESCE(products.price, 0) as unit_price');
        $variantBins = DB::table('variant_location_stocks')
            ->join('product_variants', 'product_variants.id', '=', 'variant_location_stocks.product_variant_id')
            ->join('products', fn (JoinClause $join) => $products($join, 'product_variants.product_id'))
            ->where('variant_location_stocks.organization_id', $organizationId)
            ->where('products.has_variants', true)
            ->where('product_variants.is_active', true)
            ->whereNull('product_variants.deleted_at')
            ->selectRaw('products.id as product_id, products.currency as currency, variant_location_stocks.location_id as location_id,
                variant_location_stocks.quantity as quantity, COALESCE(product_variants.purchase_price, products.purchase_price, 0) as unit_cost,
                COALESCE(product_variants.price, products.price, 0) as unit_price');

        $rows = DB::query()->fromSub($bins->unionAll($variantBins), 'bins')
            ->join('product_locations', function (JoinClause $join) use ($organizationId) {
                $join->on('product_locations.id', '=', 'bins.location_id')
                    ->where('product_locations.organization_id', '=', $organizationId);
            })
            ->leftJoin('warehouses', function (JoinClause $join) use ($organizationId) {
                $join->on('warehouses.id', '=', 'product_locations.warehouse_id')
                    ->where('warehouses.organization_id', '=', $organizationId);
            })
            ->when($warehouseIds !== null, fn (Builder $q) => $q->whereIn('product_locations.warehouse_id', $warehouseIds))
            ->groupBy('product_locations.id', 'product_locations.name', 'warehouses.name', 'bins.currency')
            ->selectRaw('
                product_locations.id as location_id,
                product_locations.name as location,
                warehouses.name as warehouse,
                bins.currency as currency,
                COUNT(DISTINCT bins.product_id) as products,
                COALESCE(SUM(bins.quantity), 0) as quantity,
                COALESCE(SUM(bins.quantity * bins.unit_cost), 0) as cost_value,
                COALESCE(SUM(bins.quantity * bins.unit_price), 0) as retail_value
            ')
            ->get()
            ->groupBy('location_id')
            ->map(fn (Collection $group) => $this->locationValuationRow(
                (int) $group->first()->location_id,
                $group->first()->location,
                $group->first()->warehouse,
                $group,
                $currency,
            ))
            ->sort(fn (array $a, array $b) => [$b['cost_value'], $a['location_id']] <=> [$a['cost_value'], $b['location_id']])
            ->take($this->maxRows())
            ->values()
            ->all();

        if ($warehouseIds !== null) {
            return $rows;
        }

        $allocated = DB::table('product_location_stocks')
            ->where('organization_id', $organizationId)
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity) as quantity');

        $variantAllocated = DB::table('variant_location_stocks')
            ->where('organization_id', $organizationId)
            ->groupBy('product_variant_id')
            ->selectRaw('product_variant_id, SUM(quantity) as quantity');

        $held = DB::table('products')
            ->leftJoinSub($allocated, 'alloc', 'alloc.product_id', '=', 'products.id')
            ->where('products.organization_id', $organizationId)
            ->whereNull('products.deleted_at')
            ->where('products.is_active', true)
            ->whereRaw('NOT '.self::SELLS_BY_VARIANT)
            ->selectRaw('products.id as product_id, products.currency as currency, products.stock - COALESCE(alloc.quantity, 0) as remainder,
                COALESCE(products.purchase_price, 0) as unit_cost, COALESCE(products.price, 0) as unit_price');
        $variantHeld = DB::table('product_variants')
            ->join('products', fn (JoinClause $join) => $products($join, 'product_variants.product_id'))
            ->leftJoinSub($variantAllocated, 'alloc', 'alloc.product_variant_id', '=', 'product_variants.id')
            ->where('products.has_variants', true)
            ->where('product_variants.is_active', true)
            ->whereNull('product_variants.deleted_at')
            ->selectRaw('products.id as product_id, products.currency as currency, product_variants.stock - COALESCE(alloc.quantity, 0) as remainder,
                COALESCE(product_variants.purchase_price, products.purchase_price, 0) as unit_cost,
                COALESCE(product_variants.price, products.price, 0) as unit_price');

        $positive = '(CASE WHEN held.remainder > 0 THEN held.remainder ELSE 0 END)';

        $unallocated = DB::query()->fromSub($held->unionAll($variantHeld), 'held')
            ->groupBy('held.currency')
            ->selectRaw("
                held.currency as currency,
                COUNT(DISTINCT CASE WHEN held.remainder > 0 THEN held.product_id END) as products,
                COALESCE(SUM({$positive}), 0) as quantity,
                COALESCE(SUM({$positive} * held.unit_cost), 0) as cost_value,
                COALESCE(SUM({$positive} * held.unit_price), 0) as retail_value
            ")
            ->get();

        if ((int) $unallocated->sum('quantity') > 0) {
            $rows[] = $this->locationValuationRow(null, null, null, $unallocated, $currency);
        }

        return $rows;
    }

    /**
     * One valuation-by-location row from its per-currency groups: counts
     * across every product, cost and retail value in the organization's
     * currency, and `values` listing each currency's own (that one first).
     *
     * @param  Collection<int, object>  $groups
     * @return array<string, mixed>
     */
    private function locationValuationRow(?int $locationId, ?string $location, ?string $warehouse, Collection $groups, string $currency): array
    {
        $values = CurrencyTotals::breakdown($groups, $currency, ['cost_value', 'retail_value'], ['products', 'quantity']);

        return [
            'location_id' => $locationId,
            'location' => $location,
            'warehouse' => $warehouse,
            'products' => (int) $groups->sum('products'),
            'quantity' => (int) $groups->sum('quantity'),
            'currency' => $currency,
            'cost_value' => $values[0]['cost_value'],
            'retail_value' => $values[0]['retail_value'],
            'values' => $values,
        ];
    }

    // ----------------------------------------------------------------------
    // ABC analysis
    // ----------------------------------------------------------------------

    /**
     * Rank products by revenue (after discounts, before tax; see soldLines())
     * in the period and classify them by cumulative share: A while the share BEFORE the product
     * is under 80%, B while it is under 95%, C after that. The cumulative
     * pass runs in PHP over the already-aggregated, capped product list; the
     * grand total comes from SQL over every line, so shares stay correct
     * even when the list is capped (anything past the cap is class C).
     *
     * Products are ranked within each order currency, the organization's
     * first; the summary and total_revenue are the organization's currency
     * and totals_by_currency lists each currency's own total.
     *
     * @return array{rows: array<int, array<string, mixed>>, summary: array<string, array{count: int, revenue: float, share_pct: float}>, currency: string, total_revenue: float, totals_by_currency: array<int, array{currency: string, amount: float}>, truncated: bool}
     */
    public function abcAnalysis(int $organizationId, ReportPeriod $period, ?User $viewer = null): array
    {
        $currency = Organization::currencyFor($organizationId);
        $lines = fn () => $this->baseCurrencyFirst(
            DB::query()->fromSub($this->soldLines($organizationId, $period, $currency, $viewer), 'sold_lines'),
            'sold_lines.currency',
            $currency,
        );

        $totals = $lines()
            ->groupBy('sold_lines.currency')
            ->selectRaw('sold_lines.currency as currency, COALESCE(SUM(sold_lines.net_revenue), 0) as revenue, COUNT(DISTINCT sold_lines.product_id) as products')
            ->get()
            ->keyBy('currency');

        $ranked = $lines()
            ->groupBy('sold_lines.product_id', 'sold_lines.currency')
            ->havingRaw('SUM(sold_lines.net_revenue) > 0')
            ->selectRaw('
                sold_lines.product_id as product_id,
                sold_lines.currency as currency,
                COALESCE(MAX(sold_lines.product_name), MAX(sold_lines.line_name)) as name,
                COALESCE(MAX(sold_lines.product_sku), MAX(sold_lines.line_sku)) as sku,
                SUM(sold_lines.quantity) as units,
                SUM(sold_lines.net_revenue) as revenue
            ')
            ->orderByDesc('revenue')
            ->orderBy('sold_lines.product_id')
            ->limit($this->maxRows())
            ->get();

        $summary = [];
        foreach (['A', 'B', 'C'] as $class) {
            $summary[$class] = ['count' => 0, 'revenue' => 0.0, 'share_pct' => 0.0];
        }

        $rows = [];
        $running = 0.0;
        $total = 0.0;
        $ranking = null;
        foreach ($ranked as $row) {
            if ($row->currency !== $ranking) {
                $ranking = $row->currency;
                $running = 0.0;
                $total = (float) ($totals->get($ranking)->revenue ?? 0);
            }

            $revenue = (float) $row->revenue;
            $before = $total > 0 ? $running / $total * 100 : 100.0;
            $class = $before < self::ABC_A_THRESHOLD ? 'A' : ($before < self::ABC_B_THRESHOLD ? 'B' : 'C');
            $running += $revenue;

            $rows[] = [
                'product_id' => $row->product_id === null ? null : (int) $row->product_id,
                'name' => $row->name,
                'sku' => $row->sku,
                'currency' => $row->currency,
                'units' => (int) $row->units,
                'revenue' => round($revenue, 2),
                'share_pct' => $total > 0 ? round($revenue / $total * 100, 2) : 0.0,
                'cumulative_pct' => $total > 0 ? round($running / $total * 100, 2) : 0.0,
                'class' => $class,
            ];

            if ($row->currency === $currency) {
                $summary[$class]['count']++;
                $summary[$class]['revenue'] += $revenue;
            }
        }

        $total = (float) ($totals->get($currency)->revenue ?? 0);
        foreach ($summary as $class => $figures) {
            $summary[$class]['revenue'] = round($figures['revenue'], 2);
            $summary[$class]['share_pct'] = $total > 0 ? round($figures['revenue'] / $total * 100, 2) : 0.0;
        }

        return [
            'rows' => $rows,
            'summary' => $summary,
            'currency' => $currency,
            'total_revenue' => round($total, 2),
            'totals_by_currency' => CurrencyTotals::list($totals->map(fn ($row) => $row->revenue), $currency),
            // Products that earned nothing are not ranked, so fewer rows than
            // products only means a cut list once the cap is reached.
            'truncated' => count($rows) >= $this->maxRows() && (int) $totals->sum('products') > count($rows),
        ];
    }

    // ----------------------------------------------------------------------
    // Shared query bases
    // ----------------------------------------------------------------------

    /**
     * The period's sold lines with what each one earned (net_revenue): its
     * subtotal less its line discount less its share of the order discount,
     * before tax and shipping. The order discount is what orders.discount_amount
     * holds beyond the line discounts, and it is shared across all lines in
     * proportion to their nets, as order totals, tax and refunds do (LineTax).
     *
     * `currency` is the order's, `cost_currency` the product's, in which
     * order_items.unit_cost was recorded.
     */
    private function soldLines(int $organizationId, ReportPeriod $period, string $currency, ?User $viewer = null): Builder
    {
        $orderNets = $this->salesLines($organizationId, $period->from, $period->to, $viewer)
            ->groupBy('order_items.order_id')
            ->selectRaw('order_items.order_id as order_id, SUM(order_items.subtotal - order_items.discount_amount) as net, SUM(order_items.discount_amount) as line_discount');

        $net = '(order_items.subtotal - order_items.discount_amount)';
        $orderDiscount = '(orders.discount_amount - order_nets.line_discount)';
        // x 1.0: SQLite would divide whole amounts as integers.
        $netRevenue = "(CASE
            WHEN {$orderDiscount} <= 0 OR order_nets.net <= 0 THEN {$net}
            WHEN {$orderDiscount} >= order_nets.net THEN 0
            ELSE {$net} - {$net} * 1.0 * {$orderDiscount} / order_nets.net
        END)";
        $orderCurrency = $this->currencySql('orders.currency');
        $productCurrency = $this->currencySql('products.currency');

        return $this->salesLines($organizationId, $period->from, $period->to, $viewer)
            ->joinSub($orderNets, 'order_nets', 'order_nets.order_id', '=', 'orders.id')
            ->leftJoin('products', function (JoinClause $join) use ($organizationId) {
                $join->on('products.id', '=', 'order_items.product_id')
                    ->where('products.organization_id', '=', $organizationId);
            })
            ->leftJoin('product_categories', 'product_categories.id', '=', 'products.category_id')
            ->selectRaw("
                order_items.product_id as product_id,
                order_items.product_name as line_name,
                order_items.sku as line_sku,
                products.name as product_name,
                products.sku as product_sku,
                products.category_id as category_id,
                product_categories.name as category,
                order_items.quantity as quantity,
                order_items.unit_cost as unit_cost,
                order_items.unit_cost_backfilled_at as unit_cost_backfilled_at,
                {$netRevenue} as net_revenue,
                {$orderCurrency} as currency,
                CASE WHEN products.id IS NULL THEN {$orderCurrency} ELSE {$productCurrency} END as cost_currency
            ", [$currency, $currency, $currency]);
    }

    /**
     * SQL for an upper-case currency code; a blank one is the organization's,
     * bound to its one placeholder. Select it in a subquery and group by the
     * column: PostgreSQL does not see two bound copies as the same expression.
     */
    private function currencySql(string $column): string
    {
        return "UPPER(COALESCE(NULLIF(TRIM({$column}), ''), ?))";
    }

    /** Order by currency: the organization's first, the others alphabetically. */
    private function baseCurrencyFirst(Builder $query, string $column, string $currency): Builder
    {
        return $query->orderByRaw("CASE WHEN {$column} = ? THEN 0 ELSE 1 END", [$currency])->orderBy($column);
    }

    /**
     * Per-currency figures (organization's currency first), with its entry
     * added when it has none.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $empty
     * @return array<int, array<string, mixed>>
     */
    private function withBaseCurrency(array $rows, array $empty): array
    {
        return ($rows[0]['currency'] ?? null) === $empty['currency'] ? $rows : [$empty, ...$rows];
    }

    /**
     * Order lines on the organization's non-cancelled, non-deleted orders in
     * [from, to]; with a viewer, only on the orders they may open (their
     * warehouses' and those with none).
     */
    private function salesLines(int $organizationId, ?CarbonInterface $from, CarbonInterface $to, ?User $viewer = null): Builder
    {
        $query = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.organization_id', $organizationId)
            ->whereNull('orders.deleted_at')
            ->where('orders.status', '!=', 'cancelled')
            ->where('orders.order_date', '<=', $to);

        if ($from !== null) {
            $query->where('orders.order_date', '>=', $from);
        }

        if ($viewer !== null) {
            app(WarehouseAccessService::class)->scopeOrders($query, $viewer);
        }

        return $query;
    }

    private function salesOrders(int $organizationId, CarbonInterface $from, CarbonInterface $to): Builder
    {
        return DB::table('orders')
            ->where('orders.organization_id', $organizationId)
            ->whereNull('orders.deleted_at')
            ->where('orders.status', '!=', 'cancelled')
            ->whereBetween('orders.order_date', [$from, $to]);
    }
}
