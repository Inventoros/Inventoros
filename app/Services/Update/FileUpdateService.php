<?php

declare(strict_types=1);

namespace App\Services\Update;

use App\Support\CanonicalHost;
use App\Support\PublicPath;
use App\Support\ReleaseSignatureVerifier;
use App\Support\SafeZipExtractor;
use Exception;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\StreamInterface;
use ZipArchive;

/**
 * Service for handling file operations during updates.
 *
 * Downloads release archives, checks their release.json manifest, and
 * installs the cPanel package layout (`inventoros/` into the application
 * directory, `public_html/` into the web root). Also restores the files of
 * a pre-update backup.
 */
class FileUpdateService
{
    /** The only package layout this updater knows how to install. */
    public const LAYOUT = 'cpanel-v1';

    public const MANIFEST = 'release.json';

    /**
     * Top-level entries of the package's `inventoros/` folder that are never
     * copied over an install: they hold the operator's configuration,
     * uploads, logs, sessions and installed plugins. The version marker is
     * written separately, only after the migrations succeed.
     */
    private const APP_SKIP = ['storage', 'plugins', 'VERSION', '.env', 'node_modules', '.git'];

    /**
     * Web root entries that are runtime state (published plugin UI bundles,
     * the storage symlink, the Vite dev marker) and are never replaced.
     */
    private const WEB_SKIP = ['plugin-assets', 'plugins', 'storage', 'hot'];

    /**
     * Web root files the operator may have customised: only written when
     * they do not exist yet.
     */
    private const WEB_KEEP_IF_PRESENT = ['.htaccess', '.user.ini', 'web.config', 'robots.txt'];

    /**
     * What a restore puts back into the application directory (see
     * replaceFiles()). The web root is handled separately.
     */
    private const RESTORED_DIRECTORIES = ['app', 'bootstrap', 'config', 'database', 'lang', 'resources', 'routes', 'vendor'];

    private const RESTORED_FILES = ['composer.json', 'composer.lock', 'artisan', 'VERSION'];

    /**
     * Names of the entries an update run leaves in the temp directory: the
     * downloaded package, its extracted copy (and the `_final` folder used
     * while flattening it), the detached signature, and the folder a backup
     * is unpacked into during a restore. Only these are ever swept; anything
     * else in the directory (a plugin upload in flight, say) is left alone.
     */
    /**
     * A restore unpacks the backup into restore_{unix time}_{random}. One
     * started less than this long ago may still be running (the update lock
     * it holds expires after three hours, a large restore can take longer),
     * so the sweep never removes it, whatever age limit it was given.
     */
    public const RESTORE_RUNNING_SECONDS = 21600;

    private const RESTORE_FOLDER = '/^restore_(\d{9,11})(?:_|$)/';

    private const TEMP_ARTIFACT_PATTERNS = [
        '/^update_[A-Za-z0-9_]+\.zip$/',
        '/^extracted_[A-Za-z0-9_]+$/',
        '/^signature_[A-Za-z0-9_]+\.sig$/',
        '/^restore_[A-Za-z0-9_]+$/',
    ];

    /** Matches the line of the cPanel front controller that locates the app. */
    private const LARAVEL_PATH_LINE = '/^([ \t]*)\$laravelPath\s*=\s*[^;]+;/m';

    /**
     * @var string Path to temporary storage directory for update files
     */
    protected string $tempPath;

    /**
     * @param  string|null  $basePath  The application directory to install into
     *                                 (defaults to base_path()).
     * @param  string|null  $publicPath  The web root to install into (defaults
     *                                   to public_path(), which honours
     *                                   APP_PUBLIC_PATH on split installs).
     * @param  string|null  $tempPath  Where downloads are unpacked (defaults
     *                                 to storage/app/temp).
     */
    public function __construct(
        protected ?string $basePath = null,
        protected ?string $publicPath = null,
        ?string $tempPath = null,
    ) {
        $this->tempPath = rtrim($tempPath ?? storage_path('app/temp'), '/\\');
    }

    /**
     * The application directory updates are installed into.
     */
    public function basePath(): string
    {
        return rtrim($this->basePath ?? base_path(), '/\\');
    }

    /**
     * The web root updates are installed into.
     */
    public function publicPath(): string
    {
        return rtrim($this->publicPath ?? public_path(), '/\\');
    }

    /**
     * Download release from URL.
     *
     * @param  string  $url  The URL to download the release from
     * @return string Path to the downloaded ZIP file
     *
     * @throws Exception If download fails
     */
    public function downloadRelease(string $url): string
    {
        $this->assertAllowedDownloadUrl($url);

        $this->ensureTempDirectoryExists();

        $zipPath = "{$this->tempPath}/update_".time().'_'.bin2hex(random_bytes(4)).'.zip';

        try {
            $this->fetch($url, $zipPath, (int) config('update.max_download_bytes', 200 * 1024 * 1024), 'release');
        } catch (\Throwable $e) {
            $this->removeTempEntry($zipPath);

            throw $e;
        }

        return $zipPath;
    }

