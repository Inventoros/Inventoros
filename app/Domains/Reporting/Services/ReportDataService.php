<?php

declare(strict_types=1);

namespace App\Domains\Reporting\Services;

use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\TokenAbilities;
use App\Domains\Organizations\Support\OrganizationCalendar;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Support\Search;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Service for executing custom report queries.
 *
 * Builds and executes database queries based on report configuration,
 * supporting multiple data sources, column selection, filtering, and sorting.
 */
class ReportDataService
{
    /**
     * Valid filter operators.
     */
    private const VALID_OPERATORS = [
        'eq',
        'neq',
        'gt',
        'lt',
        'gte',
        'lte',
        'contains',
        'starts_with',
        'ends_with',
        'is_null',
        'is_not_null',
    ];

    /**
     * Get all available data sources with their column definitions.
     *
     * @return array<string, array{label: string, columns: array<string, array{label: string, type: string, currency_column?: string}>}>
     */
    public function getAvailableDataSources(): array
    {
        $sources = [
            'products' => [
                'label' => 'Products',
                'columns' => [
                    'name' => ['label' => 'Name', 'type' => 'string'],
                    'sku' => ['label' => 'SKU', 'type' => 'string'],
                    'stock' => ['label' => 'Stock', 'type' => 'number'],
                    'price' => ['label' => 'Price', 'type' => 'currency', 'currency_column' => 'currency'],
                    'purchase_price' => ['label' => 'Purchase Price', 'type' => 'currency', 'currency_column' => 'currency'],
                    'currency' => ['label' => 'Currency', 'type' => 'string'],
                    'category_name' => ['label' => 'Category', 'type' => 'string'],
                    'location_name' => ['label' => 'Location', 'type' => 'string'],
                    'type' => ['label' => 'Type', 'type' => 'string'],
                    'is_active' => ['label' => 'Active', 'type' => 'boolean'],
                    'created_at' => ['label' => 'Created', 'type' => 'date'],
                ],
            ],
            'orders' => [
                'label' => 'Orders',
                'columns' => [
                    'order_number' => ['label' => 'Order Number', 'type' => 'string'],
                    'customer_name' => ['label' => 'Customer', 'type' => 'string'],
                    'status' => ['label' => 'Status', 'type' => 'string'],
                    'total' => ['label' => 'Total', 'type' => 'currency', 'currency_column' => 'currency'],
                    'subtotal' => ['label' => 'Subtotal', 'type' => 'currency', 'currency_column' => 'currency'],
                    'tax' => ['label' => 'Tax', 'type' => 'currency', 'currency_column' => 'currency'],
                    'currency' => ['label' => 'Currency', 'type' => 'string'],
                    'order_date' => ['label' => 'Order Date', 'type' => 'date'],
                    'created_at' => ['label' => 'Created', 'type' => 'date'],
                ],
            ],
            'stock_adjustments' => [
                'label' => 'Stock Adjustments',
                'columns' => [
                    'product_name' => ['label' => 'Product', 'type' => 'string'],
                    'product_sku' => ['label' => 'SKU', 'type' => 'string'],
                    'type' => ['label' => 'Type', 'type' => 'string'],
                    'quantity' => ['label' => 'Quantity', 'type' => 'number'],
                    'reason' => ['label' => 'Reason', 'type' => 'string'],
                    'created_at' => ['label' => 'Date', 'type' => 'date'],
                ],
            ],
            'customers' => [
                'label' => 'Customers',
                'columns' => [
                    'name' => ['label' => 'Name', 'type' => 'string'],
                    'email' => ['label' => 'Email', 'type' => 'string'],
                    'phone' => ['label' => 'Phone', 'type' => 'string'],
                    'company' => ['label' => 'Company', 'type' => 'string'],
                    'orders_count' => ['label' => 'Orders', 'type' => 'number'],
                    'created_at' => ['label' => 'Created', 'type' => 'date'],
                ],
            ],
            'suppliers' => [
                'label' => 'Suppliers',
                'columns' => [
                    'name' => ['label' => 'Name', 'type' => 'string'],
                    'email' => ['label' => 'Email', 'type' => 'string'],
                    'phone' => ['label' => 'Phone', 'type' => 'string'],
                    'products_count' => ['label' => 'Products', 'type' => 'number'],
                    'created_at' => ['label' => 'Created', 'type' => 'date'],
                ],
            ],
            'purchase_orders' => [
                'label' => 'Purchase Orders',
                'columns' => [
                    'po_number' => ['label' => 'PO Number', 'type' => 'string'],
                    'supplier_name' => ['label' => 'Supplier', 'type' => 'string'],
                    'status' => ['label' => 'Status', 'type' => 'string'],
                    'total' => ['label' => 'Total', 'type' => 'currency', 'currency_column' => 'currency'],
                    'currency' => ['label' => 'Currency', 'type' => 'string'],
                    'exchange_rate' => ['label' => 'Exchange Rate', 'type' => 'number'],
                    'converted_total' => ['label' => 'Total (Organization Currency)', 'type' => 'currency'],
                    'order_date' => ['label' => 'Order Date', 'type' => 'date'],
                    'created_at' => ['label' => 'Created', 'type' => 'date'],
                ],
            ],
        ];

        // Hook: let plugins register additional report data sources. Each entry
        // is keyed by source slug with {label, columns} matching the built-in
        // shape; a matching `report_query_{source}` handler (see executeReport)
        // supplies the rows.
        return apply_filters('report_data_sources', $sources);
    }

