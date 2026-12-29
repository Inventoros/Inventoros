<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Enums;

use App\Domains\Platform\Services\Plugins\PluginPermissionRegistry;

/**
 * Enum defining all available permissions in the system.
 *
 * Permissions are organized into categories: User Management, Role Management,
 * Inventory Management, Customer Management, Supplier Management,
 * Purchase Order Management, Order Management, Payments, Settings, Plugins, and Reports & Data.
 */
enum Permission: string
{
    // User Management
    case VIEW_USERS = 'view_users';
    case CREATE_USERS = 'create_users';
    case EDIT_USERS = 'edit_users';
    case DELETE_USERS = 'delete_users';
    case MANAGE_MEMBERS = 'manage_members';

    // Role Management
    case VIEW_ROLES = 'view_roles';
    case CREATE_ROLES = 'create_roles';
    case EDIT_ROLES = 'edit_roles';
    case DELETE_ROLES = 'delete_roles';

    // Product Management
    case VIEW_PRODUCTS = 'view_products';
    case CREATE_PRODUCTS = 'create_products';
    case EDIT_PRODUCTS = 'edit_products';
    case DELETE_PRODUCTS = 'delete_products';
    case MANAGE_STOCK = 'manage_stock';
    case TRANSFER_STOCK = 'transfer_stock';
    case MANAGE_CATEGORIES = 'manage_categories';
    case MANAGE_LOCATIONS = 'manage_locations';

    // Customer Management
    case VIEW_CUSTOMERS = 'view_customers';
    case CREATE_CUSTOMERS = 'create_customers';
    case EDIT_CUSTOMERS = 'edit_customers';
    case DELETE_CUSTOMERS = 'delete_customers';

    // Supplier Management
    case VIEW_SUPPLIERS = 'view_suppliers';
    case CREATE_SUPPLIERS = 'create_suppliers';
    case EDIT_SUPPLIERS = 'edit_suppliers';
    case DELETE_SUPPLIERS = 'delete_suppliers';

    // Purchase Order Management
    case VIEW_PURCHASE_ORDERS = 'view_purchase_orders';
    case CREATE_PURCHASE_ORDERS = 'create_purchase_orders';
    case EDIT_PURCHASE_ORDERS = 'edit_purchase_orders';
    case DELETE_PURCHASE_ORDERS = 'delete_purchase_orders';
    case RECEIVE_PURCHASE_ORDERS = 'receive_purchase_orders';
    case APPROVE_PURCHASE_ORDERS = 'approve_purchase_orders';
    case OVERRIDE_PURCHASE_ORDER_EXCHANGE_RATE = 'override_purchase_order_exchange_rate';

    // Order Management
    case VIEW_ORDERS = 'view_orders';
    case CREATE_ORDERS = 'create_orders';
    case EDIT_ORDERS = 'edit_orders';
    case DELETE_ORDERS = 'delete_orders';
    case APPROVE_ORDERS = 'approve_orders';

    // Payments
    case VIEW_PAYMENTS = 'view_payments';
    case RECORD_PAYMENTS = 'record_payments';

    // Settings
    case VIEW_SETTINGS = 'view_settings';
    case EDIT_SETTINGS = 'edit_settings';
    case MANAGE_ORGANIZATION = 'manage_organization';
    case MANAGE_EXCHANGE_RATES = 'manage_exchange_rates';

    // Plugins
    case VIEW_PLUGINS = 'view_plugins';
    case MANAGE_PLUGINS = 'manage_plugins';

    // Stock Audits
    case VIEW_STOCK_AUDITS = 'view_stock_audits';
    case CREATE_STOCK_AUDITS = 'create_stock_audits';
    case MANAGE_STOCK_AUDITS = 'manage_stock_audits';

    // Stock Approvals
    case APPROVE_STOCK_ADJUSTMENTS = 'approve_stock_adjustments';
    case APPROVE_STOCK_TRANSFERS = 'approve_stock_transfers';