    /**
     * GET a URL, following redirects by hand, and stream the body to disk.
     *
     * GitHub answers every release asset with a 302 to a short-lived signed
     * storage URL, so redirects must be followed. Guzzle's automatic
     * following would accept any Location, so each hop is taken one at a time
     * instead: it must be https, its host must be in update.download_hosts
     * (or be the host of the allowlisted starting URL), and at most
     * update.max_redirects hops are allowed. The body is written in chunks
     * and the transfer is abandoned (and the partial file removed) as soon as
     * it passes $maxBytes, whatever Content-Length claimed.
     *
     * @throws Exception When a hop is refused, the chain is too long, the
     *                   server answers with an error, or the body is too big.
     */
    protected function fetch(string $url, string $destination, int $maxBytes, string $what): void
    {
        $maxRedirects = max(0, (int) config('update.max_redirects', 5));
        $startHost = CanonicalHost::of($url) ?? '';
        $current = $url;

        for ($hop = 0; ; $hop++) {
            $this->assertAllowedHop($current, $startHost);

            $response = Http::withOptions(['allow_redirects' => false, 'stream' => true])
                ->timeout(config('limits.timeouts.file_download'))
                ->get($current);

            if ($response->redirect()) {
                if ($hop >= $maxRedirects) {
                    throw new Exception("Too many redirects while downloading the {$what} (more than {$maxRedirects}).");
                }

                $location = trim((string) $response->header('Location'));
                if ($location === '') {
                    throw new Exception("The {$what} download redirected without a Location header.");
                }

                $current = $this->resolveLocation($current, $location);

                continue;
            }

            if (! $response->successful()) {
                throw new Exception("Failed to download the {$what} (HTTP {$response->status()}).");
            }

            $declared = $response->header('Content-Length');
            if ($declared !== '' && is_numeric($declared) && (int) $declared > $maxBytes) {
                throw new Exception("The {$what} download exceeds the size limit of {$maxBytes} bytes.");
            }

            $this->streamBody($response->toPsrResponse()->getBody(), $destination, $maxBytes, $what);

            return;
        }
    }

    /**
     * Copy a response body to disk in chunks, enforcing the size cap.
     *
     * @throws Exception
     */
    private function streamBody(StreamInterface $body, string $destination, int $maxBytes, string $what): void
    {
        $handle = @fopen($destination, 'wb');
        if ($handle === false) {
            throw new Exception("Could not write the {$what} download to {$destination}.");
        }

        $written = 0;
        $complete = false;

        try {
            while (! $body->eof()) {
                $chunk = $body->read(1024 * 1024);
                if ($chunk === '') {
                    continue;
                }

                $written += strlen($chunk);
                if ($written > $maxBytes) {
                    throw new Exception("The {$what} download exceeds the size limit of {$maxBytes} bytes.");
                }

                if (fwrite($handle, $chunk) === false) {
                    throw new Exception("Could not write the {$what} download to disk.");
                }
            }

            $complete = true;
        } finally {
            fclose($handle);
            $body->close();

            if (! $complete) {
                @unlink($destination);
            }
        }
    }

    /**
     * Every hop of a download must be https and go to an allowlisted host.
     *
     * @throws Exception
     */
    protected function assertAllowedHop(string $url, string $startHost): void
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if ($scheme !== 'https') {
            throw new Exception("Refusing to download over '{$scheme}': update downloads must use https.");
        }

        // Noncanonical hosts (userinfo, backslashes, percent-escapes, trailing
        // dots, non-ASCII) are refused: the HTTP client could read them as a
        // different host from the one compared here.
        $host = CanonicalHost::of($url);
        if ($host === null) {
            throw new Exception(
                'Refusing to download from a URL whose host is not written in canonical form: it cannot be '
                .'checked against the update download allowlist (INVENTOROS_UPDATE_HOSTS).'
            );
        }

        $allowed = array_map('strtolower', (array) config('update.download_hosts', []));
        if ($startHost !== '') {
            $allowed[] = $startHost;
        }