    /**
     * Execute a report query based on configuration.
     *
     *
     * @throws \InvalidArgumentException
     */
    public function executeReport(
        User $user,
        int $organizationId,
        string $dataSource,
        array $columns,
        ?array $filters = null,
        ?array $sort = null
    ): Collection {
        // Enforce the per-source view permission on top of view_reports, so a
        // reporting role can't export customer PII / supplier contacts /
        // financials it isn't otherwise allowed to read. Checked against the
        // acting (viewing) user, so a SHARED report re-checks each viewer.
        $this->authorizeDataSource($user, $dataSource);

        if (! $this->isValidDataSource($dataSource)) {
            throw new \InvalidArgumentException("Invalid data source: {$dataSource}");
        }

        // Money columns that are not in the organization's currency need each
        // row's own, whether or not the report shows it.
        $columns = [...array_values($columns), ...$this->rowCurrencyColumns($dataSource, $columns)];

        $rows = match ($dataSource) {
            'products' => $this->queryProducts($organizationId, $columns, $filters, $sort),
            'orders' => $this->queryOrders($user, $organizationId, $columns, $filters, $sort),
            'stock_adjustments' => $this->queryStockAdjustments($user, $organizationId, $columns, $filters, $sort),
            'customers' => $this->queryCustomers($user, $organizationId, $columns, $filters, $sort),
            'suppliers' => $this->querySuppliers($organizationId, $columns, $filters, $sort),
            'purchase_orders' => $this->queryPurchaseOrders($organizationId, $columns, $filters, $sort),
            // Plugin-registered source: a plugin that added it via the
            // report_data_sources filter resolves the rows here. The filter
            // returns null when no handler is registered.
            default => $this->executePluginDataSource($organizationId, $dataSource, $columns, $filters, $sort),
        };

        // Built-in sources cap in SQL; this also bounds plugin sources that
        // ignore the limit.
        return $rows->take($this->maxRows())->values();
    }

    /**
     * The columns holding the currency of the selected money columns (their
     * `currency_column`) that are not selected themselves. A `currency` column
     * without that marker is in the organization's currency.
     *
     * @param  array<int|string, string>  $columns
     * @return array<int, string>
     */
    public function rowCurrencyColumns(string $dataSource, array $columns): array
    {
        $definitions = $this->getAvailableDataSources()[$dataSource]['columns'] ?? [];

        $needed = [];
        foreach ($columns as $column) {
            $currencyColumn = $definitions[$column]['currency_column'] ?? null;
            if ($currencyColumn !== null) {
                $needed[] = $currencyColumn;
            }
        }

        return array_values(array_diff(array_unique($needed), $columns));
    }

