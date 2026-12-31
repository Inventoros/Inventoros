<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Platform\Services\Marketplace\MarketplaceClient;
use App\Domains\Platform\Services\Marketplace\MarketplaceException;
use App\Domains\Platform\Services\Marketplace\MarketplaceInstaller;
use App\Domains\Platform\Services\Marketplace\PluginLicenceService;
use App\Domains\Platform\Services\Plugins\PluginSecurityEvents;
use App\Domains\Platform\Services\PluginService;
use App\Domains\Platform\Support\PluginAdministration;
use App\Http\Controllers\Controller;
use App\Jobs\RefreshMarketplaceEntitlementsJob;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Plugins > Marketplace: browse the inventoros.com catalog, connect an
 * account, and install or update plugins in one click.
 */
class PluginMarketplaceController extends Controller
{
    public function __construct(
        private readonly PluginService $plugins,
        private readonly MarketplaceClient $client,
        private readonly MarketplaceInstaller $installer,
        private readonly PluginSecurityEvents $securityEvents,
    ) {}

    public function index(Request $request): Response
    {
        $organization = $request->user()->organization;
        $token = $organization?->marketplace_token;

        $catalog = [];
        $error = null;

        try {
            $catalog = $this->client->catalog($token);
        } catch (MarketplaceException $e) {
            $error = $e->getMessage();
        }

        $origin = null;
        try {
            $origin = $this->client->origin();
        } catch (MarketplaceException) {
            // Already reported through $error.
        }

        $plugins = array_map(function (array $entry) {
            $installed = $this->installer->installedVersion($entry['slug']);
            $fromMarketplace = $installed !== null && MarketplaceInstaller::installedFromMarketplace($entry['slug']);
            $version = is_string($entry['version'] ?? null) ? $entry['version'] : '';

            return [
                'slug' => $entry['slug'],
                'name' => $this->text($entry['name'] ?? null) ?? $entry['slug'],
                'summary' => $this->text($entry['summary'] ?? null) ?? '',
                'version' => $version,
                'requires' => $entry['requires'] ?? null,
                'author' => $entry['author'] ?? null,
                // Loaded by the browser as an image: https only, no mixed content.
                'icon' => $this->safeUrl($entry['icon'] ?? null, httpsOnly: true),
                'homepage' => $this->safeUrl($entry['homepage'] ?? null),
                'pricing_type' => $this->text($entry['pricing_type'] ?? null) ?? 'free',
                'price' => $entry['price'] ?? null,
                'billing_interval' => $entry['billing_interval'] ?? null,
                'is_free' => (bool) ($entry['is_free'] ?? false),
                'has_access' => (bool) ($entry['has_access'] ?? false),
                'installed_version' => $installed,
                'installed_from_marketplace' => $fromMarketplace,
                'update_available' => $fromMarketplace && MarketplaceInstaller::isNewer($version, $installed),
            ];
        }, $catalog);

        return Inertia::render('Plugins/Index', [
            'plugins' => $this->plugins->getAllPlugins(),
            'uploadsEnabled' => $this->plugins->uploadsEnabled(),
            'activeTab' => 'marketplace',
            'canAdministerPlugins' => PluginAdministration::isAdministratorOrganization($request->user()),
            'canInstallPlugins' => PluginAdministration::canAddPluginCode($request->user()),
            'marketplace' => [
                'url' => $origin,
                'configured' => MarketplaceInstaller::publicKeyConfigured(),
                'connected' => $token !== null && $token !== '',
                'account' => $organization?->marketplace_account,
                'plugins' => $plugins,
                'error' => $error,
            ],
        ]);
    }

    public function connect(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:255'],
        ]);

        $token = trim($validated['token']);

        try {
            $account = $this->client->me($token);
        } catch (MarketplaceException $e) {
            return back()->with('error', $e->getMessage());
        }

        $request->user()->organization->forceFill([
            'marketplace_token' => $token,
            'marketplace_account' => [
                'name' => $account['name'],
                'email' => $account['email'],
                'connected_at' => now()->toIso8601String(),
            ],
        ])->save();

        // Fetch the account's signed paid-plugin licences for this
        // organization in the background (plugin_licence()).
        RefreshMarketplaceEntitlementsJob::dispatch((int) $request->user()->organization_id);

        return redirect()->route('plugins.marketplace')
            ->with('success', __('Connected to your inventoros.com account.'));
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $request->user()->organization->forceFill([
            'marketplace_token' => null,
            'marketplace_account' => null,
        ])->save();
        app(PluginLicenceService::class)->forget($request->user()->organization);

        return redirect()->route('plugins.marketplace')
            ->with('success', __('Disconnected from inventoros.com.'));
    }

    public function install(Request $request, string $slug): RedirectResponse
    {
        try {
            $result = $this->installer->install($request->user()->organization, $slug, $request->boolean('activate'));
        } catch (MarketplaceException $e) {
            return back()->with('error', $e->getMessage());
        }

        $described = $this->securityEvents->describe($slug);
        $this->securityEvents->record(SecurityEvent::PLUGIN_INSTALLED, $described);
        if ($result['activated']) {
            $this->securityEvents->record(SecurityEvent::PLUGIN_ACTIVATED, $described);
        }

        if ($result['activation_error'] !== null) {
            return back()->with('warning', __(':name was installed but could not be activated: :error', [
                'name' => $result['name'],
                'error' => $result['activation_error'],
            ]));
        }

        $replace = ['name' => $result['name'], 'version' => $result['version']];

        return back()->with('success', $result['activated']
            ? __(':name :version was installed and activated.', $replace)
            : __(':name :version was installed. Activate it on the Installed tab.', $replace));
    }

    public function update(Request $request, string $slug): RedirectResponse
    {
        try {
            $result = $this->installer->update($request->user()->organization, $slug);
        } catch (MarketplaceException $e) {
            return back()->with('error', $e->getMessage());
        }

        $this->securityEvents->record(SecurityEvent::PLUGIN_UPDATED, $this->securityEvents->describe($slug), [
            'previous_version' => $result['from'],
        ]);

        if ($result['warning'] !== null) {
            return back()->with('warning', __(':name was updated to :version. :warning', [
                'name' => $result['name'],
                'version' => $result['to'],
                'warning' => $result['warning'],
            ]));
        }

        return back()->with('success', __(':name was updated from :from to :to.', [
            'name' => $result['name'],
            'from' => $result['from'],
            'to' => $result['to'],
        ]));
    }

    /**
     * A catalog value shown as text; null when it is missing or not text, so
     * one malformed entry cannot take the page down.
     */
    private function text(mixed $value): ?string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : null;
    }

    /**
     * Only pass http(s) (or https-only) links from the marketplace through to the page.
     */
    private function safeUrl(mixed $url, bool $httpsOnly = false): ?string
    {
        $pattern = $httpsOnly ? '#^https://#i' : '#^https?://#i';

        return is_string($url) && preg_match($pattern, $url) === 1 ? $url : null;
    }
}
