<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\OrganizationInvitation;
use App\Domains\Organizations\Services\OrganizationInvitationService;
use App\Domains\Organizations\Services\OrganizationMembershipService;
use App\Domains\Organizations\Support\OrganizationCalendar;
use App\Domains\Organizations\Support\OrganizationCreation;
use App\Domains\Platform\Services\PluginService;
use App\Domains\Platform\Services\PluginUIService;
use App\Support\StorageAdministration;
use App\Support\UpdateAdministration;
use Illuminate\Http\Request;
use Inertia\Middleware;

/**
 * Middleware for handling Inertia.js requests.
 *
 * Manages asset versioning and shares common props across all
 * Inertia-powered pages including auth state and plugin menu items.
 */
class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        // Get plugin menu items
        $pluginMenuItems = [];
        if ($user) {
            $pluginUIService = app(PluginUIService::class);
            $pluginMenuItems = $pluginUIService->getVisibleMenuItems($user);
        }

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user,
                'permissions' => $user ? $user->getAllPermissions() : [],
                'canManageUpdates' => fn () => UpdateAdministration::canManage($user),
                'canManageStorage' => fn () => StorageAdministration::canManage($user),
                'canCreateOrganizations' => fn () => OrganizationCreation::allows($user),
                // The organization this page was rendered for (sent back on
                // writes, see EnsureActiveOrganizationMatches) and the ones the
                // user can switch to.
                'organization' => fn () => $user?->organization_id
                    ? ['id' => (int) $user->organization_id, 'name' => $user->organization?->name, 'logo_url' => $user->organization?->logo_url]
                    : null,
                'organizations' => fn () => $user
                    ? app(OrganizationMembershipService::class)->organizationsFor($user)
                        ->map(fn (Organization $o) => ['id' => (int) $o->id, 'name' => $o->name])
                        ->values()
                        ->all()
                    : [],
                'pendingInvitations' => function () use ($user): array {
                    // An unverified profile address is not proof that these invitations belong to the viewer.
                    $items = $user?->hasVerifiedEmail() ? app(OrganizationInvitationService::class)->pendingFor($user)
                        ->map(fn (OrganizationInvitation $invitation) => [
                            'id' => $invitation->id,
                            'organization' => $invitation->organization->name,
                        ])->all() : [];

                    return ['count' => count($items), 'items' => $items];
                },
            ],
            'pluginMenuItems' => $pluginMenuItems,
            // Pre-built runtime UI bundles of active plugins; app.js import()s
            // each entry so ZIP-installed plugins get UI without an npm build.
            'pluginAssets' => fn () => $user ? app(PluginService::class)->runtimeAssets() : [],
            'locale' => app()->getLocale(),
            // The organization's regional settings, so the frontend formats
            // money in its currency and date-only values in its date format.
            'regional' => fn () => self::regional($user?->organization),
            'flash' => [
                // Controllers redirect with ->with('success'|'error'|...) in
                // hundreds of places, and none of it reached the browser
                // because it was never shared. The keys below are the four the
                // application actually flashes; anything else stays server-side.
                //
                // Values are passed through untouched. Most are strings and are
                // rendered globally by FlashMessages; the importer flashes a
                // structured ['message' => ..., 'stats' => ...] payload that its
                // own page renders, so this must not coerce or reshape them.
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                'warning' => $request->session()->get('warning'),
                'status' => $request->session()->get('status'),

                // One-time reveal of a webhook signing secret after create/
                // regenerate. Flashed by WebhookController, present for exactly
                // the one redirected request, never persisted into props.
                'newWebhookSecret' => $request->session()->get('newWebhookSecret'),

                // One-time reveal of a new API token's plaintext, flashed by
                // ApiTokenController::store for the one redirected request.
                'newApiToken' => $request->session()->get('newApiToken'),
                'newApiTokenExpiresAt' => $request->session()->get('newApiTokenExpiresAt'),
            ],
            'warehouses' => function () {
                $user = auth()->user();
                if (! $user) {
                    return [];
                }

                return $user->accessibleWarehouses()
                    ->get(['warehouses.id', 'warehouses.name', 'warehouses.code', 'warehouses.is_default'])
                    ->toArray();
            },
            'activeWarehouseId' => function () {
                return session('active_warehouse_id');
            },
            // Badge on the "Approvals" nav item: requests this user can decide.
            'pendingApprovalsCount' => function () use ($user) {
                if (! $user || ! $user->organization_id) {
                    return 0;
                }

                $canApprove = $user->hasAnyPermission([
                    'approve_purchase_orders', 'approve_stock_adjustments', 'approve_stock_transfers', 'approve_orders',
                ]);

                return $canApprove ? app(ApprovalService::class)->pendingCountFor($user) : 0;
            },
        ];
    }

    /**
     * The regional settings the frontend formatters honour.
     *
     * @return array{currency: string, currencies: array<int, string>, date_format: string|null, time_format: string|null, today: string}
     */
    public static function regional(?Organization $organization): array
    {
        return [
            'currency' => $organization?->baseCurrency() ?? config('currencies.default', 'USD'),
            'currencies' => array_keys((array) config('currencies.supported', [])),
            'date_format' => $organization?->date_format ?: null,
            'time_format' => $organization?->time_format ?: null,
            'today' => OrganizationCalendar::today($organization)->toDateString(),
        ];
    }
}