    /**
     * The view permission each tenant data source requires beyond view_reports.
     * Sources without an entry (e.g. stock_adjustments, plugin sources) remain
     * gated by view_reports alone.
     */
    private const SOURCE_PERMISSION = [
        'products' => 'view_products',
        'orders' => 'view_orders',
        'customers' => 'view_customers',
        'suppliers' => 'view_suppliers',
        'purchase_orders' => 'view_purchase_orders',
    ];

    /**
     * Every permission needed to see a report over this data source:
     * view_reports plus the source's own view permission, if it has one.
     *
     * @return array<int, string>
     */
    public static function viewPermissionsFor(string $dataSource): array
    {
        return array_values(array_filter(['view_reports', self::SOURCE_PERMISSION[$dataSource] ?? null]));
    }

    /**
     * Hard row cap applied to every report query, so a report over a huge
     * tenant can't materialise an unbounded result set into memory (OOM) or
     * time out. Configurable via reports.max_rows.
     */
    private function maxRows(): int
    {
        return (int) config('reports.max_rows', 10000);
    }

    /**
     * @throws AuthorizationException When the user lacks the source's view permission.
     */
    private function authorizeDataSource(User $user, string $dataSource): void
    {
        $permission = self::SOURCE_PERMISSION[$dataSource] ?? null;

        // The route checks only view_reports against a scoped token; the
        // source permission must be allowed by the token too.
        if ($permission !== null && (! $user->hasPermission($permission)
            || ! TokenAbilities::tokenAllows($user->currentAccessToken())($permission))) {
            throw new AuthorizationException(
                "You do not have permission to report on the {$dataSource} data source."
            );
        }
    }

    /**
     * Resolve a plugin-registered data source through its query hook.
     *
     * @throws \InvalidArgumentException When no plugin handler is registered.
     */
    private function executePluginDataSource(
        int $organizationId,
        string $dataSource,
        array $columns,
        ?array $filters,
        ?array $sort
    ): Collection {
        $result = apply_filters(
            "report_query_{$dataSource}",
            null,
            $organizationId,
            $columns,
            $filters,
            $sort
        );

        if (! $result instanceof Collection) {
            throw new \InvalidArgumentException("No query handler registered for data source: {$dataSource}");
        }

        return $result;
    }

    /**
     * Check if a data source is valid.
     */
    public function isValidDataSource(string $dataSource): bool
    {
        // Includes plugin-registered sources via the report_data_sources filter.
        return array_key_exists($dataSource, $this->getAvailableDataSources());
    }

    /**
     * Get valid columns for a data source.
     *
     * @return array<string>
     */
    public function getValidColumns(string $dataSource): array
    {
        $sources = $this->getAvailableDataSources();

        return array_keys($sources[$dataSource]['columns'] ?? []);
    }

    /**
     * Query products data source.
     */
    private function queryProducts(int $organizationId, array $columns, ?array $filters, ?array $sort): Collection
    {
        // Expose the computed quantity as a numeric column so selections,
        // bound filters and sorting use exactly the same stock definition.
        $integerType = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) ? 'SIGNED' : 'INTEGER';
        $stock = DB::table('products')->select('products.*')
            ->selectRaw('CAST('.Product::effectiveStockSql()." AS {$integerType}) AS report_stock");
        $query = DB::query()->fromSub($stock, 'products')
            ->leftJoin('product_categories', 'products.category_id', '=', 'product_categories.id')
            ->leftJoin('product_locations', 'products.location_id', '=', 'product_locations.id')
            ->where('products.organization_id', $organizationId)
            ->whereNull('products.deleted_at');

