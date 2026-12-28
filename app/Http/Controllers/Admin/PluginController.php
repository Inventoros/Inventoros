<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Platform\Exceptions\PluginHookFailed;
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
     */
    public function __construct(PluginService $pluginService)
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
            $this->pluginService->activatePlugin($slug);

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
        try {
            $this->pluginService->deactivatePlugin($slug);

            return redirect()->back()
                ->with('success', __('Plugin deactivated successfully.'));
        } catch (PluginHookFailed $e) {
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
        try {
            $this->pluginService->deletePlugin($slug);

            return redirect()->back()
                ->with('success', __('Plugin deleted successfully.'));
        } catch (PluginHookFailed $e) {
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
