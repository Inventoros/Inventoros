<?php

declare(strict_types=1);

namespace App\Domains\Platform\Services;

use App\Domains\Organizations\Models\PermissionSet;
use App\Domains\Organizations\Models\Role;
use App\Domains\Platform\Exceptions\PluginHookFailed;
use App\Domains\Platform\Models\Plugin;
use App\Domains\Platform\Services\Plugins\OpcacheResetter;
use App\Domains\Platform\Services\Plugins\PluginAssetPublisher;
use App\Domains\Platform\Services\Plugins\PluginDirectoryMover;
use App\Domains\Platform\Services\Plugins\PluginMainFile;
use App\Domains\Platform\Services\Plugins\PluginPermissionRegistry;
use App\Domains\Platform\Services\Plugins\PluginRequirements;
use App\Domains\Platform\Services\Plugins\PluginVersionMarks;
use App\Domains\Platform\Support\PluginRouteGuard;
use App\Domains\Stock\Models\StockReservation;
use App\Domains\Stock\Services\StockReservationService;
use App\Support\AppVersion;
use App\Support\ArtisanProcess;
use App\Support\ReleaseSignatureVerifier;
use App\Support\SafeZipExtractor;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * Service for managing plugins.
 *
 * Handles plugin discovery, activation, deactivation, deletion,
 * and loading of active plugins at runtime.
 */
final class PluginService
{
    /**
     * @var string Path to the plugins directory
     */
    protected string $pluginsPath;

    /**
     * Publishes and removes plugins' runtime UI bundles under public/plugin-assets.
     */
    protected PluginAssetPublisher $assets;

    /**
     * Initialize the service and ensure plugins directory exists.
     */
    public function __construct()
    {
        $this->pluginsPath = base_path('plugins');
        $this->assets = new PluginAssetPublisher($this->pluginsPath, public_path(PluginAssetPublisher::PUBLIC_DIRECTORY));

        // Ensure plugins directory exists
        if (! File::exists($this->pluginsPath)) {
            File::makeDirectory($this->pluginsPath, config('limits.permissions.directory'), true);
        }
    }

    /**
     * Get all installed plugins with their metadata.
     *
     * @return array<int, array{slug: string, name: string, description: string, version: string, author: string, author_url: string, requires: string, main_file: string, is_active: bool, activated_at: string|null}> List of plugin data arrays
     */
    public function getAllPlugins(): array
    {
        $plugins = [];
        $directories = File::directories($this->pluginsPath);
        // Every plugin's activation status, in one query.
        $records = Plugin::query()->get(['slug', 'is_active', 'activated_at'])->keyBy('slug');

        foreach ($directories as $directory) {
            $pluginSlug = basename($directory);
            if (str_starts_with($pluginSlug, '.')) {
                continue;
            }
            $manifestPath = $directory.'/plugin.json';

            if (File::exists($manifestPath)) {
                $manifest = json_decode(File::get($manifestPath), true);

                if (! is_array($manifest)) {
                    Log::warning('Plugin manifest is not valid JSON; skipping', ['slug' => $pluginSlug]);

                    continue;
                }

                $dbPlugin = $records->get($pluginSlug);

                $plugins[] = [
                    'slug' => $pluginSlug,
                    'name' => $manifest['name'] ?? $pluginSlug,
                    'description' => $manifest['description'] ?? '',
                    'version' => $manifest['version'] ?? '1.0.0',
                    'author' => $manifest['author'] ?? 'Unknown',
                    // Rendered as a link: only http(s), never javascript: or data:.
                    'author_url' => is_string($manifest['author_url'] ?? null) && preg_match('#^https?://#i', $manifest['author_url']) === 1
                        ? $manifest['author_url']
                        : '',
                    'requires' => $manifest['requires'] ?? '1.0.0',
                    'requires_php' => $manifest['requires_php'] ?? null,
                    'has_runtime_ui' => is_array($manifest['ui'] ?? null),
                    'main_file' => $manifest['main_file'] ?? 'Plugin.php',
                    'is_active' => $dbPlugin ? $dbPlugin->is_active : false,
                    'activated_at' => $dbPlugin ? $dbPlugin->activated_at : null,
                ];
            }
        }

        return $plugins;
    }

