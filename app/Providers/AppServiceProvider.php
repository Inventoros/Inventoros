<?php

declare(strict_types=1);

namespace App\Providers;

use App\Compatibility\ClassNames;
use App\Compatibility\Gate as CompatibleGate;
use App\Database\PostgresConnection;
use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductCategory;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Catalog\Observers\ProductCategoryObserver;
use App\Domains\Catalog\Observers\ProductObserver;
use App\Domains\Catalog\Observers\ProductVariantObserver;
use App\Domains\Currency\Models\ExchangeRateSetting;
use App\Domains\Currency\Observers\ExchangeRateSettingSecurityObserver;
use App\Domains\Currency\Services\ExchangeRateProviderRegistry;
use App\Domains\Documents\Listeners\DocumentEmailDelivered;
use App\Domains\Fulfillment\Models\ShippingSetting;
use App\Domains\Fulfillment\Observers\ShippingSettingSecurityObserver;
use App\Domains\Manufacturing\Models\WorkOrder;
use App\Domains\Manufacturing\Observers\WorkOrderObserver;
use App\Domains\Notifications\Listeners\WebhookEventSubscriber;
use App\Domains\Notifications\Models\Webhook;
use App\Domains\Notifications\Observers\WebhookSecurityObserver;
use App\Domains\Organizations\Listeners\SecurityEventSubscriber;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\PersonalAccessToken;
use App\Domains\Organizations\Models\Role;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Observers\OrganizationObserver;
use App\Domains\Organizations\Observers\RoleSecurityObserver;
use App\Domains\Organizations\Observers\UserSecurityObserver;
use App\Domains\Organizations\Services\ActiveOrganization;
use App\Domains\Organizations\Services\KnownSignInDevice;
use App\Domains\Organizations\Services\OrganizationMailer;
use App\Domains\Organizations\Support\OrganizationContext;
use App\Domains\Platform\Services\DomainHooks;
use App\Domains\Platform\Services\Marketplace\PluginLicenceService;
use App\Domains\Platform\Services\Plugins\PluginMcpToolRegistry;
use App\Domains\Platform\Services\Plugins\PluginPermissionRegistry;
use App\Domains\Platform\Services\Plugins\PluginWebhookEventRegistry;
use App\Domains\Platform\Services\PluginService;
use App\Domains\Platform\Services\PluginUIService;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Purchasing\Models\Supplier;
use App\Domains\Purchasing\Observers\PurchaseOrderObserver;
use App\Domains\Purchasing\Observers\SupplierObserver;
use App\Domains\Sales\Contracts\OrderChangeGuard;
use App\Domains\Sales\Listeners\BackorderReconcileSubscriber;
use App\Domains\Sales\Models\Customer;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Models\ReturnOrder;
use App\Domains\Sales\Observers\CustomerObserver;
use App\Domains\Sales\Observers\OrderObserver;
use App\Domains\Sales\Observers\ReturnOrderObserver;
use App\Domains\Sales\Support\NoOrderChangeGuard;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\ProductLocationStock;
use App\Domains\Stock\Models\StockAudit;
use App\Domains\Stock\Models\StockTransfer;
use App\Domains\Stock\Models\VariantLocationStock;
use App\Domains\Stock\Models\Warehouse;
use App\Domains\Stock\Observers\ProductLocationObserver;
use App\Domains\Stock\Observers\ProductLocationStockObserver;
use App\Domains\Stock\Observers\StockAuditObserver;
use App\Domains\Stock\Observers\StockTransferObserver;
use App\Domains\Stock\Observers\WarehouseObserver;
use App\Support\ApplicationUrl;
use App\Support\BreachedPasswordVerifier;
use App\Support\SchedulerHealth;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Database\ModelIdentifier;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\NotPwnedVerifier;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;

/**
 * Main application service provider.
 *
 * Handles registration of application services and bootstrapping
 * of core functionality including observers and plugins.
 */
class AppServiceProvider extends ServiceProvider
{
    /** Seconds the breached-password lookup may take before the password is accepted unchecked. */
    public const BREACH_CHECK_TIMEOUT_SECONDS = 5;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Stored class names stay the 2.x ones: existing rows keep their model,
        // the API keeps returning them, and a plugin comparing one with the
        // class it imports still matches.
        $models = array_filter(
            ClassNames::all(),
            fn (string $class): bool => preg_match('/^App\\\\Domains\\\\\w+\\\\Models\\\\\w+$/', $class) === 1,
            ARRAY_FILTER_USE_KEY,
        );
        Relation::morphMap(array_flip($models));
        // Models in queued jobs too, so they read the same in 2.x.
        ModelIdentifier::useMorphMap();

        Factory::guessFactoryNamesUsing(
            fn (string $model): string => 'Database\\Factories\\'.preg_replace('/^App\\\\(Models\\\\)?/', '', ClassNames::previous($model)).'Factory',
        );

        $this->app->singleton(GateContract::class, fn ($app) => new CompatibleGate($app, fn () => call_user_func($app['auth']->userResolver())));

