<?php

declare(strict_types=1);

namespace App\Providers;

use App\Listeners\DocumentEmailDelivered;
use App\Listeners\SecurityEventSubscriber;
use App\Listeners\BackorderReconcileSubscriber;
use App\Listeners\WebhookEventSubscriber;
use App\Models\Auth\Organization;
use App\Models\Customer;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductCategory;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\ProductVariant;
use App\Models\Inventory\StockAudit;
use App\Models\Inventory\StockTransfer;
use App\Models\Inventory\Supplier;
use App\Models\Inventory\WorkOrder;
use App\Models\Order\Order;
use App\Models\Order\ReturnOrder;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Observers\CustomerObserver;
use App\Observers\OrderObserver;
use App\Observers\OrganizationObserver;
use App\Observers\ProductCategoryObserver;
use App\Observers\ProductLocationObserver;
use App\Observers\ProductLocationStockObserver;
use App\Observers\ProductObserver;
use App\Observers\ProductVariantObserver;
use App\Observers\PurchaseOrderObserver;
use App\Observers\ReturnOrderObserver;
use App\Observers\RoleSecurityObserver;
use App\Observers\StockAuditObserver;
use App\Observers\StockTransferObserver;
use App\Observers\SupplierObserver;
use App\Observers\UserSecurityObserver;
use App\Observers\WarehouseObserver;
use App\Observers\WorkOrderObserver;
use App\Services\PluginService;
use App\Services\PluginUIService;
use App\Support\ApplicationUrl;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Main application service provider.
 *
 * Handles registration of application services and bootstrapping
 * of core functionality including observers and plugins.
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // PostgreSQL connections compile LIKE as ILIKE so searches are
        // case-insensitive there too, as they already are on MySQL/SQLite.
        \Illuminate\Database\Connection::resolverFor('pgsql', fn ($connection, $database, $prefix, $config) => new \App\Database\PostgresConnection($connection, $database, $prefix, $config));

        // Register PluginUIService as singleton
        $this->app->singleton(PluginUIService::class, function ($app) {
            return new PluginUIService();
        });

        // Permissions registered by active plugins (register_permission()).
        $this->app->singleton(\App\Services\Plugins\PluginPermissionRegistry::class);
        $this->app->singleton(\App\Services\Plugins\PluginMcpToolRegistry::class);
        $this->app->singleton(\App\Services\Plugins\PluginWebhookEventRegistry::class);
        // Core exchange rate providers plus those registered by active
        // plugins (register_exchange_rate_provider()).
        $this->app->singleton(\App\Services\ExchangeRates\ExchangeRateProviderRegistry::class);
        $this->app->singleton(\App\Services\Hooks\DomainHooks::class);
        // Scoped: its per-request document cache must not outlive a queued job.
        $this->app->scoped(\App\Services\Marketplace\PluginLicenceService::class);
        // Scoped: an organization override (ActiveOrganization::runAs) must
        // never outlive the request or job that set it.
        $this->app->scoped(\App\Support\Tenancy\OrganizationContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Leave global prefetch disabled so split language catalogs and page
        // chunks download only when the application requests them.

        // Markdown mail (the account invitation) interpolates names that users
        // and admins choose. Escape them so a name written as a Markdown link
        // or HTML stays text instead of becoming a link in the email.
        Markdown::withSecuredEncoding();

        ResetPassword::createUrlUsing(static fn ($notifiable, string $token): string => ApplicationUrl::route('password.reset', [
            'token' => $token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ]));

        // API rate limiting
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Named, so the counters are separate: plain throttle:N,1 limits share
        // one counter per user (or per IP address for guests).
        RateLimiter::for('member-lookup', fn (Request $request) => Limit::perMinute(60)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::for('organization-invitations', fn (Request $request) => Limit::perMinute(20)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::for('invitation-links', fn (Request $request) => [
            Limit::perMinute(10)->by($request->ip().'|'.hash('sha256', (string) $request->route('token'))),
            Limit::perMinute(60)->by($request->ip()),
        ]);

        // Register observers
        Product::observe(ProductObserver::class);
        ProductVariant::observe(ProductVariantObserver::class);
        ProductLocationStock::observe(ProductLocationStockObserver::class);
        \App\Models\Inventory\VariantLocationStock::observe(ProductLocationStockObserver::class);
        Order::observe(OrderObserver::class);
        PurchaseOrder::observe(PurchaseOrderObserver::class);
        Customer::observe(CustomerObserver::class);
        ReturnOrder::observe(ReturnOrderObserver::class);
        StockTransfer::observe(StockTransferObserver::class);
        WorkOrder::observe(WorkOrderObserver::class);
        StockAudit::observe(StockAuditObserver::class);
        Supplier::observe(SupplierObserver::class);
        ProductCategory::observe(ProductCategoryObserver::class);
        ProductLocation::observe(ProductLocationObserver::class);
        Warehouse::observe(WarehouseObserver::class);

        // Load active plugins
        if (file_exists(base_path('plugins'))) {
            $pluginService = app(PluginService::class);
            $pluginService->loadActivePlugins();
        }

        // Operators who enable plugin uploads without requiring signatures are
        // one admin-account compromise away from RCE; surface that posture.
        if (config('plugins.upload_enabled') && ! config('plugins.signature.required')) {
            Log::warning(
                'Plugin uploads are enabled without signature verification. '
                .'Set INVENTOROS_PLUGIN_SIGNATURE_REQUIRED=true and configure '
                .'INVENTOROS_PLUGIN_PUBLIC_KEY to require signed plugins.'
            );
        }

        // Register webhook event subscriber
        WebhookEventSubscriber::subscribe();

        // Fulfil backorders when stock arrives (listens on stock_adjusted).
        BackorderReconcileSubscriber::subscribe();

        // The active organization: the one picked with the organization
        // switcher (session) or the one an API token is bound to; a token
        // of a withdrawn membership no longer authenticates.
        Event::listen(\Illuminate\Auth\Events\Login::class, [\App\Services\Organizations\ActiveOrganization::class, 'handleLogin']);
        Event::listen(\Illuminate\Auth\Events\Authenticated::class, [\App\Services\Organizations\ActiveOrganization::class, 'handleAuthenticated']);
        \Laravel\Sanctum\Sanctum::usePersonalAccessTokenModel(\App\Models\PersonalAccessToken::class);
        \Laravel\Sanctum\Sanctum::authenticateAccessTokensUsing(
            fn ($token, bool $isValid): bool => app(\App\Services\Organizations\ActiveOrganization::class)->tokenIsUsable($token, $isValid)
        );

        // Security audit trail: sign-ins, 2FA, API tokens, account and role changes
        Event::subscribe(SecurityEventSubscriber::class);
        User::observe(UserSecurityObserver::class);
        Organization::observe(OrganizationObserver::class);
        Role::observe(RoleSecurityObserver::class);

        // A purchase order, invoice or shipment email is "sent" when it is
        // delivered, not when it is queued.
        Event::listen(MessageSent::class, [DocumentEmailDelivered::class, 'record']);
        Event::listen(\Illuminate\Database\Events\TransactionRolledBack::class, [\App\Services\Hooks\DomainHooks::class, 'handleRollback']);

        // Scramble API documentation - Bearer token security
        Scramble::afterOpenApiGenerated(function (OpenApi $openApi) {
            $openApi->secure(
                SecurityScheme::http('bearer', 'JWT')
            );
        });

        // The interactive API docs describe every endpoint and permission, so
        // outside local development they require a signed-in user unless the
        // operator opts in with API_DOCS_PUBLIC=true.
        Gate::define('viewApiDocs', function (?User $user = null): bool {
            if (app()->environment('local') || config('scramble.public_docs')) {
                return true;
            }

            return $user !== null;
        });
    }
}