    // Scan station
    case VERIFY_WITHOUT_SERIAL = 'verify_without_serial';

    // Warehouse Management
    case VIEW_WAREHOUSES = 'view_warehouses';
    case CREATE_WAREHOUSES = 'create_warehouses';
    case EDIT_WAREHOUSES = 'edit_warehouses';
    case DELETE_WAREHOUSES = 'delete_warehouses';
    case MANAGE_WAREHOUSE_USERS = 'manage_warehouse_users';
    case ACCESS_ALL_WAREHOUSES = 'access_all_warehouses';

    // Returns Management
    case MANAGE_RETURNS = 'manage_returns';

    // Shipping
    case VIEW_SHIPMENTS = 'view_shipments';
    case CREATE_SHIPMENTS = 'create_shipments';

    // Reports & Data
    case VIEW_REPORTS = 'view_reports';
    case EXPORT_DATA = 'export_data';
    case IMPORT_DATA = 'import_data';
    case VIEW_ACTIVITY_LOG = 'view_activity_log';

    /**
     * Get permission label for display.
     */
    public function label(): string
    {
        return match ($this) {
            self::VIEW_USERS => 'View Users',
            self::CREATE_USERS => 'Create Users',
            self::EDIT_USERS => 'Edit Users',
            self::DELETE_USERS => 'Delete Users',
            self::MANAGE_MEMBERS => 'Manage Members',

            self::VIEW_ROLES => 'View Roles',
            self::CREATE_ROLES => 'Create Roles',
            self::EDIT_ROLES => 'Edit Roles',
            self::DELETE_ROLES => 'Delete Roles',

            self::VIEW_PRODUCTS => 'View Products',
            self::CREATE_PRODUCTS => 'Create Products',
            self::EDIT_PRODUCTS => 'Edit Products',
            self::DELETE_PRODUCTS => 'Delete Products',
            self::MANAGE_STOCK => 'Manage Stock',
            self::TRANSFER_STOCK => 'Transfer Stock',
            self::MANAGE_CATEGORIES => 'Manage Categories',
            self::MANAGE_LOCATIONS => 'Manage Locations',

            self::VIEW_CUSTOMERS => 'View Customers',
            self::CREATE_CUSTOMERS => 'Create Customers',
            self::EDIT_CUSTOMERS => 'Edit Customers',
            self::DELETE_CUSTOMERS => 'Delete Customers',

            self::VIEW_SUPPLIERS => 'View Suppliers',
            self::CREATE_SUPPLIERS => 'Create Suppliers',
            self::EDIT_SUPPLIERS => 'Edit Suppliers',
            self::DELETE_SUPPLIERS => 'Delete Suppliers',

            self::VIEW_PURCHASE_ORDERS => 'View Purchase Orders',
            self::CREATE_PURCHASE_ORDERS => 'Create Purchase Orders',
            self::EDIT_PURCHASE_ORDERS => 'Edit Purchase Orders',
            self::DELETE_PURCHASE_ORDERS => 'Delete Purchase Orders',
            self::RECEIVE_PURCHASE_ORDERS => 'Receive Purchase Orders',
            self::APPROVE_PURCHASE_ORDERS => 'Approve Purchase Orders',
            self::OVERRIDE_PURCHASE_ORDER_EXCHANGE_RATE => 'Override Purchase Order Exchange Rates',

            self::VIEW_ORDERS => 'View Orders',
            self::CREATE_ORDERS => 'Create Orders',
            self::EDIT_ORDERS => 'Edit Orders',
            self::DELETE_ORDERS => 'Delete Orders',
            self::APPROVE_ORDERS => 'Approve Orders',

            self::VIEW_PAYMENTS => 'View Payments',
            self::RECORD_PAYMENTS => 'Record Payments',

            self::VIEW_STOCK_AUDITS => 'View Stock Audits',
            self::CREATE_STOCK_AUDITS => 'Create Stock Audits',
            self::MANAGE_STOCK_AUDITS => 'Manage Stock Audits',
            self::APPROVE_STOCK_ADJUSTMENTS => 'Approve Stock Adjustments',
            self::APPROVE_STOCK_TRANSFERS => 'Approve Stock Transfers',
            self::VERIFY_WITHOUT_SERIAL => 'Verify Without Serial',

            self::VIEW_SETTINGS => 'View Settings',
            self::EDIT_SETTINGS => 'Edit Settings',
            self::MANAGE_ORGANIZATION => 'Manage Organization',
            self::MANAGE_EXCHANGE_RATES => 'Manage Exchange Rates',

            self::VIEW_PLUGINS => 'View Plugins',
            self::MANAGE_PLUGINS => 'Manage Plugins',

            self::VIEW_WAREHOUSES => 'View Warehouses',
            self::CREATE_WAREHOUSES => 'Create Warehouses',
            self::EDIT_WAREHOUSES => 'Edit Warehouses',
            self::DELETE_WAREHOUSES => 'Delete Warehouses',
            self::MANAGE_WAREHOUSE_USERS => 'Manage Warehouse Users',
            self::ACCESS_ALL_WAREHOUSES => 'Access All Warehouses',

            self::MANAGE_RETURNS => 'Manage Returns',

            self::VIEW_SHIPMENTS => 'View Shipments',
            self::CREATE_SHIPMENTS => 'Create Shipments',

            self::VIEW_REPORTS => 'View Reports',
            self::EXPORT_DATA => 'Export Data',
            self::IMPORT_DATA => 'Import Data',
            self::VIEW_ACTIVITY_LOG => 'View Activity Log',
        };
    }