        if (! in_array($host, $allowed, true)) {
            throw new Exception(
                "Refusing to follow a redirect to {$host}: the host is not in the update download allowlist "
                .'(INVENTOROS_UPDATE_HOSTS).'
            );
        }
    }

    /**
     * Resolve a Location header (absolute, scheme-relative or path-relative)
     * against the URL that returned it.
     */
    protected function resolveLocation(string $base, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location)) {
            return $location;
        }

        $parts = parse_url($base);
        $scheme = $parts['scheme'] ?? 'https';
        $authority = $parts['host'] ?? '';
        if (isset($parts['port'])) {
            $authority .= ':'.$parts['port'];
        }

        if (str_starts_with($location, '//')) {
            return $scheme.':'.$location;
        }

        if (str_starts_with($location, '/')) {
            return "{$scheme}://{$authority}{$location}";
        }

        $path = $parts['path'] ?? '/';
        $directory = substr($path, 0, (int) strrpos($path, '/') + 1);

        return "{$scheme}://{$authority}{$directory}{$location}";
    }

    /**
     * Reject any download URL that doesn't start with an allowlisted prefix.
     *
     * The default allowlist points at this project's GitHub release endpoint.
     * Operators using a mirror or fork can override via the
     * INVENTOROS_UPDATE_PREFIXES env var (see config/update.php).
     *
     * @throws Exception If the URL does not match any allowed prefix.
     */
    protected function assertAllowedDownloadUrl(string $url): void
    {
        // Compare parsed parts, not raw text: https only, the prefix's exact
        // host and port, and a path that cannot be normalised (by the client
        // or the server) to somewhere outside the prefix.
        $host = CanonicalHost::of($url);
        $path = parse_url($url, PHP_URL_PATH);

        if ($host !== null
            && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https'
            && is_string($path)
            && $this->isPlainDownloadPath($path)) {
            $port = parse_url($url, PHP_URL_PORT);

            foreach ((array) config('update.download_url_prefixes', []) as $prefix) {
                if (! is_string($prefix) || $prefix === ''
                    || strtolower((string) parse_url($prefix, PHP_URL_SCHEME)) !== 'https'
                    || CanonicalHost::of($prefix) !== $host
                    || parse_url($prefix, PHP_URL_PORT) !== $port) {
                    continue;
                }

                if (str_starts_with($path, (string) parse_url($prefix, PHP_URL_PATH))) {
                    return;
                }
            }
        }

        throw new Exception(
            'Update download URL is not in the allowed list. Add the prefix '
            .'to INVENTOROS_UPDATE_PREFIXES (the download allowlist) if you trust the source.'
        );
    }

    /**
     * A download path with no dot-dot sequence, backslash or percent-encoded
     * dot, slash or backslash: nothing a client or server could resolve to a
     * different path than the one compared with the prefix.
     */
    private function isPlainDownloadPath(string $path): bool
    {
        return ! str_contains($path, '..')
            && ! str_contains($path, '\\')
            && preg_match('/%(?:2e|2f|5c)/i', $path) !== 1;
    }

    /**
     * Verify the downloaded archive against its detached Ed25519 signature
     * before it is extracted over the live application.
     *
     * Fails closed: with signature verification required (the default) but no
     * public key configured, this refuses the update rather than trusting an
     * unverified download. Operators who knowingly run unsigned builds set
     * INVENTOROS_UPDATE_SIGNATURE_REQUIRED=false.
     *
     * @param  string  $zipPath  Path to the downloaded archive on disk.
     * @param  string  $downloadUrl  The URL the archive came from; the detached
     *                               signature is fetched from this URL plus the
     *                               configured asset suffix (default `.sig`).
     *
     * @throws Exception When verification is required and fails for any reason.
     */
    public function verifyArchiveSignature(string $zipPath, string $downloadUrl): void
    {
        $required = (bool) config('update.signature.required', true);
        $publicKey = (string) config('update.signature.public_key', '');

        if (! $required) {
            if ($publicKey === '') {
                Log::warning('Update signature verification is disabled; installing an unverified archive.', [
                    'component' => 'update_service',
                ]);
            }

            return;
        }

        if ($publicKey === '') {
            throw new Exception(
                'Update signature verification is required but no signing public key is configured. '
                .'Set INVENTOROS_UPDATE_PUBLIC_KEY, or set INVENTOROS_UPDATE_SIGNATURE_REQUIRED=false '
                .'to install unsigned updates (not recommended).'
            );
        }

        $signatureB64 = $this->downloadSignature($downloadUrl);

        ReleaseSignatureVerifier::verify($zipPath, $signatureB64, $publicKey);
    }

    /**
     * Download the detached signature that sits next to the release asset.
     *
     * The signature URL is the download URL plus the configured suffix, so it
     * is served from the same allowlisted host and re-checked against the
     * allowlist before any bytes are fetched.
     *
     * @throws Exception When the signature cannot be retrieved.
     */
    protected function downloadSignature(string $downloadUrl): string
    {
        $suffix = (string) config('update.signature.asset_suffix', '.sig');
        $signatureUrl = $downloadUrl.$suffix;

        $this->assertAllowedDownloadUrl($signatureUrl);

        $this->ensureTempDirectoryExists();
        $path = "{$this->tempPath}/signature_".bin2hex(random_bytes(6)).'.sig';

        try {
            $this->fetch($signatureUrl, $path, 64 * 1024, 'signature');

            return trim((string) File::get($path));
        } catch (Exception $e) {
            throw new Exception(
                'Update signature could not be downloaded. The release must ship a detached '
                ."signature at {$suffix} alongside the archive. ({$e->getMessage()})",
                0,
                $e
            );
        } finally {
            @unlink($path);
        }
    }

    /**
     * Extract ZIP file to temporary directory.
     *
     * Handles GitHub's root folder structure by flattening if necessary.
     *
     * @param  string  $zipPath  Path to the ZIP file
     * @return string Path to the extracted directory
     *
     * @throws Exception If extraction fails
     */
    public function extractZip(string $zipPath): string
    {
        $extractPath = "{$this->tempPath}/extracted_".time().'_'.bin2hex(random_bytes(4));

        try {
            File::makeDirectory($extractPath, 0755, true, true);

            $zip = new ZipArchive;
            if ($zip->open($zipPath) !== true) {
                throw new Exception('Could not open downloaded ZIP file');
            }

            try {
                SafeZipExtractor::validate($zip, $extractPath, [
                    'max_entries' => (int) config('update.max_entry_count', 50000),
                    'max_bytes' => (int) config('update.max_extracted_bytes', 300 * 1024 * 1024),
                ]);

                // GitHub releases often have a root folder, we need to handle that
                $zip->extractTo($extractPath);
            } finally {
                $zip->close();
            }

            // Check if there's a single root directory
            $contents = File::directories($extractPath);
            if (count($contents) === 1 && count(File::files($extractPath)) === 0) {
                // Move contents up one level
                $rootDir = $contents[0];
                $tempExtractPath = $extractPath.'_final';
                File::moveDirectory($rootDir, $tempExtractPath);
                File::deleteDirectory($extractPath);
                File::moveDirectory($tempExtractPath, $extractPath);
            }
        } catch (\Throwable $e) {
            // The caller never learns the folder's name when extraction
            // fails, so nothing may be left behind here.
            $this->removeTempEntry($extractPath);
            $this->removeTempEntry($extractPath.'_final');

            throw $e;
        }

        return $extractPath;
    }

    /**
     * Check an extracted release package before anything on the live install
     * is touched.
     *
     * The package must carry a release.json manifest for the expected
     * version and the cPanel layout, that version must be newer than the
     * installed one, this server's PHP must be inside the
     * manifest's supported range, the package must contain the files the
     * installer relies on, and the web root must be locatable.
     *
     * @param  string|null  $expectedVersion  The version being installed, or
     *                                        null to accept the manifest's own.
     * @return array{version: string, layout: string, min_php?: string|null, max_php?: string|null}
     *
     * @throws Exception When the package must not be installed.
     */
    public function validateRelease(string $extractPath, ?string $expectedVersion): array
    {
        $manifestPath = $extractPath.'/'.self::MANIFEST;

        if (! is_file($manifestPath)) {
            throw new Exception(
                'The downloaded archive is not an Inventoros release package: it has no '.self::MANIFEST.' manifest.'
            );
        }

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (! is_array($manifest)) {
            throw new Exception('The release package manifest ('.self::MANIFEST.') is not valid JSON.');
        }

        $version = ltrim(trim((string) ($manifest['version'] ?? '')), 'v');
        if ($version === '') {
            throw new Exception('The release package manifest does not name a version.');
        }

        $layout = (string) ($manifest['layout'] ?? '');
        if ($layout !== self::LAYOUT) {
            throw new Exception("Unsupported release package layout '{$layout}' (this updater installs '".self::LAYOUT."').");
        }

        if ($expectedVersion !== null && $version !== ltrim($expectedVersion, 'v')) {
            throw new Exception("The release package is for version {$version}, not ".ltrim($expectedVersion, 'v').'.');
        }

        // The manifest and VERSION file are inside the signed archive; the
        // release API's tag name is not. Only ever move forward: an older
        // signed release could bring back fixed vulnerabilities, and
        // migrations only run forward.
        $packagedVersionFile = $extractPath.'/inventoros/VERSION';
        if (is_file($packagedVersionFile) && ltrim(trim((string) file_get_contents($packagedVersionFile)), 'v') !== $version) {
            throw new Exception('The release package is inconsistent: inventoros/VERSION does not match '.self::MANIFEST.'.');
        }

        $installed = $this->installedVersion();
        if (! version_compare($version, $installed, '>')) {
            throw new Exception(
                "Inventoros {$version} is not newer than the installed version {$installed}. "
                .'The updater only installs newer releases; restore a backup to go back.'
            );
        }

        $minPhp = trim((string) ($manifest['min_php'] ?? ''));
        if ($minPhp !== '' && version_compare($this->phpVersion(), $minPhp, '<')) {
            throw new Exception(
                "Inventoros {$version} requires PHP {$minPhp} or newer, but this server runs PHP {$this->phpVersion()}. "
                .'Upgrade PHP first (in cPanel: MultiPHP Manager), then run the update again.'
            );
        }

        $maxPhp = trim((string) ($manifest['max_php'] ?? ''));
        if ($maxPhp !== '' && ! $this->phpAtMost($maxPhp)) {
            throw new Exception(
                "Inventoros {$version} supports PHP up to {$maxPhp}, but this server runs PHP {$this->phpVersion()}."
            );
        }

        foreach (['inventoros/vendor/autoload.php', 'inventoros/bootstrap/app.php', 'inventoros/artisan', 'public_html/index.php'] as $required) {
            if (! is_file($extractPath.'/'.$required)) {
                throw new Exception("The release package is incomplete: {$required} is missing.");
            }
        }

        if (! preg_match(self::LARAVEL_PATH_LINE, (string) file_get_contents($extractPath.'/public_html/index.php'))) {
            throw new Exception('The release package front controller (public_html/index.php) does not define $laravelPath.');
        }

        $webRoot = $this->publicPath();
        if (! is_file($webRoot.'/index.php')) {
            throw new Exception(
                "Could not find the web root (no index.php in {$webRoot}). On a split install set APP_PUBLIC_PATH "
                .'in .env to your public_html directory, or run the update from Admin > Updates.'
            );
        }

        $unwritable = $this->unwritablePaths($extractPath);
        if ($unwritable !== []) {
            $shown = array_slice($unwritable, 0, 5);
            $more = count($unwritable) > count($shown) ? ' and '.(count($unwritable) - count($shown)).' more' : '';

            throw new Exception(
                'The update cannot replace the application files: '.implode(', ', $shown).$more
                .' cannot be written by the user PHP runs as. Nothing was changed. On Docker, upgrade by '
                .'pulling the new image instead; otherwise give that user write access and run the update again.'
            );
        }

        $manifest['version'] = $version;

        return $manifest;
    }

    /**
     * The existing paths installRelease() would have to write but this
     * process cannot: the application directory, the entries the package
     * replaces in it, the VERSION file, the web root and the web root
     * entries it overwrites.
     *
     * Checked before maintenance mode, because a failure halfway through the
     * file swap also stops the rollback (it writes the same paths), which
     * leaves the site in maintenance mode. The Docker image keeps its code
     * owned by root, so the in-app updater must stop here there.
     *
     * @return array<int, string>
     */
    public function unwritablePaths(string $extractPath): array
    {
        $paths = [];
        $check = function (string $path) use (&$paths): void {
            if (file_exists($path) && ! is_writable($path)) {
                $paths[] = $path;
            }
        };

        $base = $this->basePath();
        $check($base);
        // Not replaced from the package, but written last (writeVersion()).
        $check("{$base}/VERSION");
        foreach ($this->entries($extractPath.'/inventoros') as $name) {
            if (! in_array($name, self::APP_SKIP, true) && ! $this->isEnvFile($name)) {
                $check("{$base}/{$name}");
            }
        }

        $webRoot = $this->publicPath();
        $check($webRoot);
        foreach ($this->entries($extractPath.'/public_html') as $name) {
            if (! in_array($name, self::WEB_SKIP, true) && ! in_array($name, self::WEB_KEEP_IF_PRESENT, true)) {
                $check("{$webRoot}/{$name}");
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * The existing paths replaceFiles() would have to write but this process
     * cannot. Checked before a restore, for the same reason as above: it
     * swaps whole directories in and out.
     *
     * @return array<int, string>
     */
    public function unrestorablePaths(): array
    {
        $base = $this->basePath();
        $paths = array_map(
            fn (string $name): string => "{$base}/{$name}",
            [...self::RESTORED_DIRECTORIES, ...self::RESTORED_FILES],
        );

        return array_values(array_unique(array_filter(
            [$base, ...$paths, $this->publicPath()],
            fn (string $path): bool => file_exists($path) && ! is_writable($path),
        )));
    }

    /**
     * Bytes held by an extracted package, and by the largest directory an
     * install of it replaces (each one is staged as a full copy next to the
     * installed directory before the swap).
     *
     * @return array{bytes: int, largest: int}
     */
    public function packageSize(string $extractPath): array
    {
        $largest = 0;

        foreach ($this->entries($extractPath.'/inventoros') as $name) {
            $path = "{$extractPath}/inventoros/{$name}";
            if (is_dir($path) && ! in_array($name, self::APP_SKIP, true)) {
                $largest = max($largest, $this->entrySize($path));
            }
        }

        $build = $extractPath.'/public_html/build';
        if (is_dir($build)) {
            $largest = max($largest, $this->entrySize($build));
        }

        return ['bytes' => $this->entrySize($extractPath), 'largest' => $largest];
    }

    /**
     * The version recorded in the install's VERSION file ('1.0.0' when it
     * has none, as UpdateService reports).
     */
    public function installedVersion(): string
    {
        $file = $this->basePath().'/VERSION';
        $version = is_file($file) ? ltrim(trim((string) file_get_contents($file)), 'v') : '';

        return $version !== '' ? $version : '1.0.0';
    }

    /**
     * Install an extracted cPanel package over the live application.
     *
     * - `inventoros/` goes into the application directory. Code directories
     *   (app, config, database, resources, routes, vendor, ...) are replaced
     *   whole, so files dropped from the release disappear. storage/,
     *   plugins/, .env and bootstrap/cache are never touched.
     * - `public_html/` goes into the web root. build/ is replaced whole;
     *   index.php is rewritten to point at the real application directory;
     *   other files are overwritten; plugin-assets/ and the storage link are
     *   runtime state and left alone; .htaccess, .user.ini, web.config and
     *   robots.txt are only written when missing. Nothing else in the web
     *   root is deleted.
     *
     * @throws \RuntimeException When a file cannot be copied.
     */
    public function installRelease(string $extractPath): void
    {
        $source = $extractPath.'/inventoros';
        $base = $this->basePath();

        foreach ($this->entries($source) as $name) {
            if (in_array($name, self::APP_SKIP, true) || $this->isEnvFile($name)) {
                continue;
            }

            $from = "{$source}/{$name}";
            $to = "{$base}/{$name}";

            if ($name === 'bootstrap' && is_dir($from)) {
                // bootstrap/cache holds compiled caches; optimize:clear
                // empties it and optimize rebuilds it after the swap.
                foreach ($this->entries($from) as $child) {
                    if ($child !== 'cache') {
                        $this->installEntry("{$from}/{$child}", "{$to}/{$child}");
                    }
                }
                File::ensureDirectoryExists("{$to}/cache");

                continue;
            }

            $this->installEntry($from, $to);
        }

        $this->installWebRoot($extractPath.'/public_html', $this->publicPath(), restoring: false);

        $this->recordWebRoot();
    }

    /**
     * Installs from before 2.0 never recorded their web root, so CLI commands
     * on a split install wrote to <app>/public. Record it in .env (only when
     * missing) so the next `php artisan` run sees the same web root.
     */
    protected function recordWebRoot(): void
    {
        $value = PublicPath::envValue($this->basePath(), $this->publicPath());
        $envFile = $this->basePath().'/.env';

        if ($value === null || ! is_file($envFile) || ! is_writable($envFile)) {
            return;
        }

        $contents = (string) file_get_contents($envFile);
        if (preg_match('/^\s*APP_PUBLIC_PATH\s*=/m', $contents) === 1) {
            return;
        }

        $line = 'APP_PUBLIC_PATH="'.addcslashes($value, '"\\$').'"';
        $separator = ($contents === '' || str_ends_with($contents, "\n")) ? '' : "\n";

        file_put_contents($envFile, $contents.$separator.$line."\n");
    }

    /**
     * Record the installed version.
     */
    public function writeVersion(string $version): void
    {
        File::put($this->basePath().'/VERSION', $version);
    }

    /**
     * Restore application files from an extracted pre-update backup.
     *
     * Each directory is staged and swapped in with renames (see
     * replaceDirectory()), so a copy that fails, a full disk say, leaves the
     * installed directory where it was instead of deleted.
     *
     * @param  string  $sourcePath  Path to the extracted backup
     */
    public function replaceFiles(string $sourcePath): void
    {
        $basePath = $this->basePath();

        foreach (self::RESTORED_DIRECTORIES as $dir) {
            $sourceDir = "{$sourcePath}/{$dir}";
            $destDir = "{$basePath}/{$dir}";

            if (File::exists($sourceDir)) {
                if ($dir === 'database') {
                    // Leave a live SQLite database alone: restoreDatabase()
                    // puts back the consistent snapshot taken for the backup.
                    $this->replaceDirectoryContents($sourceDir, $destDir, fn (string $name): bool => preg_match('/\.sqlite3?(-wal|-shm|-journal)?$/', $name) === 1);

                    continue;
                }

                $this->replaceDirectory($sourceDir, $destDir);
            }
        }

        // Backups taken by this version hold the web root (wherever it
        // lives) under public/; older ones hold <app>/public.
        if (File::exists("{$sourcePath}/public")) {
            if ($this->backupHoldsWebRoot($sourcePath)) {
                $this->installWebRoot("{$sourcePath}/public", $this->publicPath(), restoring: true);
            } else {
                $this->replaceDirectory("{$sourcePath}/public", "{$basePath}/public");
            }
        }

        foreach (self::RESTORED_FILES as $file) {
            if (File::exists("{$sourcePath}/{$file}")) {
                $this->copyFile("{$sourcePath}/{$file}", "{$basePath}/{$file}");
            }
        }
    }

    /**
     * Copy a web root tree into the live web root (see installRelease()).
     */
    protected function installWebRoot(string $source, string $webRoot, bool $restoring): void
    {
        File::ensureDirectoryExists($webRoot);

        foreach ($this->entries($source) as $name) {
            if (in_array($name, self::WEB_SKIP, true)) {
                continue;
            }

            $from = "{$source}/{$name}";
            $to = "{$webRoot}/{$name}";

            if (! $restoring && in_array($name, self::WEB_KEEP_IF_PRESENT, true) && file_exists($to)) {
                continue;
            }

            if ($name === 'index.php' && ! $restoring) {
                $this->putFile($to, $this->pointFrontControllerAtApp((string) file_get_contents($from)));

                continue;
            }

            if (is_dir($from)) {
                if ($name === 'build') {
                    $this->replaceDirectory($from, $to);
                } elseif (! File::copyDirectory($from, $to)) {
                    throw new \RuntimeException("Failed to copy '{$name}' into the web root");
                }

                continue;
            }

            $this->copyFile($from, $to);
        }
    }

    /**
     * Point the packaged front controller at this install's application
     * directory, which need not be ../inventoros.
     */
    protected function pointFrontControllerAtApp(string $contents): string
    {
        $expression = $this->laravelPathExpression();

        return (string) preg_replace_callback(
            self::LARAVEL_PATH_LINE,
            fn (array $m) => $m[1].'$laravelPath = '.$expression.';',
            $contents,
            1
        );
    }

    /**
     * A PHP expression for the application directory as seen from the web
     * root: relative to __DIR__ when possible, so the install survives a
     * home directory rename, otherwise absolute.
     */
    protected function laravelPathExpression(): string
    {
        $from = PublicPath::normalize(realpath($this->publicPath()) ?: $this->publicPath());
        $to = PublicPath::normalize(realpath($this->basePath()) ?: $this->basePath());

        $relative = PublicPath::relative($from, $to);
        if ($relative === null) {
            return var_export($to, true);
        }

        return $relative === '' ? '__DIR__' : "__DIR__.'/{$relative}'";
    }

    /**
     * Install one file or directory, replacing a directory whole.
     */
    protected function installEntry(string $from, string $to): void
    {
        if (! is_dir($from)) {
            $this->copyFile($from, $to);

            return;
        }

        if (basename($to) === 'database') {
            // The default SQLite database (database/database.sqlite, plus its
            // -wal/-shm/-journal files) lives here and is open while the
            // update runs, so this directory is never moved: its other
            // contents are replaced in place around the database files.
            $this->replaceDirectoryContents($from, $to, fn (string $name): bool => preg_match('/\.sqlite3?(-wal|-shm|-journal)?$/', $name) === 1);

            return;
        }

        $this->replaceDirectory($from, $to);
    }

    /**
     * Replace a directory's contents in place, keeping the top-level entries
     * $keep accepts.
     *
     * @param  callable(string): bool  $keep
     *
     * @throws \RuntimeException
     */
    protected function replaceDirectoryContents(string $from, string $to, callable $keep): void
    {
        File::ensureDirectoryExists($to);

        foreach ($this->entries($to) as $name) {
            if ($keep($name)) {
                continue;
            }

            $path = "{$to}/{$name}";
            is_dir($path) && ! is_link($path) ? File::deleteDirectory($path) : File::delete($path);
        }

        foreach ($this->entries($from) as $name) {
            if ($keep($name)) {
                continue;
            }

            $source = "{$from}/{$name}";
            if (is_dir($source) ? ! File::copyDirectory($source, "{$to}/{$name}") : ! File::copy($source, "{$to}/{$name}")) {
                throw new \RuntimeException("Failed to copy '".basename($to)."/{$name}' during the update");
            }
        }
    }

    /**
     * Replace a directory with a copy of another.
     *
     * The copy is staged next to the destination first and swapped in with
     * renames, so the window in which the directory is missing or half
     * written is as short as the filesystem allows.
     *
     * @throws \RuntimeException
     */
    protected function replaceDirectory(string $from, string $to): void
    {
        $suffix = bin2hex(random_bytes(4));
        $staged = "{$to}.incoming-{$suffix}";
        $outgoing = "{$to}.outgoing-{$suffix}";

        if (! File::copyDirectory($from, $staged)) {
            File::deleteDirectory($staged);
            throw new \RuntimeException("Failed to copy '".basename($to)."' during the update");
        }

        $hadOld = is_dir($to);
        if ($hadOld && ! @rename($to, $outgoing)) {
            // Cannot move the old tree aside (e.g. a locked file on Windows):
            // fall back to replacing it in place.
            File::deleteDirectory($staged);
            File::deleteDirectory($to);
            if (! File::copyDirectory($from, $to)) {
                throw new \RuntimeException("Failed to copy '".basename($to)."' during the update");
            }

            return;
        }

        if (! @rename($staged, $to)) {
            if ($hadOld) {
                @rename($outgoing, $to);
            }
            File::deleteDirectory($staged);
            throw new \RuntimeException("Failed to move the new '".basename($to)."' into place");
        }

        if ($hadOld) {
            File::deleteDirectory($outgoing);
        }
    }

    /**
     * Clear what replaceDirectory() leaves when its process is killed
     * mid-swap: <dir>.incoming-* (the staged copy) and <dir>.outgoing-* (the
     * directory moved aside) in the application directory and the web root.
     * When <dir> itself is missing, the process died between the two
     * renames, and the outgoing copy is moved back instead of deleted. Call
     * only while holding the update locks.
     *
     * @return list<string> The names removed or moved back.
     */
    public function removeStagedCopies(): array
    {
        $handled = [];

        foreach (array_unique([$this->basePath(), $this->publicPath()]) as $root) {
            foreach ($this->entries($root) as $name) {
                if (preg_match('/^(.+)\.(incoming|outgoing)-[0-9a-f]{8}$/', $name, $match) !== 1) {
                    continue;
                }

                $path = "{$root}/{$name}";
                $original = "{$root}/{$match[1]}";

                if (! is_dir($path) || is_link($path)) {
                    continue;
                }

                if ($match[2] === 'outgoing' && ! file_exists($original) && @rename($path, $original)) {
                    $handled[] = $name;

                    continue;
                }

                File::deleteDirectory($path);
                if (! file_exists($path)) {
                    $handled[] = $name;
                }
            }
        }

        return $handled;
    }

    /**
     * @throws \RuntimeException
     */
    protected function copyFile(string $from, string $to): void
    {
        File::ensureDirectoryExists(dirname($to));

        if (! File::copy($from, $to)) {
            throw new \RuntimeException("Failed to copy '".basename($to)."' during the update");
        }
    }

    /**
     * @throws \RuntimeException
     */
    protected function putFile(string $path, string $contents): void
    {
        File::ensureDirectoryExists(dirname($path));

        if (File::put($path, $contents) === false) {
            throw new \RuntimeException("Failed to write '".basename($path)."' during the update");
        }
    }

    /**
     * Names in a directory (including dotfiles), sorted.
     *
     * @return array<int, string>
     */
    protected function entries(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $names = array_values(array_diff(scandir($directory) ?: [], ['.', '..']));
        sort($names);

        return $names;
    }

    private function isEnvFile(string $name): bool
    {
        return $name !== '.env.example' && preg_match('/^\.env(\..+)?$/', $name) === 1;
    }

    /**
     * Whether a backup's public/ folder is a copy of the web root (backups
     * made by this version record that in their manifest).
     */
    protected function backupHoldsWebRoot(string $sourcePath): bool
    {
        $manifest = $sourcePath.'/'.BackupService::MANIFEST;
        if (! is_file($manifest)) {
            return false;
        }

        $data = json_decode((string) file_get_contents($manifest), true);

        return is_array($data) && ($data['public'] ?? null) === BackupService::PUBLIC_WEB_ROOT;
    }

    protected function phpVersion(): string
    {
        return PHP_VERSION;
    }

    /**
     * Whether this PHP is within a maximum. "8.5" means any 8.5.x;
     * "8.5.3" is an exact ceiling.
     */
    protected function phpAtMost(string $max): bool
    {
        if (preg_match('/^\d+\.\d+$/', $max) === 1) {
            return version_compare(PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION, $max, '<=');
        }

        return version_compare($this->phpVersion(), $max, '<=');
    }

    /**
     * Remove one update run's temporary files: the downloaded package and
     * its extracted copy (plus the `_final` folder used while flattening it).
     * Either may be null when the run stopped before creating it.
     *
     * @param  string|null  $zipPath  Path to the downloaded ZIP file
     * @param  string|null  $extractPath  Path to the extracted directory
     *
     * @throws \RuntimeException When an entry exists but cannot be removed.
     */
    public function cleanup(?string $zipPath, ?string $extractPath): void
    {
        $failed = [];
        $paths = array_filter([$zipPath, $extractPath, $extractPath === null ? null : $extractPath.'_final']);

        foreach ($paths as $path) {
            if (! $this->removeTempEntry($path)) {
                $failed[] = basename($path);
            }
        }

        if ($failed !== []) {
            throw new \RuntimeException('Could not remove update temp files: '.implode(', ', $failed));
        }
    }

    /**
     * Delete update leftovers from the temp directory: downloaded packages,
     * extracted packages, signatures and restore folders (see
     * TEMP_ARTIFACT_PATTERNS). Nothing else in the directory is touched.
     *
     * @param  int|null  $olderThanSeconds  Only entries last modified at least
     *                                      this long ago; null for all of them.
     * @param  bool  $dryRun  Report what would be removed without removing it.
     * @return array{removed: list<string>, failed: list<string>, bytes: int}
     */
    public function removeTempArtifacts(?int $olderThanSeconds = null, bool $dryRun = false): array
    {
        $result = ['removed' => [], 'failed' => [], 'bytes' => 0];
        $cutoff = $olderThanSeconds === null ? null : time() - max(0, $olderThanSeconds);

        // A temp directory that is itself a link is not swept: deleting
        // through it would reach outside storage.
        if (! is_dir($this->tempPath) || is_link($this->tempPath)) {
            return $result;
        }

        foreach ($this->entries($this->tempPath) as $name) {
            if (! $this->isTempArtifact($name)) {
                continue;
            }

            $path = "{$this->tempPath}/{$name}";
            $stat = @lstat($path);
            if ($stat === false || ($cutoff !== null && $stat['mtime'] > $cutoff) || $this->restoreMayBeRunning($name)) {
                continue;
            }

            $bytes = $this->entrySize($path);

            if (! $dryRun && ! $this->removeTempEntry($path)) {
                $result['failed'][] = $name;

                continue;
            }

            $result['removed'][] = $name;
            $result['bytes'] += $bytes;
        }

        return $result;
    }

    /**
     * Whether a restore_* folder belongs to a restore started recently
     * enough to still be running (judged by the start time in its name).
     */
    private function restoreMayBeRunning(string $name): bool
    {
        if (preg_match(self::RESTORE_FOLDER, $name, $match) !== 1) {
            return false;
        }

        return (int) $match[1] > time() - self::RESTORE_RUNNING_SECONDS;
    }

    /**
     * Whether a temp directory entry name is one an update run creates.
     */
    public function isTempArtifact(string $name): bool
    {
        foreach (self::TEMP_ARTIFACT_PATTERNS as $pattern) {
            if (preg_match($pattern, $name) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Remove one temp file or folder without following symbolic links: a
     * link is removed itself, never what it points at, and links inside a
     * folder are unlinked rather than descended into.
     *
     * @return bool False when the entry exists but could not be removed.
     */
    protected function removeTempEntry(string $path): bool
    {
        if (is_link($path)) {
            // A link to a directory is removed with rmdir() on Windows.
            return @unlink($path) || @rmdir($path) || ! is_link($path);
        }

        if (is_dir($path)) {
            File::deleteDirectory($path);

            return ! file_exists($path);
        }

        if (! file_exists($path)) {
            return true;
        }

        return @unlink($path) || ! file_exists($path);
    }

    /**
     * Bytes held by a temp entry, not counting anything behind a link.
     */
    protected function entrySize(string $path): int
    {
        if (is_link($path)) {
            return 0;
        }

        if (! is_dir($path)) {
            return (int) @filesize($path);
        }

        $bytes = 0;
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($items as $item) {
            if (! $item->isLink() && $item->isFile()) {
                $bytes += (int) $item->getSize();
            }
        }

        return $bytes;
    }

    /**
     * Get temp path.
     *
     * @return string The temporary storage path
     */
    public function getTempPath(): string
    {
        return $this->tempPath;
    }

    /**
     * Ensure temp directory exists.
     */
    protected function ensureTempDirectoryExists(): void
    {
        if (! File::exists($this->tempPath)) {
            File::makeDirectory($this->tempPath, config('limits.permissions.directory'), true);
        }
    }
}
