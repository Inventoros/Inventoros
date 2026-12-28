<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Platform\Exceptions\PluginHookFailed;
use App\Domains\Platform\Models\Plugin;
use App\Domains\Platform\Services\Plugins\PluginSecurityEvents;
use App\Domains\Platform\Services\PluginService;
use App\Domains\Platform\Support\PluginAdministration;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller for managing plugins.
 *
 * Handles plugin listing, upload, activation, deactivation, and deletion.
 */
class PluginController extends Controller
{
    /**
     * @var PluginService The plugin service instance
     */
    protected PluginService $pluginService;

    /**
     * Create a new controller instance.
     *
     * @param  PluginService  $pluginService  The plugin service instance
     * @param  PluginSecurityEvents  $securityEvents  Records each plugin change as a security event
     */
    public function __construct(PluginService $pluginService, protected PluginSecurityEvents $securityEvents)
    {
        $this->pluginService = $pluginService;
    }

    /**
     * Display a listing of plugins.
     */
    public function index(): Response
    {
        $plugins = $this->pluginService->getAllPlugins();

        return Inertia::render('Plugins/Index', [
            'plugins' => $plugins,
            'uploadsEnabled' => $this->pluginService->uploadsEnabled(),
            'activeTab' => 'installed',
            'marketplace' => null,
            'canAdministerPlugins' => PluginAdministration::isAdministratorOrganization(request()->user()),
            'canInstallPlugins' => PluginAdministration::canAddPluginCode(request()->user()),
        ]);
    }

    /**
     * Upload a new plugin.
     *
     * @param  Request  $request  The incoming HTTP request containing the plugin file
     */
    public function upload(Request $request): RedirectResponse
    {
        if (! $this->pluginService->uploadsEnabled()) {
            return redirect()->route('plugins.index')
                ->with('error', __('Plugin uploads are disabled on this instance. Set INVENTOROS_ALLOW_PLUGIN_UPLOADS=true in your environment to enable. Note: this grants any admin user remote code execution on this server — see SECURITY.md.'));
        }

        $request->validate([
            'plugin' => 'required|file|mimes:zip|mimetypes:application/zip,application/x-zip-compressed|max:'.config('limits.uploads.plugin_max_kb'),
            'signature' => 'nullable|string|max:1024',
        ]);

        try {
            $result = $this->pluginService->uploadPlugin($request->file('plugin'), $request->input('signature'));

            $this->securityEvents->record(SecurityEvent::PLUGIN_UPLOADED, $this->securityEvents->describe($result['slug']), [
                'source' => PluginSecurityEvents::SOURCE_UPLOAD,
                'signature' => (bool) config('plugins.signature.required', false)
                    ? PluginSecurityEvents::SIGNATURE_VERIFIED
                    : PluginSecurityEvents::SIGNATURE_NOT_REQUIRED,
            ]);

            return redirect()->route('plugins.index')
                ->with('success', __('Plugin uploaded successfully. You can now activate it.'));
        } catch (\Exception $e) {
            Log::error('Plugin upload failed', [
                'error' => $e->getMessage(),
                'file' => $request->file('plugin')?->getClientOriginalName(),
            ]);

            return redirect()->back()
                ->with('error', __('Failed to upload plugin: ').$e->getMessage());
        }
    }

    /**
     * Activate a plugin.
     *
     * @param  string  $slug  The plugin slug to activate
     */
    public function activate(string $slug): RedirectResponse
    {
        try {
            $wasActive = (bool) Plugin::where('slug', $slug)->value('is_active');

            $this->pluginService->activatePlugin($slug);

            if (! $wasActive) {
                $this->securityEvents->record(SecurityEvent::PLUGIN_ACTIVATED, $this->securityEvents->describe($slug));
            }

            return redirect()->back()
                ->with('success', __('Plugin activated successfully.'));
        } catch (\Exception $e) {
            Log::error('Plugin activation failed', [
                'slug' => $slug,
                'error' => $e->getMessage(),
            ]);

            return redirect()->back()
                ->with('error', $e->getMessage());
        }
    }

    /**
     * Deactivate a plugin.
     *
     * @param  string  $slug  The plugin slug to deactivate
     */
    public function deactivate(string $slug): RedirectResponse
    {
        $wasActive = (bool) Plugin::where('slug', $slug)->value('is_active');
        $recordDeactivation = function () use ($slug, $wasActive): void {
            if ($wasActive) {
                $this->securityEvents->record(SecurityEvent::PLUGIN_DEACTIVATED, $this->securityEvents->describe($slug));
            }
        };

        try {
            $this->pluginService->deactivatePlugin($slug);
            $recordDeactivation();

            return redirect()->back()
                ->with('success', __('Plugin deactivated successfully.'));
        } catch (PluginHookFailed $e) {
            // Deactivated even though its own deactivate code failed.
            $recordDeactivation();

            return redirect()->back()->with('warning', $e->getMessage());
        } catch (\Exception $e) {
            Log::error('Plugin deactivation failed', [
                'slug' => $slug,
                'error' => $e->getMessage(),
            ]);

            return redirect()->back()
                ->with('error', __('Failed to deactivate plugin: ').$e->getMessage());
        }
    }

    /**
     * Delete a plugin.
     *
     * @param  string  $slug  The plugin slug to delete
     */
    public function destroy(string $slug): RedirectResponse
    {
        // Described before deleting: the record and files are gone afterwards.
        $described = $this->securityEvents->describe($slug);

        try {
            if ($this->pluginService->deletePlugin($slug)) {
                $this->securityEvents->record(SecurityEvent::PLUGIN_DELETED, $described);
            }

            return redirect()->back()
                ->with('success', __('Plugin deleted successfully.'));
        } catch (PluginHookFailed $e) {
            // Deleted even though its own cleanup code failed.
            $this->securityEvents->record(SecurityEvent::PLUGIN_DELETED, $described);

            return redirect()->back()->with('warning', $e->getMessage());
        } catch (\Exception $e) {
            Log::error('Plugin deletion failed', [
                'slug' => $slug,
                'error' => $e->getMessage(),
            ]);

            return redirect()->back()
                ->with('error', __('Failed to delete plugin: ').$e->getMessage());
        }
    }
}