        // PostgreSQL connections compile LIKE as ILIKE so searches are
        // case-insensitive there too, as they already are on MySQL/SQLite.
        Connection::resolverFor('pgsql', fn ($connection, $database, $prefix, $config) => new PostgresConnection($connection, $database, $prefix, $config));

        // Register PluginUIService as singleton
        $this->app->singleton(PluginUIService::class, function ($app) {
            return new PluginUIService;
        });

        // Permissions registered by active plugins (register_permission()).
        $this->app->singleton(PluginPermissionRegistry::class);
        $this->app->singleton(PluginMcpToolRegistry::class);
        $this->app->singleton(PluginWebhookEventRegistry::class);
        // Core exchange rate providers plus those registered by active
        // plugins (register_exchange_rate_provider()).
        $this->app->singleton(ExchangeRateProviderRegistry::class);
        $this->app->singleton(DomainHooks::class);
        // Allows every order edit and delete. ScanningServiceProvider replaces it.
        $this->app->singleton(OrderChangeGuard::class, NoOrderChangeGuard::class);
        // Scoped: its per-request document cache must not outlive a queued job.
        $this->app->scoped(PluginLicenceService::class);
        // Scoped: an organization override (ActiveOrganization::runAs) must
        // never outlive the request or job that set it.
        $this->app->scoped(OrganizationContext::class);

        // The breached-password lookup fails open (an unreachable or failing
        // service accepts the password). Keep an unreachable one from holding
        // a sign-up or reset for the framework's default 30 seconds, and log a
        // failed lookup as one warning line rather than a stack trace.
        $this->app->extend(UncompromisedVerifier::class, fn (UncompromisedVerifier $verifier, $app) => $verifier instanceof NotPwnedVerifier
            ? new BreachedPasswordVerifier($app[HttpFactory::class], self::BREACH_CHECK_TIMEOUT_SECONDS)
            : $verifier);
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

        // Organization SMTP connections that go to the addresses their host
        // check approved (the next one when one is down), with TLS still
        // verified against the host name. Added whenever a mail manager is
        // built, so a request that sends no mail does not load one and a
        // rebuilt manager still has it.
        $this->callAfterResolving('mail.manager', static function ($mail): void {
            $mail->extend(OrganizationMailer::PINNED_SMTP_TRANSPORT, OrganizationMailer::pinnedSmtpTransport(...));
            $mail->extend(OrganizationMailer::PINNED_SMTP_ADDRESS_TRANSPORT, OrganizationMailer::pinnedSmtpAddressTransport(...));
        });

        // Every new password (sign-up, reset, invitation, account settings,
        // users set by an administrator, the installer's administrator): at
        // least 12 characters and, unless PASSWORD_CHECK_BREACHED=false, not
        // in a known breach. Only the first five characters of the
        // password's SHA-1 hash are sent. Stored passwords are not rechecked.
        Password::defaults(static function (): Password {
            $rule = Password::min(12);

            return config('auth.password_check_breached') ? $rule->uncompromised() : $rule;
        });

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
        VariantLocationStock::observe(ProductLocationStockObserver::class);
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
        Event::listen(Login::class, [ActiveOrganization::class, 'handleLogin']);
        Event::listen(Authenticated::class, [ActiveOrganization::class, 'handleAuthenticated']);
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
        Sanctum::authenticateAccessTokensUsing(
            fn ($token, bool $isValid): bool => app(ActiveOrganization::class)->tokenIsUsable($token, $isValid)
        );

        // A browser signed in by its remember-me cookie is a known device for
        // the per-account sign-in limit, like one that used the form.
        Event::listen(Login::class, [KnownSignInDevice::class, 'handleLogin']);

        // Security audit trail: sign-ins, 2FA, API tokens, account, role, webhook
        // and integration settings changes
        Event::subscribe(SecurityEventSubscriber::class);
        User::observe(UserSecurityObserver::class);
        Organization::observe(OrganizationObserver::class);
        Role::observe(RoleSecurityObserver::class);
        Webhook::observe(WebhookSecurityObserver::class);
        ShippingSetting::observe(ShippingSettingSecurityObserver::class);
        ExchangeRateSetting::observe(ExchangeRateSettingSecurityObserver::class);

        // Scheduled tasks that keep failing are reported on the dashboard.
        Event::listen(ScheduledTaskStarting::class, [SchedulerHealth::class, 'taskStarting']);
        Event::listen(ScheduledTaskFinished::class, [SchedulerHealth::class, 'taskFinished']);
        Event::listen(ScheduledBackgroundTaskFinished::class, [SchedulerHealth::class, 'backgroundTaskFinished']);
        Event::listen(ScheduledTaskFailed::class, [SchedulerHealth::class, 'taskFailed']);

        // A purchase order, invoice or shipment email is "sent" when it is
        // delivered, not when it is queued.
        Event::listen(MessageSent::class, [DocumentEmailDelivered::class, 'record']);
        Event::listen(TransactionRolledBack::class, [DomainHooks::class, 'handleRollback']);

        // The container health check (/up) fails while the database cannot
        // be reached. The cache and queue are not checked: with the database
        // drivers they are the same database. /up stays up in maintenance
        // mode, which the framework exempts it from.
        Event::listen(DiagnosingHealth::class, fn () => DB::connection()->select('select 1'));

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
