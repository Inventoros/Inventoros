<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Platform\Services\PluginService;
use App\Domains\Platform\Services\Plugins\OpcacheResetter;
use App\Models\System\SystemSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Feature\Concerns\InteractsWithFixturePlugins;
use Tests\TestCase;
use ZipArchive;

/**
 * The production image never revalidates cached PHP files, so every plugin
 * operation that rewrites code must reset opcache for the web process.
 */
final class PluginOpcacheResetTest extends TestCase
{
    use InteractsWithFixturePlugins;
    use RefreshDatabase;

    /** @var object{calls: int, snapshots: array<int, mixed>} */
    private object $spy;

    protected function setUp(): void
    {
        parent::setUp();
        SystemSetting::set('installed', true, 'boolean');

        $spy = new class extends OpcacheResetter
        {
            public int $calls = 0;

            /** @var array<int, mixed> */
            public array $snapshots = [];

            public ?\Closure $snapshot = null;

            public function reset(): void
            {
                $this->calls++;
                $this->snapshots[] = $this->snapshot ? ($this->snapshot)() : null;
            }
        };
        $this->app->instance(OpcacheResetter::class, $spy);
        $this->spy = $spy;
    }

    protected function tearDown(): void
    {
        $this->tearDownFixturePlugins();
        File::deleteDirectory(base_path('plugins/opcache-fresh'));
        parent::tearDown();
    }

    private function zipFile(string $slug, string $version): string
    {
        $path = tempnam(sys_get_temp_dir(), 'opc-').'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString("{$slug}/plugin.json", json_encode([
            'name' => 'Opcache '.$slug, 'description' => 'x', 'version' => $version,
            'author' => 'Tests', 'requires' => '1.0.0', 'main_file' => 'Plugin.php',
        ]));
        $zip->addFromString("{$slug}/Plugin.php", "<?php\n");
        $zip->close();

        return $path;
    }

    public function test_install_resets_opcache_after_the_files_are_in_place(): void
    {
        $this->spy->snapshot = fn () => file_exists(base_path('plugins/opcache-fresh/Plugin.php'));

        app(PluginService::class)->installFromZip($this->zipFile('opcache-fresh', '1.0.0'), 'opcache-fresh');

        $this->assertSame(1, $this->spy->calls);
        $this->assertTrue($this->spy->snapshots[0]);
    }

    public function test_failed_install_does_not_reset(): void
    {
        try {
            app(PluginService::class)->installFromZip(tempnam(sys_get_temp_dir(), 'bad-'), 'opcache-fresh');
        } catch (\Throwable) {
        }

        $this->assertSame(0, $this->spy->calls);
    }

    public function test_replace_resets_opcache_after_the_new_version_is_live(): void
    {
        $slug = $this->makeFixturePlugin(['version' => '1.0.0']);
        $this->spy->snapshot = fn () => json_decode((string) file_get_contents(base_path("plugins/{$slug}/plugin.json")), true)['version'];

        app(PluginService::class)->replaceFromZip($this->zipFile($slug, '2.0.0'), $slug);

        $this->assertGreaterThanOrEqual(1, $this->spy->calls);
        $this->assertSame('2.0.0', end($this->spy->snapshots));
    }

    public function test_replace_resets_opcache_after_a_rollback_restored_the_old_files(): void
    {
        $slug = $this->makeFixturePlugin(['version' => '1.0.0']);
        app(PluginService::class)->activatePlugin($slug);
        $before = $this->spy->calls;
        $this->spy->snapshot = fn () => json_decode((string) file_get_contents(base_path("plugins/{$slug}/plugin.json")), true)['version'];

        $zip = $this->zipFile($slug, '2.0.0');
        $z = new ZipArchive;
        $z->open($zip);
        $z->addFromString("{$slug}/hooks/activate.php", $this->recordingHook('activate-v2', throws: true));
        $z->close();

        try {
            app(PluginService::class)->replaceFromZip($zip, $slug);
            $this->fail('The update should have been rolled back.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('rolled back', $e->getMessage());
        }

        $this->assertGreaterThan($before, $this->spy->calls);
        $this->assertSame('1.0.0', end($this->spy->snapshots));
    }

    public function test_delete_resets_opcache_after_the_files_are_gone(): void
    {
        $slug = $this->makeFixturePlugin();
        $this->spy->snapshot = fn () => file_exists(base_path("plugins/{$slug}"));

        app(PluginService::class)->deletePlugin($slug);

        $this->assertGreaterThanOrEqual(1, $this->spy->calls);
        $this->assertFalse(end($this->spy->snapshots));
    }

    public function test_route_cache_refresh_resets_opcache(): void
    {
        $slug = $this->makeFixturePlugin();

        app(PluginService::class)->activatePlugin($slug);
        $this->assertGreaterThanOrEqual(1, $this->spy->calls);

        $after = $this->spy->calls;
        app(PluginService::class)->deactivatePlugin($slug);
        $this->assertGreaterThan($after, $this->spy->calls);
    }

    public function test_resetter_is_a_safe_noop_when_opcache_is_unavailable(): void
    {
        $resetter = new class extends OpcacheResetter
        {
            public int $resets = 0;

            protected function available(): bool
            {
                return false;
            }

            protected function resetCache(): void
            {
                $this->resets++;
            }
        };

        $resetter->reset();
        $this->assertSame(0, $resetter->resets);
    }

    public function test_resetter_never_throws(): void
    {
        $resetter = new class extends OpcacheResetter
        {
            protected function available(): bool
            {
                return true;
            }

            protected function resetCache(): void
            {
                throw new \RuntimeException('boom');
            }
        };

        $resetter->reset();
        $this->addToAssertionCount(1);
    }

    public function test_the_real_resetter_runs_under_the_cli(): void
    {
        (new OpcacheResetter)->reset();
        $this->addToAssertionCount(1);
    }
}