    /**
     * Get permission description.
     */
    public function description(): string
    {
        return match ($this) {
            self::VIEW_USERS => 'Can view user list and details',
            self::CREATE_USERS => 'Can create new users',
            self::EDIT_USERS => 'Can edit existing users',
            self::DELETE_USERS => 'Can delete users',
            self::MANAGE_MEMBERS => 'Can add, invite, change and withdraw the members of this organization',

            self::VIEW_ROLES => 'Can view roles and permissions',
            self::CREATE_ROLES => 'Can create new roles',
            self::EDIT_ROLES => 'Can edit existing roles',
            self::DELETE_ROLES => 'Can delete roles',

            self::VIEW_PRODUCTS => 'Can view product inventory',
            self::CREATE_PRODUCTS => 'Can add new products',
            self::EDIT_PRODUCTS => 'Can modify product details',
            self::DELETE_PRODUCTS => 'Can remove products',
            self::MANAGE_STOCK => 'Can adjust stock levels and manage stock movements',
            self::TRANSFER_STOCK => 'Can create and manage stock transfers between locations',
            self::MANAGE_CATEGORIES => 'Can create and manage product categories',
            self::MANAGE_LOCATIONS => 'Can create and manage storage locations',

            self::VIEW_CUSTOMERS => 'Can view customer list and details',
            self::CREATE_CUSTOMERS => 'Can create new customers',
            self::EDIT_CUSTOMERS => 'Can edit existing customers',
            self::DELETE_CUSTOMERS => 'Can delete customers',

            self::VIEW_SUPPLIERS => 'Can view supplier list and details',
            self::CREATE_SUPPLIERS => 'Can create new suppliers',
            self::EDIT_SUPPLIERS => 'Can edit existing suppliers',
            self::DELETE_SUPPLIERS => 'Can delete suppliers',

            self::VIEW_PURCHASE_ORDERS => 'Can view purchase orders',
            self::CREATE_PURCHASE_ORDERS => 'Can create new purchase orders',
            self::EDIT_PURCHASE_ORDERS => 'Can edit purchase orders',
            self::DELETE_PURCHASE_ORDERS => 'Can delete purchase orders',
            self::RECEIVE_PURCHASE_ORDERS => 'Can receive items from purchase orders',
            self::APPROVE_PURCHASE_ORDERS => 'Can approve or reject purchase orders that need approval before they are sent',
            self::OVERRIDE_PURCHASE_ORDER_EXCHANGE_RATE => 'Can enter a purchase order exchange rate by hand or accept a stale one',

            self::VIEW_ORDERS => 'Can view orders',
            self::CREATE_ORDERS => 'Can create new orders',
            self::EDIT_ORDERS => 'Can modify orders',
            self::DELETE_ORDERS => 'Can delete orders',
            self::APPROVE_ORDERS => 'Can approve or reject orders',

            self::VIEW_PAYMENTS => 'Can view order payments, balances due, and receivables',
            self::RECORD_PAYMENTS => 'Can record, void, and refund order payments',

            self::VIEW_STOCK_AUDITS => 'Can view stock audits and cycle counts',
            self::CREATE_STOCK_AUDITS => 'Can create new stock audits',
            self::MANAGE_STOCK_AUDITS => 'Can manage stock audits, start, complete, and adjust counts',
            self::APPROVE_STOCK_ADJUSTMENTS => 'Can approve or reject stock adjustments that need approval before stock changes',
            self::APPROVE_STOCK_TRANSFERS => 'Can approve or reject stock transfers that need approval before they ship',
            self::VERIFY_WITHOUT_SERIAL => 'Can verify a unit of a serial-tracked product at the scan station when its serial cannot be read',

            self::VIEW_SETTINGS => 'Can view system settings',
            self::EDIT_SETTINGS => 'Can modify system settings',
            self::MANAGE_ORGANIZATION => 'Can manage organization details',
            self::MANAGE_EXCHANGE_RATES => 'Can choose the exchange rate provider, synchronize rates and enter manual rates',

            self::VIEW_PLUGINS => 'Can view installed plugins',
            self::MANAGE_PLUGINS => 'Can deactivate and delete plugins. Installing, updating, uploading or activating plugin code also needs an administrator',

            self::VIEW_WAREHOUSES => 'Can view warehouse list and details',
            self::CREATE_WAREHOUSES => 'Can create new warehouses',
            self::EDIT_WAREHOUSES => 'Can edit warehouse settings',
            self::DELETE_WAREHOUSES => 'Can delete warehouses',
            self::MANAGE_WAREHOUSE_USERS => 'Can assign and remove users from warehouses',
            self::ACCESS_ALL_WAREHOUSES => 'Can view and act on stock in every warehouse, even when assigned to specific ones',

            self::MANAGE_RETURNS => 'Can create and manage returns and exchanges',

            self::VIEW_SHIPMENTS => 'Can view order shipments, tracking, and shipping labels',
            self::CREATE_SHIPMENTS => 'Can create shipments, buy and void shipping labels, and mark orders shipped',

            self::VIEW_REPORTS => 'Can view system reports',
            self::EXPORT_DATA => 'Can export data from the system',
            self::IMPORT_DATA => 'Can import data into the system',
            self::VIEW_ACTIVITY_LOG => 'Can view activity and audit logs',
        };
    }

