<?php

use App\Compatibility\Application;
use App\Http\Middleware\AuthenticateStaffSession;
use App\Http\Middleware\CheckApiPermission;
use App\Http\Middleware\CheckInstallation;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\EnsureActiveOrganizationMatches;
use App\Http\Middleware\EnsureTenantOwnership;
use App\Http\Middleware\EnsureTwoFactorVerified;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\EnsureUserIsManager;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LogAccessDenied;
use App\Http\Middleware\Portal\AuthenticatePortalContact;
use App\Http\Middleware\Portal\HandlePortalInertiaRequests;
use App\Http\Middleware\Portal\RedirectIfPortalAuthenticated;
use App\Http\Middleware\Portal\ResolvePortalOrganization;
use App\Http\Middleware\Portal\UsePortalGuard;
use App\Http\Middleware\RejectNonNumericModelKeys;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\UseFileDriversUntilInstalled;
use App\Support\PublicPath;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Sentry\Laravel\Integration;

// Composer registers this as well. It is repeated here for the in-app update
// from 2.x on hosts that cannot start a subprocess: the old updater swaps the
// files, then rebuilds the caches in its own process, which boots this file
// with 2.x's class map still loaded. Without it, a 2.x name would resolve to
// the file the update just deleted instead of to the moved class.
App\Compatibility\ClassNames::register();

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // The customer portal runs in its own middleware group (below), not
        // `web`: it must not pass through the staff Inertia props, two-factor
        // gate or access-denied logging, all of which read the staff user.
        then: function () {
            Route::middleware('portal')
                ->prefix('portal/{organization}')
                ->name('portal.')
                ->group(base_path('routes/portal.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Inventory installations and their customer portals are private apps.
        $middleware->prepend(\App\Http\Middleware\PreventSearchIndexing::class);
        // Behind a TLS-terminating reverse proxy, believe the proxy's
        // X-Forwarded-* headers so URLs, redirects and Secure cookies use the
        // public scheme and host. Which proxies are trusted comes from
        // config/trustedproxy.php (TRUSTED_PROXIES); none by default.
        // X-Forwarded-Prefix is deliberately not trusted.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO);

        // 404 for non-numeric ids before route-model binding hits the
        // database (PostgreSQL errors on `id = 'abc'` against a bigint).
        $middleware->web(prepend: [RejectNonNumericModelKeys::class]);

        // Before the session starts: until installed, sessions and the cache
        // use files, since their database tables do not exist yet.
        $middleware->web(prepend: [UseFileDriversUntilInstalled::class]);
        $middleware->prependToPriorityList(
            before: StartSession::class,
            prepend: UseFileDriversUntilInstalled::class,
        );
        $middleware->api(prepend: [RejectNonNumericModelKeys::class]);
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: RejectNonNumericModelKeys::class,
        );

        $middleware->web(append: [
            AuthenticateStaffSession::class,
            AddLinkHeadersForPreloadedAssets::class,
            CheckInstallation::class,
            SetLocale::class,
            HandleInertiaRequests::class,
            SecurityHeaders::class,
            EnsureTwoFactorVerified::class,
            EnsureActiveOrganizationMatches::class,
            LogAccessDenied::class,
        ]);

        // The language switcher writes this cookie from JavaScript, so it is
        // never encrypted; left encrypted, Laravel discards it on every request.
        $middleware->encryptCookies(except: [SetLocale::COOKIE]);

        $middleware->api(append: [
            // The API user's language for validation and other messages.
            SetLocale::class,
            SecurityHeaders::class,
            LogAccessDenied::class,
        ]);

        // Customer portal. The session, cookies and CSRF are the same as
        // `web`; the guard is switched to `customer` before anything reads
        // the user, and the portal organization is resolved (or 404s) before
        // the portal's own Inertia props are shared.
        $middleware->group('portal', [
            UseFileDriversUntilInstalled::class,
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            ValidateCsrfToken::class,
            SubstituteBindings::class,
            AddLinkHeadersForPreloadedAssets::class,
            CheckInstallation::class,
            UsePortalGuard::class,
            SetLocale::class,
            ResolvePortalOrganization::class,
            HandlePortalInertiaRequests::class,
            SecurityHeaders::class,
        ]);

        $middleware->alias([
            'portal.auth' => AuthenticatePortalContact::class,
            'portal.guest' => RedirectIfPortalAuthenticated::class,
            'admin' => EnsureUserIsAdmin::class,
            'manager' => EnsureUserIsManager::class,
            'permission' => CheckPermission::class,
            'api.permission' => CheckApiPermission::class,
            'api.tenant' => EnsureTenantOwnership::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Report unhandled exceptions to Sentry when a DSN is configured.
        // No-op when SENTRY_LARAVEL_DSN is empty (the default), so this is
        // inert until an operator opts in.
        Integration::handles($exceptions);
        $exceptions->respond(function (\Symfony\Component\HttpFoundation\Response $response, \Throwable $exception, Request $request) {
            // REST errors carry the documented machine-readable code: the
            // framework's own 401, 403 and 404 answers (no token, a warehouse
            // refusal, an unknown route-bound id) came without one.
            $apiCode = [401 => 'unauthenticated', 403 => 'forbidden', 404 => 'not_found'][$response->getStatusCode()] ?? null;
            if ($apiCode !== null && $request->is('api/*') && $response instanceof \Illuminate\Http\JsonResponse) {
                $data = $response->getData(true);
                if (is_array($data) && ! isset($data['error'])) {
                    $response->setData($data + ['error' => $apiCode]);
                }

                return $response;
            }

            // Staff browser visits receive the same localized recovery page as
            // Inertia navigation. JSON/API and customer-portal contracts stay intact.
            if ($response->getStatusCode() !== 403 || ! $request->isMethod('GET') || $request->expectsJson()
                || $request->is('api/*', 'portal/*') || ! ($request->user() instanceof \App\Domains\Organizations\Models\User)) {
                return $response;
            }
            $previous = url()->previous();
            if ($previous === $request->fullUrl() || ! str_starts_with($previous, $request->getSchemeAndHttpHost().'/')) {
                $previous = route('dashboard');
            }

            return \Inertia\Inertia::render('Errors/403', ['previousUrl' => $previous])
                ->toResponse($request)->setStatusCode(403);
        });
    })->create();

// Split (cPanel) installs keep the web root outside the app directory. The
// web front controller says where it is; CLI commands learn it from
// APP_PUBLIC_PATH (config app.public_path, so it also works with a cached
// config). An explicit usePublicPath() from the entry point wins.
$app->afterBootstrapping(LoadConfiguration::class, fn (Application $app) => PublicPath::apply($app));

return $app;
