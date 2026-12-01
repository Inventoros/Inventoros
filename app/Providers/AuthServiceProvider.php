<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductCategory;
use App\Domains\Catalog\Policies\ProductCategoryPolicy;
use App\Domains\Catalog\Policies\ProductPolicy;
use App\Domains\Organizations\Models\Role;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Policies\RolePolicy;
use App\Domains\Organizations\Policies\UserPolicy;
use App\Domains\Platform\Models\ActivityLog;
use App\Domains\Platform\Models\Plugin;
use App\Domains\Platform\Policies\ActivityLogPolicy;
use App\Domains\Platform\Policies\PluginPolicy;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Purchasing\Models\Supplier;
use App\Domains\Purchasing\Policies\PurchaseOrderPolicy;
use App\Domains\Purchasing\Policies\SupplierPolicy;
use App\Domains\Sales\Models\Customer;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Policies\CustomerPolicy;
use App\Domains\Sales\Policies\OrderPolicy;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Policies\ProductLocationPolicy;
use App\Domains\Stock\Policies\StockAdjustmentPolicy;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The model to policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        User::class => UserPolicy::class,
        Role::class => RolePolicy::class,
        Product::class => ProductPolicy::class,
        ProductCategory::class => ProductCategoryPolicy::class,
        ProductLocation::class => ProductLocationPolicy::class,
        Customer::class => CustomerPolicy::class,
        Supplier::class => SupplierPolicy::class,
        Order::class => OrderPolicy::class,
        PurchaseOrder::class => PurchaseOrderPolicy::class,
        StockAdjustment::class => StockAdjustmentPolicy::class,
        Plugin::class => PluginPolicy::class,
        ActivityLog::class => ActivityLogPolicy::class,
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        $this->registerPolicies();
    }
}