    /**
     * Get permission category.
     */
    public function category(): string
    {
        return match ($this) {
            self::VIEW_USERS, self::CREATE_USERS, self::EDIT_USERS, self::DELETE_USERS, self::MANAGE_MEMBERS => 'User Management',
            self::VIEW_ROLES, self::CREATE_ROLES, self::EDIT_ROLES, self::DELETE_ROLES => 'Role Management',
            self::VIEW_PRODUCTS, self::CREATE_PRODUCTS, self::EDIT_PRODUCTS, self::DELETE_PRODUCTS,
            self::MANAGE_STOCK, self::TRANSFER_STOCK, self::MANAGE_CATEGORIES, self::MANAGE_LOCATIONS,
            self::VIEW_STOCK_AUDITS, self::CREATE_STOCK_AUDITS, self::MANAGE_STOCK_AUDITS,
            self::APPROVE_STOCK_ADJUSTMENTS, self::APPROVE_STOCK_TRANSFERS,
            self::VERIFY_WITHOUT_SERIAL => 'Inventory Management',
            self::VIEW_CUSTOMERS, self::CREATE_CUSTOMERS, self::EDIT_CUSTOMERS, self::DELETE_CUSTOMERS => 'Customer Management',
            self::VIEW_SUPPLIERS, self::CREATE_SUPPLIERS, self::EDIT_SUPPLIERS, self::DELETE_SUPPLIERS => 'Supplier Management',
            self::VIEW_PURCHASE_ORDERS, self::CREATE_PURCHASE_ORDERS, self::EDIT_PURCHASE_ORDERS,
            self::DELETE_PURCHASE_ORDERS, self::RECEIVE_PURCHASE_ORDERS,
            self::APPROVE_PURCHASE_ORDERS, self::OVERRIDE_PURCHASE_ORDER_EXCHANGE_RATE => 'Purchase Order Management',
            self::VIEW_ORDERS, self::CREATE_ORDERS, self::EDIT_ORDERS, self::DELETE_ORDERS,
            self::APPROVE_ORDERS => 'Order Management',
            self::VIEW_PAYMENTS, self::RECORD_PAYMENTS => 'Payments',
            self::VIEW_WAREHOUSES, self::CREATE_WAREHOUSES, self::EDIT_WAREHOUSES,
            self::DELETE_WAREHOUSES, self::MANAGE_WAREHOUSE_USERS, self::ACCESS_ALL_WAREHOUSES => 'Warehouse Management',
            self::MANAGE_RETURNS => 'Returns Management',
            self::VIEW_SHIPMENTS, self::CREATE_SHIPMENTS => 'Shipping',
            self::VIEW_SETTINGS, self::EDIT_SETTINGS, self::MANAGE_ORGANIZATION, self::MANAGE_EXCHANGE_RATES => 'Settings',
            self::VIEW_PLUGINS, self::MANAGE_PLUGINS => 'Plugins',
            self::VIEW_REPORTS, self::EXPORT_DATA, self::IMPORT_DATA, self::VIEW_ACTIVITY_LOG => 'Reports & Data',
        };
    }

