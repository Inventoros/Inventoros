<?php

declare(strict_types=1);

namespace App\Domains\Reporting\Services;

use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Middleware\CheckApiPermission;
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
     * @return array<string, array{label: string, columns: array<string, array{label: string, type: string}>}>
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
                    'price' => ['label' => 'Price', 'type' => 'currency'],
                    'purchase_price' => ['label' => 'Purchase Price', 'type' => 'currency'],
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
                    'total' => ['label' => 'Total', 'type' => 'currency'],
                    'subtotal' => ['label' => 'Subtotal', 'type' => 'currency'],
                    'tax' => ['label' => 'Tax', 'type' => 'currency'],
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
                    'total' => ['label' => 'Total', 'type' => 'currency'],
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

        $rows = match ($dataSource) {
            'products' => $this->queryProducts($organizationId, $columns, $filters, $sort),
            'orders' => $this->queryOrders($organizationId, $columns, $filters, $sort),
            'stock_adjustments' => $this->queryStockAdjustments($user, $organizationId, $columns, $filters, $sort),
            'customers' => $this->queryCustomers($organizationId, $columns, $filters, $sort),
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
            || ! CheckApiPermission::tokenAllows($user->currentAccessToken())($permission))) {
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
            'category_name' => 'product_categories.name',
            'location_name' => 'product_locations.name',
            'type' => 'products.tracking_type',
            'is_active' => 'products.is_active',
            'created_at' => 'products.created_at',
        ];

        $selectColumns = $this->buildSelectColumns($columns, $columnMap);
        $query->select($selectColumns);

        $this->applyFilters($query, $filters, $filterMap);
        $this->applySorting($query, $sort, $filterMap);

        return $query->limit($this->maxRows())->get();
    }

    /**
     * Query orders data source.
     */
    private function queryOrders(int $organizationId, array $columns, ?array $filters, ?array $sort): Collection
    {
        $query = DB::table('orders')
            ->where('orders.organization_id', $organizationId)
            ->whereNull('orders.deleted_at');

        $columnMap = [
            'order_number' => 'orders.order_number',
            'customer_name' => 'orders.customer_name',
            'status' => 'orders.status',
            'total' => 'orders.total',
            'subtotal' => 'orders.subtotal',
            'tax' => 'orders.tax',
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
            'order_date' => 'orders.order_date',
            'created_at' => 'orders.created_at',
        ];

        $selectColumns = $this->buildSelectColumns($columns, $columnMap);
        $query->select($selectColumns);

        $this->applyFilters($query, $filters, $filterMap);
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

        $this->applyFilters($query, $filters, $filterMap);
        $this->applySorting($query, $sort, $filterMap);

        return $query->limit($this->maxRows())->get();
    }

    /**
     * Query customers data source.
     */
    private function queryCustomers(int $organizationId, array $columns, ?array $filters, ?array $sort): Collection
    {
        $needsOrdersCount = in_array('orders_count', $columns, true);

        $query = DB::table('customers')
            ->where('customers.organization_id', $organizationId)
            ->whereNull('customers.deleted_at');

        if ($needsOrdersCount) {
            $query->leftJoin('orders', function ($join) {
                $join->on('customers.id', '=', 'orders.customer_id')
                    ->whereNull('orders.deleted_at');
            })
                ->groupBy('customers.id');
        }

        $columnMap = [
            'name' => 'customers.name',
            'email' => 'customers.email',
            'phone' => 'customers.phone',
            'company' => 'customers.company_name as company',
            'orders_count' => DB::raw('COUNT(orders.id) as orders_count'),
            'created_at' => 'customers.created_at',
        ];

        $filterMap = [
            'name' => 'customers.name',
            'email' => 'customers.email',
            'phone' => 'customers.phone',
            'company' => 'customers.company_name',
            'orders_count' => DB::raw('COUNT(orders.id)'),
            'created_at' => 'customers.created_at',
        ];

        $selectColumns = $this->buildSelectColumns($columns, $columnMap);

        // When grouping, ensure primary columns are in the group by
        if ($needsOrdersCount) {
            $groupByColumns = [];
            foreach ($columns as $col) {
                if ($col !== 'orders_count' && isset($filterMap[$col])) {
                    $groupByColumns[] = $filterMap[$col];
                }
            }
            if (! empty($groupByColumns)) {
                $query->groupBy(array_merge(['customers.id'], $groupByColumns));
            }
        }

        $query->select($selectColumns);

        // For aggregate columns, apply having instead of where
        if ($filters) {
            $aggregateFilters = [];
            $normalFilters = [];
            foreach ($filters as $filter) {
                if (($filter['field'] ?? '') === 'orders_count') {
                    $aggregateFilters[] = $filter;
                } else {
                    $normalFilters[] = $filter;
                }
            }
            $this->applyFilters($query, $normalFilters, $filterMap);
            $this->applyHavingFilters($query, $aggregateFilters, $filterMap);
        }

        $this->applySorting($query, $sort, $filterMap);

        return $query->limit($this->maxRows())->get();
    }

    /**
     * Query suppliers data source.
     */
    private function querySuppliers(int $organizationId, array $columns, ?array $filters, ?array $sort): Collection
    {
        $needsProductsCount = in_array('products_count', $columns, true);

        $query = DB::table('suppliers')
            ->where('suppliers.organization_id', $organizationId)
            ->whereNull('suppliers.deleted_at');

        if ($needsProductsCount) {
            $query->leftJoin('product_supplier', 'suppliers.id', '=', 'product_supplier.supplier_id')
                ->groupBy('suppliers.id');
        }

        $columnMap = [
            'name' => 'suppliers.name',
            'email' => 'suppliers.email',
            'phone' => 'suppliers.phone',
            'products_count' => DB::raw('COUNT(product_supplier.product_id) as products_count'),
            'created_at' => 'suppliers.created_at',
        ];

        $filterMap = [
            'name' => 'suppliers.name',
            'email' => 'suppliers.email',
            'phone' => 'suppliers.phone',
            'products_count' => DB::raw('COUNT(product_supplier.product_id)'),
            'created_at' => 'suppliers.created_at',
        ];

        $selectColumns = $this->buildSelectColumns($columns, $columnMap);

        if ($needsProductsCount) {
            $groupByColumns = [];
            foreach ($columns as $col) {
                if ($col !== 'products_count' && isset($filterMap[$col])) {
                    $groupByColumns[] = $filterMap[$col];
                }
            }
            if (! empty($groupByColumns)) {
                $query->groupBy(array_merge(['suppliers.id'], $groupByColumns));
            }
        }

        $query->select($selectColumns);

        if ($filters) {
            $aggregateFilters = [];
            $normalFilters = [];
            foreach ($filters as $filter) {
                if (($filter['field'] ?? '') === 'products_count') {
                    $aggregateFilters[] = $filter;
                } else {
                    $normalFilters[] = $filter;
                }
            }
            $this->applyFilters($query, $normalFilters, $filterMap);
            $this->applyHavingFilters($query, $aggregateFilters, $filterMap);
        }

        $this->applySorting($query, $sort, $filterMap);

        return $query->limit($this->maxRows())->get();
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

        $this->applyFilters($query, $filters, $filterMap);
        // applyFilters leaves expressions to HAVING; this one is per row.
        foreach ($filters ?? [] as $filter) {
            if (($filter['field'] ?? null) === 'converted_total' && in_array($filter['operator'] ?? null, self::VALID_OPERATORS, true)) {
                $this->applyFilterCondition($query, $convertedTotal, $filter['operator'], $filter['value'] ?? null, 'where');
            }
        }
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
    private function applyFilters($query, ?array $filters, array $filterMap): void
    {
        if (empty($filters)) {
            return;
        }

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

            $dbColumn = $filterMap[$field];

            // Skip DB::raw expressions (aggregate columns) — handled by applyHavingFilters
            if ($dbColumn instanceof Expression) {
                continue;
            }

            $this->applyFilterCondition($query, $dbColumn, $operator, $value, 'where');
        }
    }

    /**
     * Apply HAVING filters for aggregate columns.
     *
     * @param  Builder  $query
     */
    private function applyHavingFilters($query, array $filters, array $filterMap): void
    {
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

            $dbColumn = $filterMap[$field];

            $this->applyFilterCondition($query, $dbColumn, $operator, $value, 'having');
        }
    }

    /**
     * Apply a single filter condition to a query.
     *
     * @param  Builder  $query
     * @param  mixed  $dbColumn
     * @param  mixed  $value
     * @param  string  $method  'where' or 'having'
     */
    private function applyFilterCondition($query, $dbColumn, string $operator, $value, string $method): void
    {
        match ($operator) {
            'eq' => $query->$method($dbColumn, '=', $value),
            'neq' => $query->$method($dbColumn, '!=', $value),
            'gt' => $query->$method($dbColumn, '>', $value),
            'lt' => $query->$method($dbColumn, '<', $value),
            'gte' => $query->$method($dbColumn, '>=', $value),
            'lte' => $query->$method($dbColumn, '<=', $value),
            'contains' => $query->$method($dbColumn, 'like', '%'.$value.'%'),
            'starts_with' => $query->$method($dbColumn, 'like', $value.'%'),
            'ends_with' => $query->$method($dbColumn, 'like', '%'.$value),
            'is_null' => $query->{$method.'Null'}($dbColumn),
            'is_not_null' => $query->{$method.'NotNull'}($dbColumn),
            default => null,
        };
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
            ? $sort['direction']
            : 'asc';

        $dbColumn = $filterMap[$sort['field']];
        $query->orderBy($dbColumn, $direction);
    }
}