        // Map report columns to database columns
        $columnMap = [
            'name' => 'products.name',
            'sku' => 'products.sku',
            'stock' => 'products.report_stock as stock',
            'price' => 'products.price',
            'purchase_price' => 'products.purchase_price',
            'currency' => 'products.currency',
            'category_name' => 'product_categories.name as category_name',
            'location_name' => 'product_locations.name as location_name',
            'type' => 'products.tracking_type as type',
            'is_active' => 'products.is_active',
            'created_at' => 'products.created_at',
        ];

        // Map for filters/sort (raw column references without aliases)
        $filterMap = [
            'name' => 'products.name',
            'sku' => 'products.sku',
            'stock' => 'products.report_stock',
            'price' => 'products.price',
            'purchase_price' => 'products.purchase_price',
            'currency' => 'products.currency',
            'category_name' => 'product_categories.name',
            'location_name' => 'product_locations.name',
            'type' => 'products.tracking_type',
            'is_active' => 'products.is_active',
            'created_at' => 'products.created_at',
        ];

        $selectColumns = $this->buildSelectColumns($columns, $columnMap);
        $query->select($selectColumns);

        $this->applyFilters($query, 'products', $filters, $filterMap, $organizationId);
        $this->applySorting($query, $sort, $filterMap);

        return $query->limit($this->maxRows())->get();
    }

    /**
     * Query orders data source.
     */
    private function queryOrders(User $user, int $organizationId, array $columns, ?array $filters, ?array $sort): Collection
    {
        $query = DB::table('orders')
            ->where('orders.organization_id', $organizationId)
            ->whereNull('orders.deleted_at');

        // The orders the user may see on the orders list: those with no
        // warehouse and those in one of their warehouses.
        app(WarehouseAccessService::class)->scopeOrders($query, $user);

        $columnMap = [
            'order_number' => 'orders.order_number',
            'customer_name' => 'orders.customer_name',
            'status' => 'orders.status',
            'total' => 'orders.total',
            'subtotal' => 'orders.subtotal',
            'tax' => 'orders.tax',
            'currency' => 'orders.currency',
            'order_date' => 'orders.order_date',
            'created_at' => 'orders.created_at',
        ];

        $filterMap = [
            'order_number' => 'orders.order_number',
            'customer_name' => 'orders.customer_name',
            'status' => 'orders.status',
            'total' => 'orders.total',
            'subtotal' => 'orders.subtotal',
            'tax' => 'orders.tax',
            'currency' => 'orders.currency',
            'order_date' => 'orders.order_date',
            'created_at' => 'orders.created_at',
        ];

        $selectColumns = $this->buildSelectColumns($columns, $columnMap);
        $query->select($selectColumns);

        $this->applyFilters($query, 'orders', $filters, $filterMap, $organizationId);
        $this->applySorting($query, $sort, $filterMap);

        return $query->limit($this->maxRows())->get();
    }

    /**
     * Query stock adjustments data source.
     */
    private function queryStockAdjustments(User $user, int $organizationId, array $columns, ?array $filters, ?array $sort): Collection
    {
        $query = DB::table('stock_adjustments')
            ->leftJoin('products', 'stock_adjustments.product_id', '=', 'products.id')
            ->where('stock_adjustments.organization_id', $organizationId);

        app(WarehouseAccessService::class)->scopeByLocation($query, $user, 'stock_adjustments.location_id');

        $columnMap = [
            'product_name' => 'products.name as product_name',
            'product_sku' => 'products.sku as product_sku',
            'type' => 'stock_adjustments.type',
            'quantity' => 'stock_adjustments.adjustment_quantity as quantity',
            'reason' => 'stock_adjustments.reason',
            'created_at' => 'stock_adjustments.created_at',
        ];

        $filterMap = [
            'product_name' => 'products.name',
            'product_sku' => 'products.sku',
            'type' => 'stock_adjustments.type',
            'quantity' => 'stock_adjustments.adjustment_quantity',
            'reason' => 'stock_adjustments.reason',
            'created_at' => 'stock_adjustments.created_at',
        ];

        $selectColumns = $this->buildSelectColumns($columns, $columnMap);
        $query->select($selectColumns);

        $this->applyFilters($query, 'stock_adjustments', $filters, $filterMap, $organizationId);
        $this->applySorting($query, $sort, $filterMap);

        return $query->limit($this->maxRows())->get();
    }

    /**
     * Query customers data source.
     */
    private function queryCustomers(User $user, int $organizationId, array $columns, ?array $filters, ?array $sort): Collection
    {
        $customers = DB::table('customers')->where('customers.organization_id', $organizationId);

        // The count is a column of its own, so it can be selected, filtered
        // and sorted on in any combination.
        // It counts only the orders the viewer may see, as the orders source.
        if (self::countsOrders($columns, $filters, $sort)) {
            $customers->select('customers.*')->selectSub(
                app(WarehouseAccessService::class)->scopeOrders(
                    DB::table('orders')
                        ->whereColumn('orders.customer_id', 'customers.id')
                        ->whereNull('orders.deleted_at'),
                    $user,
                )->selectRaw('COUNT(orders.id)'),
                'report_orders_count'
            );
        }

        $query = DB::query()->fromSub($customers, 'customers')
            ->whereNull('customers.deleted_at');

        $columnMap = [
            'name' => 'customers.name',
            'email' => 'customers.email',
            'phone' => 'customers.phone',
            'company' => 'customers.company_name as company',
            'orders_count' => 'customers.report_orders_count as orders_count',
            'created_at' => 'customers.created_at',
        ];

        $filterMap = [
            'name' => 'customers.name',
            'email' => 'customers.email',
            'phone' => 'customers.phone',
            'company' => 'customers.company_name',
            'orders_count' => 'customers.report_orders_count',
            'created_at' => 'customers.created_at',
        ];

        $selectColumns = $this->buildSelectColumns($columns, $columnMap);
        $query->select($selectColumns);

        $this->applyFilters($query, 'customers', $filters, $filterMap, $organizationId);
        $this->applySorting($query, $sort, $filterMap);

        return $query->limit($this->maxRows())->get();
    }

    /**
     * Query suppliers data source.
     */
    private function querySuppliers(int $organizationId, array $columns, ?array $filters, ?array $sort): Collection
    {
        $suppliers = DB::table('suppliers')->where('suppliers.organization_id', $organizationId);

        if (self::usesField('products_count', $columns, $filters, $sort)) {
            $suppliers->select('suppliers.*')->selectSub(
                // Deleted products are no longer the supplier's, as on the
                // supplier's own page.
                DB::table('product_supplier')
                    ->join('products', 'products.id', '=', 'product_supplier.product_id')
                    ->whereColumn('product_supplier.supplier_id', 'suppliers.id')
                    ->whereNull('products.deleted_at')
                    ->selectRaw('COUNT(product_supplier.product_id)'),
                'report_products_count'
            );
        }

        $query = DB::query()->fromSub($suppliers, 'suppliers')
            ->whereNull('suppliers.deleted_at');

        $columnMap = [
            'name' => 'suppliers.name',
            'email' => 'suppliers.email',
            'phone' => 'suppliers.phone',
            'products_count' => 'suppliers.report_products_count as products_count',
            'created_at' => 'suppliers.created_at',
        ];

        $filterMap = [
            'name' => 'suppliers.name',
            'email' => 'suppliers.email',
            'phone' => 'suppliers.phone',
            'products_count' => 'suppliers.report_products_count',
            'created_at' => 'suppliers.created_at',
        ];

        $selectColumns = $this->buildSelectColumns($columns, $columnMap);
        $query->select($selectColumns);

        $this->applyFilters($query, 'suppliers', $filters, $filterMap, $organizationId);
        $this->applySorting($query, $sort, $filterMap);

        return $query->limit($this->maxRows())->get();
    }

    /**
     * Whether a report selects, filters on or sorts by a field.
     */
    /**
     * Whether a customers report uses the order count, which depends on the
     * viewer's warehouses.
     */
    public static function countsOrders(array $columns, ?array $filters, ?array $sort): bool
    {
        return self::usesField('orders_count', $columns, $filters, $sort);
    }

    private static function usesField(string $field, array $columns, ?array $filters, ?array $sort): bool
    {
        return in_array($field, $columns, true)
            || in_array($field, array_column($filters ?? [], 'field'), true)
            || ($sort['field'] ?? null) === $field;
    }

    /**
     * Query purchase orders data source.
     */
    private function queryPurchaseOrders(int $organizationId, array $columns, ?array $filters, ?array $sort): Collection
    {
        $query = DB::table('purchase_orders')
            // Constrain the supplier join to the same organization so a PO whose
            // supplier_id was set to another tenant's id (defence in depth
            // alongside the org-scoped request rule) resolves supplier_name to
            // null rather than leaking the foreign supplier's name.
            ->leftJoin('suppliers', function ($join) use ($organizationId) {
                $join->on('purchase_orders.supplier_id', '=', 'suppliers.id')
                    ->where('suppliers.organization_id', '=', $organizationId);
            })
            ->where('purchase_orders.organization_id', $organizationId)
            ->whereNull('purchase_orders.deleted_at');

        // converted_total: the total in the organization's currency. A PO in
        // that currency has no snapshot, so its own total is used; a foreign
        // one without a recorded rate stays empty rather than mixing
        // currencies.
        $organizationCurrency = Organization::currencyFor($organizationId);
        $organizationCurrency = preg_match('/^[A-Z]{3}\z/', $organizationCurrency) === 1 ? $organizationCurrency : 'USD';
        $convertedTotal = DB::raw('CASE WHEN purchase_orders.exchange_rate IS NOT NULL THEN purchase_orders.converted_total WHEN UPPER(purchase_orders.currency) = \''.$organizationCurrency.'\' THEN purchase_orders.total ELSE NULL END');

        $columnMap = [
            'po_number' => 'purchase_orders.po_number',
            'supplier_name' => 'suppliers.name as supplier_name',
            'status' => 'purchase_orders.status',
            'total' => 'purchase_orders.total',
            'currency' => 'purchase_orders.currency',
            'exchange_rate' => 'purchase_orders.exchange_rate',
            'converted_total' => DB::raw($convertedTotal->getValue(DB::connection()->getQueryGrammar()).' as converted_total'),            'order_date' => 'purchase_orders.order_date',
            'created_at' => 'purchase_orders.created_at',
        ];

        $filterMap = [
            'po_number' => 'purchase_orders.po_number',
            'supplier_name' => 'suppliers.name',
            'status' => 'purchase_orders.status',
            'total' => 'purchase_orders.total',
            'currency' => 'purchase_orders.currency',
            'exchange_rate' => 'purchase_orders.exchange_rate',
            'converted_total' => $convertedTotal,
            'order_date' => 'purchase_orders.order_date',
            'created_at' => 'purchase_orders.created_at',
        ];

        $selectColumns = $this->buildSelectColumns($columns, $columnMap);
        $query->select($selectColumns);

        $this->applyFilters($query, 'purchase_orders', $filters, $filterMap, $organizationId);
        $this->applySorting($query, $sort, $filterMap);

        return $query->limit($this->maxRows())->get();
    }

    /**
     * Build SELECT column expressions from requested columns.
     */
    private function buildSelectColumns(array $columns, array $columnMap): array
    {
        $selectColumns = [];

        foreach ($columns as $column) {
            if (isset($columnMap[$column])) {
                $selectColumns[] = $columnMap[$column];
            }
        }

        return $selectColumns;
    }

    /**
     * Apply WHERE filters to a query.
     *
     * @param  Builder  $query
     */
    private function applyFilters($query, string $dataSource, ?array $filters, array $filterMap, int $organizationId): void
    {
        if (empty($filters)) {
            return;
        }

        $columns = $this->getAvailableDataSources()[$dataSource]['columns'] ?? [];
        // Days and times in a filter are the organization's, like the
        // dashboard's periods.
        $timezone = OrganizationCalendar::timezone(Organization::find($organizationId));

        foreach ($filters as $filter) {
            $field = $filter['field'] ?? null;
            $operator = $filter['operator'] ?? null;
            $value = $filter['value'] ?? null;

            if (! $field || ! $operator || ! isset($filterMap[$field])) {
                continue;
            }

            if (! in_array($operator, self::VALID_OPERATORS, true)) {
                continue;
            }

            $this->applyFilterCondition($query, $filterMap[$field], $operator, $value, (string) ($columns[$field]['type'] ?? 'string'), $timezone);
        }
    }

    /** SQL operators of the filters that compare a column with a value. */
    private const COMPARISONS = ['eq' => '=', 'neq' => '!=', 'gt' => '>', 'lt' => '<', 'gte' => '>=', 'lte' => '<='];

    /**
     * Date columns that hold a calendar day rather than a moment, so a day
     * compares with them as it is, in no time zone. An order's order date is
     * a timestamp column but holds a day at midnight (the order forms pick a
     * date, and a new order takes the organization's today).
     */
    private const DAY_COLUMNS = ['orders.order_date', 'purchase_orders.order_date'];

    /**
     * Apply a single filter condition to a query.
     *
     * @param  Builder  $query
     * @param  string|Expression  $dbColumn
     * @param  mixed  $value
     * @param  string  $type  the column's type: string, number, currency, boolean or date
     */
    private function applyFilterCondition($query, $dbColumn, string $operator, $value, string $type, DateTimeZone $timezone): void
    {
        if (isset(self::COMPARISONS[$operator])) {
            $this->applyComparison($query, $dbColumn, $operator, $value, $type, $timezone);

            return;
        }

        match ($operator) {
            'contains' => $this->whereLike($query, $dbColumn, '%'.Search::escape((string) $value).'%'),
            'starts_with' => $this->whereLike($query, $dbColumn, Search::escape((string) $value).'%'),
            'ends_with' => $this->whereLike($query, $dbColumn, '%'.Search::escape((string) $value)),
            'is_null' => $query->whereNull($dbColumn),
            'is_not_null' => $query->whereNotNull($dbColumn),
            default => null,
        };
    }

    /**
     * A LIKE match in which `%` and `_` typed by the user are plain
     * characters (the pattern is escaped with Search::escape()), ignoring
     * case on every database, as LIKE already does on MySQL and SQLite.
     *
     * @param  Builder  $query
     * @param  string|Expression  $dbColumn
     */
    private function whereLike($query, $dbColumn, string $pattern): void
    {
        $pgsql = $query->getConnection()->getDriverName() === 'pgsql';
        $column = $query->getGrammar()->wrap($dbColumn);

        $query->whereRaw(
            ($pgsql ? '('.$column.')::text ilike' : $column.' like').' ? escape \''.Search::ESCAPE.'\'',
            [$pattern],
        );
    }

    /**
     * Compare a column with a value read as the column's type. Databases
     * disagree on a value of another type (PostgreSQL fails, MySQL reads it
     * as zero), so a value that cannot be read as that type is left out, as
     * is a greater/less than comparison with no value yet. "Equals" and "not
     * equals" with no value mean empty and not empty.
     *
     * @param  Builder  $query
     * @param  string|Expression  $dbColumn
     * @param  mixed  $value
     */
    private function applyComparison($query, $dbColumn, string $operator, $value, string $type, DateTimeZone $timezone): void
    {
        $sqlOperator = self::COMPARISONS[$operator];

        if ($value === null || ($value === '' && $type !== 'string')) {
            match ($operator) {
                'eq' => $query->whereNull($dbColumn),
                'neq' => $query->whereNotNull($dbColumn),
                default => null,
            };

            return;
        }

        if ($type === 'date') {
            $this->applyDateComparison($query, $dbColumn, $operator, trim((string) $value), $timezone);

            return;
        }

        if ($type === 'number' || $type === 'currency') {
            $number = $this->decimal($value);

            if ($number !== null) {
                // Cast, so a count or stock column takes a fraction or a
                // number too big for it, and compares as numbers everywhere.
                $query->where($dbColumn, $sqlOperator, DB::raw("CAST('{$number}' AS DECIMAL(30, 10))"));
            }

            return;
        }

        if ($type === 'boolean') {
            $boolean = is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($boolean !== null) {
                $query->where($dbColumn, $sqlOperator, $boolean);
            }

            return;
        }

        $query->where($dbColumn, $sqlOperator, $value);
    }

    /**
     * Compare a date column with a day (YYYY-MM-DD), which covers the whole
     * day whatever time the row carries, or with a date and time. On a
     * timestamp column, stored in UTC, the day and a time without an offset
     * are the organization's.
     *
     * @param  Builder  $query
     * @param  string|Expression  $dbColumn
     */
    private function applyDateComparison($query, $dbColumn, string $operator, string $value, DateTimeZone $timezone): void
    {
        $moments = ! in_array($dbColumn, self::DAY_COLUMNS, true);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            // Only something that starts with a full date; a bare word or
            // number could otherwise be read as a relative time.
            if (preg_match('/^\d{4}[-\/.]?\d{2}[-\/.]?\d{2}/', $value) !== 1) {
                return;
            }

            try {
                $moment = CarbonImmutable::parse($value, $moments ? $timezone : null)->utc()->format('Y-m-d H:i:s');
            } catch (\Throwable) {
                return;
            }

            $query->where($dbColumn, self::COMPARISONS[$operator], $moment);

            return;
        }

        [$year, $month, $date] = array_map('intval', explode('-', $value));
        if ($year < 1 || ! checkdate($month, $date, $year)) {
            return;
        }

        // No database date goes past year 9999.
        $nextDay = $value === '9999-12-31' ? $value : CarbonImmutable::createFromFormat('!Y-m-d', $value)->addDay()->format('Y-m-d');
        $start = $value;

        if ($moments) {
            // The UTC moments the organization's day starts and the next one
            // does, which a time zone change can make 23 or 25 hours apart.
            $start = CarbonImmutable::createFromFormat('!Y-m-d', $value, $timezone)->utc()->format('Y-m-d H:i:s');
            $nextDay = $nextDay === $value ? $start : CarbonImmutable::createFromFormat('!Y-m-d', $nextDay, $timezone)->utc()->format('Y-m-d H:i:s');
        }

        match ($operator) {
            'eq' => $query->where($dbColumn, '>=', $start)->where($dbColumn, '<', $nextDay),
            'neq' => $query->where(fn ($q) => $q->where($dbColumn, '<', $start)->orWhere($dbColumn, '>=', $nextDay)),
            'gt' => $query->where($dbColumn, '>=', $nextDay),
            'gte' => $query->where($dbColumn, '>=', $start),
            'lt' => $query->where($dbColumn, '<', $start),
            'lte' => $query->where($dbColumn, '<', $nextDay),
            default => null,
        };
    }

    /**
     * A numeric filter value as a plain decimal string, limited to what any
     * database's DECIMAL(30, 10) holds; null when it is not a number.
     */
    private function decimal(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : $value;

        if (! is_numeric($value)) {
            return null;
        }

        if (preg_match('/^-?\d{1,18}(\.\d{1,10})?$/', (string) $value) === 1) {
            return (string) $value;
        }

        $limit = 999999999999999999.0;
        $number = max(-$limit, min($limit, (float) $value));

        return number_format($number, 10, '.', '');
    }

    /**
     * Apply sorting to a query.
     *
     * @param  Builder  $query
     */
    private function applySorting($query, ?array $sort, array $filterMap): void
    {
        if (empty($sort) || ! isset($sort['field']) || ! isset($filterMap[$sort['field']])) {
            return;
        }

        $direction = in_array($sort['direction'] ?? 'asc', ['asc', 'desc'], true)
            ? ($sort['direction'] ?? 'asc')
            : 'asc';

        $dbColumn = $filterMap[$sort['field']];
        $query->orderBy($dbColumn, $direction);
    }
}