    /**
     * Get all permissions grouped by category.
     *
     * @return array<string, array<int, array{value: string, label: string, description: string}>>
     */
    public static function grouped(): array
    {
        $grouped = [];
        foreach (self::cases() as $permission) {
            $category = $permission->category();
            $grouped[$category][] = [
                'value' => $permission->value,
                'label' => $permission->label(),
                'description' => $permission->description(),
            ];
        }

        // Permissions registered by active plugins (register_permission()),
        // after the core ones; a plugin's own category becomes a new group.
        foreach (self::pluginRegistry()?->grouped() ?? [] as $category => $permissions) {
            $grouped[$category] = [...($grouped[$category] ?? []), ...$permissions];
        }

        return $grouped;
    }

    /**
     * Every grantable permission name: the core cases, then the permissions
     * registered by active plugins.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return [
            ...array_column(self::cases(), 'value'),
            ...(self::pluginRegistry()?->names() ?? []),
        ];
    }

    /**
     * Whether a name is a core permission or one an active plugin registered.
     */
    public static function isKnown(string $name): bool
    {
        return self::tryFrom($name) !== null || (self::pluginRegistry()?->has($name) ?? false);
    }

    private static function pluginRegistry(): ?PluginPermissionRegistry
    {
        return function_exists('app') && app()->bound(PluginPermissionRegistry::class)
            ? app(PluginPermissionRegistry::class)
            : null;
    }
}
