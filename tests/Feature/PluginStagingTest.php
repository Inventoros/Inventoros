<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Platform\Services\PluginService;
use App\Domains\Platform\Services\Plugins\PluginDirectoryMover;
use App\Models\Plugin;
use App\Models\System\SystemSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Feature\Concerns\InteractsWithFixturePlugins;
use Tests\TestCase;
use ZipArchive;

/**
 * Plugin updates must work when /plugins and /storage are separate volumes:
 * the live directory is only ever renamed within the plugins directory.
 */
final class PluginStagingTest extends TestCase
{
    use InteractsWithFixturePlugins;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        SystemSetting::set('installed', true, 'boolean');
    }

    protected function tearDown(): void
    {
        $this->tearDownFixturePlugins();
        foreach (array_merge($this->stagingDirectories(), glob(base_path('plugins/.hidden'), GLOB_ONLYDIR) ?: []) as $dir) {
            File::deleteDirectory($dir);
        }
        parent::tearDown();
    }

    /**
     * @param  array<string, string>  $files
     */
    private function zipFile(string $slug, string $version, array $files = []): string
    {
        $path = tempnam(sys_get_temp_dir(), 'stg-').'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString("{$slug}/plugin.json", json_encode([
            'name' => 'Staging '.$slug, 'description' => 'x', 'version' => $version,
            'author' => 'Tests', 'requires' => '1.0.0', 'main_file' => 'Plugin.php',
        ]));
        $zip->addFromString("{$slug}/Plugin.php", "<?php\n");
        foreach ($files as $name => $contents) {
            $zip->addFromString("{$slug}/{$name}", $contents);
        }
        $zip->close();

        return $path;
    }

    /**
     * Swap in a mover that records every rename attempt, optionally failing
     * them the way a cross-device rename does.
     */
    private function recordingMover(bool $failRenames): PluginDirectoryMover
    {
        $mover = new class($failRenames) extends PluginDirectoryMover
        {
            /** @var array<int, array{string, string}> */
            public array $renames = [];

            public function __construct(private readonly bool $fail) {}

            protected function rename(string $from, string $to): bool
            {
                $this->renames[] = [$from, $to];

                return $this->fail ? false : parent::rename($from, $to);
            }
        };
        $this->app->instance(PluginDirectoryMover::class, $mover);

        return $mover;
    }

    public function test_replace_stages_inside_the_plugins_directory(): void
    {
        $slug = $this->makeFixturePlugin(['version' => '1.0.0']);
        $mover = $this->recordingMover(false);

        app(PluginService::class)->replaceFromZip($this->zipFile($slug, '2.0.0'), $slug);

        $root = str_replace('\\', '/', base_path('plugins')).'/';
        $this->assertNotEmpty($mover->renames);
        foreach ($mover->renames as [$from, $to]) {
            $this->assertStringStartsWith($root, str_replace('\\', '/', $from));
            $this->assertStringStartsWith($root, str_replace('\\', '/', $to));
        }
        $this->assertStringContainsString('.staging-', $mover->renames[0][1]);
        $this->assertSame([], $this->stagingDirectories());
        $this->assertSame('2.0.0', json_decode((string) file_get_contents(base_path("plugins/{$slug}/plugin.json")), true)['version']);
    }

    public function test_discovery_ignores_staging_and_dot_directories(): void
    {
        $slug = $this->makeFixturePlugin();
        foreach (['.staging-abc', '.hidden'] as $dir) {
            File::ensureDirectoryExists(base_path("plugins/{$dir}/{$slug}"));
            File::copy(base_path("plugins/{$slug}/plugin.json"), base_path("plugins/{$dir}/plugin.json"));
        }

        $slugs = array_column(app(PluginService::class)->getAllPlugins(), 'slug');

        $this->assertContains($slug, $slugs);
        $this->assertNotContains('.staging-abc', $slugs);
        $this->assertNotContains('.hidden', $slugs);
    }

    public function test_failed_rename_falls_back_to_copy_and_the_update_succeeds(): void
    {
        $slug = $this->makeFixturePlugin(['version' => '1.0.0'], ['old-only.txt' => 'old', 'sub/a.txt' => 'a']);
        $mover = $this->recordingMover(true);
        $service = app(PluginService::class);

        $service->replaceFromZip($this->zipFile($slug, '2.0.0', ['new-only.txt' => 'new']), $slug);

        $this->assertNotEmpty($mover->renames);
        $this->assertSame('2.0.0', json_decode((string) file_get_contents(base_path("plugins/{$slug}/plugin.json")), true)['version']);
        $this->assertFileExists(base_path("plugins/{$slug}/new-only.txt"));
        $this->assertFileDoesNotExist(base_path("plugins/{$slug}/old-only.txt"));
        $this->assertSame([], $this->stagingDirectories());
    }

    public function test_rollback_restores_the_old_plugin_when_the_new_one_fails_with_copy_fallback(): void
    {
        $slug = $this->makeFixturePlugin(['version' => '1.0.0'], ['old-only.txt' => 'old']);
        $mover = $this->recordingMover(true);
        $service = app(PluginService::class);
        $service->activatePlugin($slug);

        $zip = $this->zipFile($slug, '2.0.0', ['hooks/activate.php' => $this->recordingHook('activate-v2', throws: true)]);

        try {
            $service->replaceFromZip($zip, $slug);
            $this->fail('The update should have been rolled back.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('rolled back', $e->getMessage());
        }

        $this->assertSame('1.0.0', json_decode((string) file_get_contents(base_path("plugins/{$slug}/plugin.json")), true)['version']);
        $this->assertFileExists(base_path("plugins/{$slug}/old-only.txt"));
        $this->assertTrue((bool) Plugin::where('slug', $slug)->value('is_active'));
        $this->assertSame([], $this->stagingDirectories());
    }

    public function test_stale_staging_directories_are_removed_on_the_next_replace(): void
    {
        $slug = $this->makeFixturePlugin(['version' => '1.0.0']);
        $stale = base_path('plugins/.staging-stale');
        File::ensureDirectoryExists($stale);
        touch($stale, time() - 7200);
        $fresh = base_path('plugins/.staging-fresh');
        File::ensureDirectoryExists($fresh);

        app(PluginService::class)->replaceFromZip($this->zipFile($slug, '2.0.0'), $slug);

        $this->assertDirectoryDoesNotExist($stale);
        $this->assertDirectoryExists($fresh);
    }

    /**
     * @return array<int, string>
     */
    private function stagingDirectories(): array
    {
        return glob(base_path('plugins/.staging-*'), GLOB_ONLYDIR) ?: [];
    }

    public function test_a_copy_is_kept_when_the_source_cannot_be_deleted(): void
    {
        $from = base_path('plugins/.staging-move-from');
        $to = base_path('plugins/.staging-move-to');
        File::ensureDirectoryExists($from.'/sub');
        File::put($from.'/a.txt', 'a');
        File::put($from.'/sub/b.txt', 'b');

        $mover = new class extends PluginDirectoryMover
        {
            protected function rename(string $from, string $to): bool
            {
                return false;
            }

            protected function deleteSource(string $path): bool
            {
                return false;
            }
        };

        try {
            $this->assertFalse($mover->move($from, $to));
            $this->assertFileExists($to.'/a.txt');
            $this->assertFileExists($to.'/sub/b.txt');
        } finally {
            File::deleteDirectory($from);
            File::deleteDirectory($to);
        }
    }

    public function test_stale_staging_with_a_previous_version_is_kept(): void
    {
        $slug = $this->makeFixturePlugin(['version' => '1.0.0']);
        $keep = base_path('plugins/.staging-interrupted');
        File::ensureDirectoryExists($keep.'/__previous');
        File::put($keep.'/__previous/plugin.json', '{}');
        touch($keep, time() - 7200);
        $drop = base_path('plugins/.staging-empty');
        File::ensureDirectoryExists($drop.'/leftover');
        touch($drop, time() - 7200);

        app(PluginService::class)->replaceFromZip($this->zipFile($slug, '2.0.0'), $slug);

        $this->assertFileExists($keep.'/__previous/plugin.json');
        $this->assertDirectoryDoesNotExist($drop);
    }
}