    /**
     * Get list of activated plugin slugs.
     *
     * @return array<int, string> List of active plugin slugs
     */
    public function getActivatedPlugins(): array
    {
        try {
            return Plugin::active()->pluck('slug')->toArray();
        } catch (\Exception $e) {
            Log::debug('Could not retrieve activated plugins - table may not exist yet', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Activate a plugin.
     *
     * In order: checks the plugin is installed and its `requires` /
     * `requires_php` are met, validates its runtime UI manifest, loads its
     * main file, runs hooks/activate.php, publishes its dist/ assets and fires
     * the `plugin_activated` actions. Only when all of that succeeds is the
     * plugin marked active; any failure leaves it inactive (with published
     * assets removed) and is rethrown with a readable message.
     *
     * @param  string  $slug  The plugin slug to activate
     * @return bool True on successful activation
     *
     * @throws \RuntimeException When the plugin is missing, unsupported or fails to activate.
     */
    public function activatePlugin(string $slug): bool
    {
        $this->assertSafeSlug($slug);

        $manifest = $this->readManifest($slug);
        if ($manifest === null) {
            throw new \RuntimeException("Plugin \"{$slug}\" is not installed (no valid plugin.json).");
        }

        $plugin = Plugin::firstOrCreate(['slug' => $slug], ['is_active' => false]);

        if ($plugin->is_active) {
            return true;
        }

        $name = is_string($manifest['name'] ?? null) ? $manifest['name'] : $slug;

        PluginRequirements::assertMet($manifest, $name);
        $ui = $this->assets->uiFor($slug, $manifest);

        try {
            // Its pages and routes may not collide with the application's (or
            // another plugin's); checked the first time its main file runs in
            // this application, which is when it registers them.
            $firstLoad = ! PluginMainFile::isLoaded(app(), $slug);
            $routesBefore = PluginRouteGuard::snapshot();

            $this->loadPlugin($slug, strict: true);

            if ($firstLoad) {
                PluginRouteGuard::assertNoConflicts($slug, $routesBefore);
            }

            $this->runLifecycleFile($slug, 'activate');

            if ($ui !== null) {
                $this->assets->publish($slug, $this->versionOf($manifest));
            }

            do_action('plugin_activated', $slug);
            do_action("plugin_activated_{$slug}");
        } catch (\Throwable $e) {
            $this->assets->remove($slug);

            Log::error('Plugin activation failed; plugin left inactive', ['slug' => $slug, 'error' => $e->getMessage()]);

            throw new \RuntimeException("{$name} could not be activated: {$e->getMessage()}", 0, $e);
        }

        $plugin->update([
            'is_active' => true,
            'activated_at' => now(),
            'deactivated_at' => null,
        ]);

        $this->refreshRouteCache();

        $this->restartQueueWorkers();

        return true;
    }

    /**
     * Deactivate a plugin.
     *
     * Fires the `plugin_deactivated` actions and runs hooks/deactivate.php,
     * then marks the plugin inactive and removes its published assets. The
     * plugin is deactivated even when its own code fails; that failure is
     * reported afterwards as a PluginHookFailed.
     *
     * @param  string  $slug  The plugin slug to deactivate
     * @return bool True on successful deactivation
     *
     * @throws PluginHookFailed When the plugin was deactivated but its deactivate code failed.
     */
    public function deactivatePlugin(string $slug): bool
    {
        $this->assertSafeSlug($slug);

        $plugin = Plugin::where('slug', $slug)->first();

        if (! $plugin || ! $plugin->is_active) {
            return true;
        }

        $failure = null;

        try {
            do_action('plugin_deactivated', $slug);
            do_action("plugin_deactivated_{$slug}");
            $this->runLifecycleFile($slug, 'deactivate');
        } catch (\Throwable $e) {
            $failure = $e;
            Log::error('Plugin deactivate hook failed; deactivating anyway', ['slug' => $slug, 'error' => $e->getMessage()]);
        }

        $plugin->update([
            'is_active' => false,
            'deactivated_at' => now(),
        ]);

        $this->assets->remove($slug);

        $this->refreshRouteCache();

        $this->restartQueueWorkers();

        if ($failure !== null) {
            throw new PluginHookFailed(
                "The plugin was deactivated, but its deactivate hook failed: {$failure->getMessage()}",
                0,
                $failure
            );
        }

        return true;
    }

    /**
     * Delete a plugin.
     *
     * Fires the `plugin_uninstalling` actions, deactivates the plugin (running
     * hooks/deactivate.php if it was active), runs hooks/uninstall.php, then
     * removes published assets, the database record and the plugin files.
     * Files are removed even when the plugin's own cleanup code fails; that
     * failure is reported afterwards as a PluginHookFailed.
     *
     * @param  string  $slug  The plugin slug to delete
     * @return bool True if plugin existed and was deleted, false if not found
     *
     * @throws PluginHookFailed When the plugin was deleted but its cleanup code failed.
     */
    public function deletePlugin(string $slug): bool
    {
        $this->assertSafeSlug($slug);

        $pluginPath = $this->pluginsPath.'/'.$slug;

        if (! File::exists($pluginPath)) {
            return false;
        }

        // Verify the resolved path stays inside the plugins directory before
        // touching the filesystem — defence-in-depth behind the slug guard.
        $pluginsRoot = realpath($this->pluginsPath);
        $resolved = realpath($pluginPath);
        if (! $pluginsRoot || ! $resolved
            || ! str_starts_with($resolved.DIRECTORY_SEPARATOR, $pluginsRoot.DIRECTORY_SEPARATOR)) {
            throw new \RuntimeException('Plugin path escapes the plugins directory.');
        }

        // Remember the version being removed, so a signed upload cannot bring
        // back an older one afterwards (it may have been copied in by hand).
        $manifest = $this->readManifest($slug);
        if ($manifest !== null) {
            app(PluginVersionMarks::class)->raise($slug, $this->versionOf($manifest));
        }

        $plugin = Plugin::where('slug', $slug)->first();

        // Load plugin so its uninstall hooks can run
        if ($plugin && $plugin->is_active) {
            $this->loadPlugin($slug);
        }

        $failures = [];

        try {
            do_action('plugin_uninstalling', $slug);
            do_action("plugin_uninstalling_{$slug}");
        } catch (\Throwable $e) {
            $failures[] = $e;
        }

        try {
            $this->deactivatePlugin($slug);
        } catch (PluginHookFailed $e) {
            $failures[] = $e->getPrevious() ?? $e;
        }

        try {
            $this->runLifecycleFile($slug, 'uninstall');
        } catch (\Throwable $e) {
            $failures[] = $e;
        }

        try {
            $this->removePluginPermissions($slug);
        } catch (\Throwable $e) {
            $failures[] = $e;
        }

        try {
            $this->releasePluginReservations($slug);
        } catch (\Throwable $e) {
            $failures[] = $e;
        }

        $this->assets->remove($slug);

        if ($plugin) {
            $plugin->delete();
        }

        File::deleteDirectory($pluginPath);

        $this->refreshRouteCache();

        if ($failures !== []) {
            $messages = implode('; ', array_map(fn (\Throwable $e) => $e->getMessage(), $failures));
            Log::error('Plugin cleanup failed during deletion', ['slug' => $slug, 'error' => $messages]);

            throw new PluginHookFailed(
                "The plugin was deleted, but its cleanup code failed, so some of its data may remain: {$messages}",
                0,
                $failures[0]
            );
        }

        return true;
    }

    /**
     * Release every active stock reservation a deleted plugin holds
     * (owner_type = its slug), in every organization, so stock it promised
     * becomes available again. Holds of other plugins and of core stay.
     */
    protected function releasePluginReservations(string $slug): void
    {
        if ($slug === StockReservation::CORE_OWNER) {
            return;
        }

        app(StockReservationService::class)->releaseOwner($slug, StockReservation::UNINSTALLED);
    }

    /**
     * Remove a deleted plugin's permissions ("{slug}.{ability}", see
     * register_permission()) from every role and permission set. Nothing else
     * on those records changes.
     */
    protected function removePluginPermissions(string $slug): void
    {
        foreach ([Role::class, PermissionSet::class] as $model) {
            // Roles and permission sets are few per installation, and the
            // JSON column is matched in PHP so every database behaves alike.
            $model::query()
                ->whereNotNull('permissions')
                ->each(function ($record) use ($slug): void {
                    $permissions = $record->permissions ?? [];
                    $kept = PluginPermissionRegistry::withoutPluginPermissions($permissions, $slug);

                    if (count($kept) !== count($permissions)) {
                        $record->permissions = $kept;
                        $record->save();
                    }
                });
        }
    }

    /**
     * Runtime UI bundles of the active plugins, for the browser to import().
     *
     * Re-publishes a bundle whose public copy has gone missing (an in-place
     * update can replace public/), and skips any plugin whose bundle is
     * invalid rather than failing the page.
     *
     * @return array<int, array{slug: string, entry: string, styles: array<int, string>}>
     */
    public function runtimeAssets(): array
    {
        $assets = [];

        foreach ($this->getActivatedPlugins() as $slug) {
            if (! $this->isSafeSlug($slug)) {
                continue;
            }

            $manifest = $this->readManifest($slug);
            if ($manifest === null) {
                continue;
            }

            try {
                $ui = $this->assets->uiFor($slug, $manifest);
                if ($ui === null) {
                    continue;
                }

                if (! $this->assets->isPublished($slug, $ui['entry'], $this->versionOf($manifest))) {
                    $this->assets->publish($slug, $this->versionOf($manifest));
                }
            } catch (\Throwable $e) {
                Log::warning('Skipping plugin runtime UI', ['slug' => $slug, 'error' => $e->getMessage()]);

                continue;
            }

            $version = rawurlencode($this->versionOf($manifest));
            $url = fn (string $path) => url(PluginAssetPublisher::PUBLIC_DIRECTORY."/{$slug}/{$path}").'?v='.$version;

            $assets[] = [
                'slug' => $slug,
                'entry' => $url($ui['entry']),
                'styles' => array_map($url, $ui['styles']),
            ];
        }

        return $assets;
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function versionOf(array $manifest): string
    {
        return is_string($manifest['version'] ?? null) ? $manifest['version'] : '0';
    }

    /**
     * Read and decode a plugin's manifest, or null when it is missing or not
     * a JSON object.
     *
     * @return array<string, mixed>|null
     */
    protected function readManifest(string $slug): ?array
    {
        $manifestPath = $this->pluginsPath.'/'.$slug.'/plugin.json';

        if (! File::exists($manifestPath)) {
            return null;
        }

        $manifest = json_decode(File::get($manifestPath), true);

        if (! is_array($manifest)) {
            Log::warning('Plugin manifest is not valid JSON; skipping', ['slug' => $slug]);

            return null;
        }

        return $manifest;
    }

    /**
     * Run hooks/{activate,deactivate,uninstall}.php if the plugin ships it.
     *
     * The file is required inside a static closure so it cannot reach this
     * service through $this, and it must resolve inside the plugin directory.
     * Anything it throws propagates to the caller.
     */
    protected function runLifecycleFile(string $slug, string $hook): void
    {
        $pluginPath = realpath($this->pluginsPath.'/'.$slug);
        if ($pluginPath === false) {
            return;
        }

        $file = $pluginPath.DIRECTORY_SEPARATOR.'hooks'.DIRECTORY_SEPARATOR.$hook.'.php';
        if (! is_file($file)) {
            return;
        }

        $resolved = realpath($file);
        if ($resolved === false || ! str_starts_with($resolved, $pluginPath.DIRECTORY_SEPARATOR)) {
            throw new \RuntimeException("hooks/{$hook}.php resolves outside the plugin directory.");
        }

        (static function (string $__lifecycleFile): void {
            require $__lifecycleFile;
        })($resolved);
    }

    /**
     * Whether plugin uploads are currently enabled on this instance.
     *
     * Uploading a plugin grants arbitrary PHP execution inside the running
     * application process (the ZIP is extracted to /plugins and the
     * manifest's main_file is require_once'd at activation), so admin
     * compromise becomes server RCE. The feature is gated behind an
     * explicit env flag (INVENTOROS_ALLOW_PLUGIN_UPLOADS) and is off by
     * default.
     */
    public function uploadsEnabled(): bool
    {
        return (bool) config('plugins.upload_enabled', false);
    }

    /**
     * Enforce plugin signature verification when configured.
     *
     * Off by default. When plugins.signature.required is on this fails closed:
     * a missing public key, missing signature, or mismatch all reject the
     * upload (and delete the staged temp file) before extraction. The detached
     * Ed25519 signature covers the exact bytes of the uploaded ZIP.
     *
     * @param  string  $zipPath  Path to the staged upload on disk.
     * @param  string|null  $signature  Base64 detached signature, or null.
     *
     * @throws \RuntimeException When verification is required and fails.
     */
    protected function verifyPluginSignature(string $zipPath, ?string $signature): void
    {
        if (! (bool) config('plugins.signature.required', false)) {
            return;
        }

        $publicKey = (string) config('plugins.signature.public_key', '');

        if ($publicKey === '') {
            @unlink($zipPath);
            throw new \RuntimeException(
                'Plugin signature verification is required but no public key is configured. '
                .'Set INVENTOROS_PLUGIN_PUBLIC_KEY, or set INVENTOROS_PLUGIN_SIGNATURE_REQUIRED=false.'
            );
        }

        if ($signature === null || trim($signature) === '') {
            @unlink($zipPath);
            throw new \RuntimeException(
                'A plugin signature is required on this instance. Provide the detached '
                .'signature for this plugin ZIP in the signature field.'
            );
        }

        try {
            ReleaseSignatureVerifier::verify($zipPath, $signature, $publicKey);
        } catch (\Throwable $e) {
            @unlink($zipPath);
            throw new \RuntimeException('Plugin failed signature verification: '.$e->getMessage(), 0, $e);
        }
    }

    /**
     * Upload and extract a plugin ZIP file.
     *
     * @param  mixed  $file  The uploaded file instance
     * @param  string|null  $signature  Optional base64 detached Ed25519 signature
     *                                  over the ZIP bytes. Required when
     *                                  plugins.signature.required is enabled.
     * @return array{slug: string, path: string} The extracted plugin slug and path
     *
     * @throws \Exception If uploads disabled, signature required/invalid, ZIP
     *                    cannot be opened, contains path-traversal entries,
     *                    exceeds limits, structure is invalid, plugin exists,
     *                    or plugin.json missing
     */
    public function uploadPlugin($file, ?string $signature = null): array
    {
        if (! $this->uploadsEnabled()) {
            throw new \RuntimeException(
                'Plugin uploads are disabled on this instance. Set '
                .'INVENTOROS_ALLOW_PLUGIN_UPLOADS=true to enable. Note: '
                .'enabling allows admin users to run arbitrary code on this server.'
            );
        }

        $tempName = 'upload-'.bin2hex(random_bytes(8)).'.zip';
        $file->storeAs('temp', $tempName);
        $tempPath = storage_path('app/private/temp/'.$tempName);
        if (! file_exists($tempPath)) {
            // Older Laravel storage layouts use app/temp/ without the
            // private/ prefix; fall back so the resolution works on both.
            $tempPath = storage_path('app/temp/'.$tempName);
        }

        // Verify the archive signature before opening it — a rejected upload
        // must not leave the temp file behind or touch the plugins directory.
        $this->verifyPluginSignature($tempPath, $signature);

        try {
            $this->assertUploadIsAcceptable($tempPath);

            $result = $this->installFromZip($tempPath);
        } finally {
            @unlink($tempPath);
        }

        // An uploaded plugin is local: the marketplace must never update it.
        // Recorded now so its audit trail starts with the upload, and always
        // inactive: a row left active after its folder was removed by hand
        // would otherwise load the new code at the next boot without its
        // activate hook, published assets or an activation event.
        Plugin::updateOrCreate(['slug' => $result['slug']], ['source' => null, 'is_active' => false, 'activated_at' => null]);

        return ['slug' => $result['slug'], 'path' => $result['path']];
    }

    /**
     * Checks on an uploaded archive's plugin.json made before anything is
     * extracted. The folder is the plugin's slug, so a plugin.json that names
     * another slug is refused.
     *
     * When signatures are required, the upload must also not be older than
     * the highest version of the plugin installed, updated or deleted here
     * since 3.1.5 (deleting a plugin keeps that record), unless
     * plugins.allow_downgrade is on: the signature covers only the ZIP's
     * bytes, so an older build the same key once signed would otherwise
     * verify too.
     *
     * @throws \RuntimeException When the upload is refused.
     */
    private function assertUploadIsAcceptable(string $zipPath): void
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException('Failed to open ZIP file');
        }

        try {
            $slug = $this->validateZipArchive($zip);
            $raw = $zip->getFromName($slug.'/plugin.json');
        } finally {
            $zip->close();
        }

        $manifest = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($manifest)) {
            // Extraction reports a missing or invalid plugin.json.
            return;
        }

        if (array_key_exists('slug', $manifest) && $manifest['slug'] !== $slug) {
            throw new \RuntimeException(__('plugin.json names the plugin ":declared", but the package contains ":slug". The folder name is the plugin\'s slug.', [
                'declared' => is_scalar($manifest['slug']) ? (string) $manifest['slug'] : gettype($manifest['slug']),
                'slug' => $slug,
            ]));
        }

        if (! (bool) config('plugins.signature.required', false) || (bool) config('plugins.allow_downgrade', false)) {
            return;
        }

        $highest = app(PluginVersionMarks::class)->highest($slug);
        $highestNormalised = $highest === null ? null : AppVersion::normalise($highest);
        if ($highestNormalised === null) {
            return;
        }

        $version = is_string($manifest['version'] ?? null) ? AppVersion::normalise($manifest['version']) : null;

        if ($version === null) {
            throw new \RuntimeException(__(':slug does not declare a version number in plugin.json, and version :highest was installed here before. Set INVENTOROS_PLUGIN_ALLOW_DOWNGRADE=true to install it anyway.', [
                'slug' => $slug,
                'highest' => $highest,
            ]));
        }

        if (version_compare($version, $highestNormalised, '<')) {
            throw new \RuntimeException(__(':slug :version is older than version :highest, which was installed here before. Set INVENTOROS_PLUGIN_ALLOW_DOWNGRADE=true to install an older version.', [
                'slug' => $slug,
                'version' => $version,
                'highest' => $highest,
            ]));
        }
    }

    /**
     * Install a plugin from a ZIP archive already on disk.
     *
     * This is the one install path shared by manual uploads and marketplace
     * installs. It does NOT decide whether the archive may be installed at
     * all: uploadPlugin() gates on the uploads flag and optional signature,
     * the marketplace installer on its Ed25519 signature and checksum. Every
     * archive, whatever its source, gets the same zip-slip / zip-bomb checks,
     * the single-root-folder rule, the manifest check and `requires`
     * enforcement before it is kept.
     *
     * @param  string  $zipPath  Path to the ZIP on disk (left in place).
     * @param  string|null  $expectedSlug  When set, the archive's root folder must match.
     * @param  string|null  $expectedVersion  When set (the version a marketplace signature covers), plugin.json must declare exactly this version.
     * @return array{slug: string, path: string, manifest: array<string, mixed>}
     *
     * @throws \RuntimeException When the archive is invalid, unsafe, already installed or unsupported.
     */
    public function installFromZip(string $zipPath, ?string $expectedSlug = null, ?string $expectedVersion = null): array
    {
        $installed = $this->extractPluginArchive($zipPath, $this->pluginsPath, $expectedSlug, $expectedVersion);

        app(PluginVersionMarks::class)->raise($installed['slug'], $this->versionOf($installed['manifest']));

        $this->resetOpcache();

        return $installed;
    }

    /**
     * Replace an installed plugin's files with a newer package, keeping its
     * database row (and so its settings and data). The uninstall hook is NOT
     * run.
     *
     * The package is fully validated in a staging directory first. Then an
     * active plugin is deactivated, its files are swapped for the new ones
     * and it is activated again. If re-activation fails the previous files
     * are restored and re-activated, and the failure is rethrown.
     *
     * @return array{slug: string, path: string, manifest: array<string, mixed>, warning: string|null}
     *
     * @throws \RuntimeException When the package is invalid or the update was rolled back.
     */
    public function replaceFromZip(string $zipPath, string $slug, ?string $expectedVersion = null): array
    {
        $this->assertSafeSlug($slug);

        $live = $this->pluginsPath.'/'.$slug;
        if (! File::isDirectory($live)) {
            throw new \RuntimeException("Plugin \"{$slug}\" is not installed.");
        }

        // Stage inside the plugins directory so the swap below is a rename
        // within one filesystem (plugins and storage are separate volumes in
        // the Docker stacks). Discovery skips dot-directories.
        $this->removeStaleStaging();
        $staging = $this->pluginsPath.'/.staging-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($staging);
        $mover = app(PluginDirectoryMover::class);
        $filesTouched = false;

        try {
            $staged = $this->extractPluginArchive($zipPath, $staging, $slug, $expectedVersion);

            $wasActive = (bool) Plugin::where('slug', $slug)->value('is_active');
            $warning = null;

            if ($wasActive) {
                try {
                    $this->deactivatePlugin($slug);
                } catch (PluginHookFailed $e) {
                    $warning = $e->getMessage();
                }
            }

            $backup = $staging.'/__previous';
            if (! $mover->move($live, $backup)) {
                $this->reactivateQuietly($slug, $wasActive);
                throw new \RuntimeException('Could not move the installed plugin aside to update it.');
            }
            $filesTouched = true;

            if (! $mover->move($staged['path'], $live)) {
                $mover->move($backup, $live);
                $this->reactivateQuietly($slug, $wasActive);
                throw new \RuntimeException('Could not move the new plugin version into place.');
            }

            if ($wasActive) {
                try {
                    $this->activatePlugin($slug);
                } catch (\Throwable $e) {
                    File::deleteDirectory($live);
                    $mover->move($backup, $live);
                    $this->reactivateQuietly($slug, true);

                    throw new \RuntimeException("The update was rolled back to the previous version: {$e->getMessage()}", 0, $e);
                }
            }

            app(PluginVersionMarks::class)->raise($slug, $this->versionOf($staged['manifest']));

            return [
                'slug' => $slug,
                'path' => $live,
                'manifest' => $staged['manifest'],
                'warning' => $warning,
            ];
        } finally {
            File::deleteDirectory($staging);

            // New files went live, or the old ones were restored after a
            // failure: either way the web process must drop its cached code.
            if ($filesTouched) {
                $this->resetOpcache();
            }
        }
    }

    /**
     * Remove staging directories left behind by an interrupted update. Recent
     * ones may belong to an update still running, so they are kept.
     */
    private function removeStaleStaging(): void
    {
        // glob(), not File::directories(): the Finder skips dot-directories.
        foreach (glob($this->pluginsPath.'/.staging-*', GLOB_ONLYDIR) ?: [] as $directory) {
            if (File::lastModified($directory) >= time() - 3600) {
                continue;
            }

            // An interrupted update may hold the only copy of the old version.
            if (File::isDirectory($directory.'/__previous')) {
                Log::warning('Interrupted plugin update left the previous version in a staging directory; restore it by hand', [
                    'path' => $directory.'/__previous',
                ]);

                continue;
            }

            File::deleteDirectory($directory);
        }
    }

    private function reactivateQuietly(string $slug, bool $wasActive): void
    {
        if (! $wasActive) {
            return;
        }

        try {
            $this->activatePlugin($slug);
        } catch (\Throwable $e) {
            Log::error('Could not re-activate plugin after a failed update', ['slug' => $slug, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Validate a plugin archive and extract it under $targetRoot.
     *
     * @return array{slug: string, path: string, manifest: array<string, mixed>}
     */
    private function extractPluginArchive(string $zipPath, string $targetRoot, ?string $expectedSlug, ?string $expectedVersion = null): array
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException('Failed to open ZIP file');
        }

        try {
            // Validate every entry BEFORE writing anything to disk.
            $rootFolder = $this->validateZipArchive($zip, $targetRoot);

            if (! $this->isSafeSlug($rootFolder)) {
                throw new \RuntimeException("Invalid plugin structure: \"{$rootFolder}\" is not a valid plugin folder name");
            }

            if ($expectedSlug !== null && $rootFolder !== $expectedSlug) {
                throw new \RuntimeException("The package contains the plugin \"{$rootFolder}\", not \"{$expectedSlug}\"");
            }

            $extractPath = $targetRoot.'/'.$rootFolder;
            if (File::exists($extractPath)) {
                throw new \RuntimeException('Plugin already exists');
            }

            $zip->extractTo($targetRoot);
        } finally {
            $zip->close();
        }

        // Verify the extracted root is still inside the target directory.
        $root = realpath($targetRoot);
        $extractedRoot = realpath($extractPath);
        if (! $root || ! $extractedRoot || ! str_starts_with($extractedRoot.DIRECTORY_SEPARATOR, $root.DIRECTORY_SEPARATOR)) {
            if ($extractedRoot && is_dir($extractedRoot)) {
                File::deleteDirectory($extractedRoot);
            }
            throw new \RuntimeException('Plugin extracted outside the plugins directory');
        }

        $manifestPath = $extractedRoot.'/plugin.json';
        if (! File::exists($manifestPath)) {
            File::deleteDirectory($extractedRoot);
            throw new \RuntimeException('Invalid plugin: missing plugin.json');
        }

        // Refuse a plugin this installation cannot run before it is kept.
        $manifest = json_decode(File::get($manifestPath), true);
        try {
            if (! is_array($manifest)) {
                throw new \RuntimeException('Invalid plugin: plugin.json is not a JSON object');
            }

            if ($expectedVersion !== null && ($manifest['version'] ?? null) !== $expectedVersion) {
                $declared = is_string($manifest['version'] ?? null) ? $manifest['version'] : 'no version';

                throw new \RuntimeException("the package's plugin.json declares {$declared}, but it was signed as version {$expectedVersion}");
            }

            PluginRequirements::assertMet($manifest, is_string($manifest['name'] ?? null) ? $manifest['name'] : $rootFolder);
        } catch (\RuntimeException $e) {
            File::deleteDirectory($extractedRoot);
            throw $e;
        }

        return [
            'slug' => $rootFolder,
            'path' => $extractedRoot,
            'manifest' => $manifest,
        ];
    }

    /**
     * Validate the archive (delegates to SafeZipExtractor) and additionally
     * enforce that the plugin lives under a single top-level directory.
     * Returns that root folder name.
     *
     * @throws \RuntimeException When the archive is invalid or unsafe.
     */
    protected function validateZipArchive(ZipArchive $zip, ?string $destination = null): string
    {
        // Generic zip-slip / zip-bomb checks: path traversal, entry-count
        // cap, uncompressed-size cap. Shared with the in-app updater.
        SafeZipExtractor::validate($zip, $destination ?? $this->pluginsPath, [
            'max_entries' => (int) config('plugins.max_entry_count', 2000),
            'max_bytes' => (int) config('plugins.max_extracted_bytes', 50 * 1024 * 1024),
        ]);

        // Plugin-specific: archive must have exactly one top-level directory
        // because the loader treats that directory name as the plugin slug.
        $rootFolders = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                continue;
            }
            $rootSegment = strstr($stat['name'], '/', true);
            if ($rootSegment === false) {
                throw new \RuntimeException("Plugin ZIP must have a single root folder; found loose file: {$stat['name']}");
            }
            $rootFolders[$rootSegment] = true;
        }

        if (count($rootFolders) === 0) {
            throw new \RuntimeException('Invalid plugin structure: archive is empty');
        }
        if (count($rootFolders) > 1) {
            throw new \RuntimeException('Invalid plugin structure: ZIP must contain exactly one top-level directory');
        }

        return array_key_first($rootFolders);
    }

    /**
     * Load all active plugins.
     */
    public function loadActivePlugins(): void
    {
        $activatedPlugins = $this->getActivatedPlugins();

        foreach ($activatedPlugins as $slug) {
            $this->loadPlugin($slug);
        }
    }

    /**
     * Load a specific plugin.
     *
     * Runs the main plugin file (once per application) and fires the
     * plugin_loaded action.
     * Skips (with a warning) rather than throwing for unsafe slugs because
     * this method runs at application boot for all DB-sourced slugs; a throw
     * here would take down every request.
     *
     * @param  string  $slug  The plugin slug to load
     * @param  bool  $strict  Throw instead of logging when the plugin cannot load (used on activation)
     */
    protected function loadPlugin(string $slug, bool $strict = false): void
    {
        if (! $this->isSafeSlug($slug)) {
            Log::warning('Unsafe plugin slug skipped at load time', ['slug' => $slug]);

            return;
        }

        $pluginPath = $this->pluginsPath.'/'.$slug;
        $manifest = $this->readManifest($slug);

        if ($manifest === null) {
            if ($strict) {
                throw new \RuntimeException('plugin.json is missing or invalid.');
            }

            return;
        }

        $mainFile = basename(is_string($manifest['main_file'] ?? null) ? $manifest['main_file'] : 'Plugin.php');
        $pluginFile = realpath($pluginPath.'/'.$mainFile);

        if (! $pluginFile || ! str_starts_with($pluginFile, realpath($pluginPath))) {
            Log::warning('Plugin main_file path traversal attempt blocked', ['slug' => $slug, 'main_file' => $manifest['main_file'] ?? null]);

            if ($strict) {
                throw new \RuntimeException("The main file \"{$mainFile}\" was not found in the plugin directory.");
            }

            return;
        }

        // Load the plugin file - it will have access to all helper functions.
        // At boot (non-strict) failures are isolated: a parse error or throw
        // while loading one plugin must not take down every request. On
        // activation (strict) the failure propagates so the plugin stays off.
        // Once per application, not once per process: route:cache boots a
        // second application in the same process and must see the plugin's
        // pages too (see PluginMainFile).
        if (PluginMainFile::isLoaded(app(), $slug)) {
            return;
        }

        try {
            // Attribute what the main file registers (pages, menu items,
            // widgets) to this plugin.
            app(PluginUIService::class)->whileLoading(
                $slug,
                fn () => PluginMainFile::load(app(), $slug, $pluginFile, $manifest),
            );

            // Run the plugin's init action if it exists
            do_action('plugin_loaded', $slug, $manifest);
        } catch (\Throwable $e) {
            if ($strict) {
                throw $e;
            }

            Log::error('Failed to load plugin; skipping', ['slug' => $slug, 'error' => $e->getMessage()]);
        }
    }

    /**
     * A plugin slug is the basename of a directory under /plugins. Reject
     * anything that could escape that directory when concatenated into a
     * filesystem path (traversal, separators, absolute paths).
     */
    private function isSafeSlug(string $slug): bool
    {
        return $slug !== ''
            && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\z/', $slug) === 1
            && ! str_contains($slug, '..');
    }

    private function assertSafeSlug(string $slug): void
    {
        if (! $this->isSafeSlug($slug)) {
            throw new \RuntimeException('Invalid plugin slug.');
        }
    }

    /** Gracefully reload long-running workers after plugin hooks change. */
    protected function restartQueueWorkers(): void
    {
        try {
            if (Artisan::call('queue:restart') !== 0) {
                Log::warning('Plugin state changed; run php artisan queue:restart to reload worker hooks.');
            }
        } catch (\Throwable) {
            Log::warning('Could not signal queue workers after a plugin change; run php artisan queue:restart.');
        }
    }

    /**
     * Rebuild a cached route table after a plugin's routes appear or go.
     *
     * With `route:cache` (part of `optimize`), a plugin's routes exist only
     * once they are in the cache, so a newly activated plugin's pages 404ed
     * and a deactivated one's stayed routable. The stale cache is cleared
     * first (uncached routes are always right), then rebuilt in a separate
     * PHP process: route:cache boots a second application and would re-point
     * this request's facades at it. If the rebuild fails the routes simply
     * stay uncached.
     */
    protected function refreshRouteCache(): void
    {
        try {
            $this->rebuildRouteCache();
        } finally {
            $this->resetOpcache();
        }
    }

    /**
     * The production image never revalidates cached PHP files; drop them so
     * this process sees the plugin code and route cache that were just written.
     */
    private function resetOpcache(): void
    {
        app(OpcacheResetter::class)->reset();
    }

    private function rebuildRouteCache(): void
    {
        if (! app()->routesAreCached()) {
            return;
        }

        try {
            Artisan::call('route:clear');
        } catch (\Throwable $e) {
            Log::warning('Could not clear the route cache after a plugin change', ['error' => $e->getMessage()]);

            return;
        }

        $processes = app(ArtisanProcess::class);
        if (! $processes->available()) {
            Log::info('Route cache cleared after a plugin change; run php artisan route:cache to rebuild it');

            return;
        }

        try {
            $processes->run('route:cache');
        } catch (\Throwable $e) {
            Log::warning('Could not rebuild the route cache after a plugin change; routes are left uncached', ['error' => $e->getMessage()]);

            try {
                Artisan::call('route:clear');
            } catch (\Throwable) {
                // Already reported above.
            }
        }
    }
}
