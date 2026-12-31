<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Auth\Organization;
use App\Models\Plugin;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\PluginService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\InteractsWithFixturePlugins;
use Tests\TestCase;
use ZipArchive;

class PluginControllerTest extends TestCase
{
    use InteractsWithFixturePlugins;
    use RefreshDatabase;

    protected User $admin;

    protected User $member;

    protected Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        $this->organization = Organization::create([
            'name' => 'Test Organization',
            'email' => 'test@organization.com',
            'currency' => 'USD',
            'timezone' => 'UTC',
        ]);

        $this->admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
            'role' => 'admin',
        ]);

        $this->member = User::create([
            'name' => 'Member User',
            'email' => 'member@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
            'role' => 'member',
        ]);

        $this->createSystemRoles();
    }

    protected function createSystemRoles(): void
    {
        $adminRole = Role::firstOrCreate(
            ['slug' => 'system-administrator'],
            [
                'name' => 'Administrator',
                'is_system' => true,
                'permissions' => ['view_plugins', 'manage_plugins'],
            ]
        );

        $memberRole = Role::firstOrCreate(
            ['slug' => 'system-member'],
            [
                'name' => 'Member',
                'is_system' => true,
                'permissions' => [],
            ]
        );

        $this->admin->roles()->syncWithoutDetaching([$adminRole->id]);
        $this->member->roles()->syncWithoutDetaching([$memberRole->id]);
    }

    public function test_admin_can_view_plugins_list(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('plugins.index'));

        $response->assertStatus(200);
    }

    public function test_the_plugin_list_does_not_reveal_server_paths(): void
    {
        $this->makeFixturePlugin(['version' => '1.0.0']);
        Http::fake(['*' => Http::response(['data' => []])]);

        foreach (['plugins.index', 'plugins.marketplace'] as $page) {
            $plugins = $this->actingAs($this->admin)->get(route($page))->assertOk()
                ->viewData('page')['props']['plugins'];

            $this->assertNotEmpty($plugins);
            foreach ($plugins as $plugin) {
                $this->assertArrayNotHasKey('path', $plugin);
                $this->assertStringNotContainsString(base_path(), json_encode($plugin, JSON_UNESCAPED_SLASHES));
            }
        }
    }

    public function test_the_plugin_list_reads_the_plugin_records_once(): void
    {
        foreach (range(1, 3) as $i) {
            Plugin::create(['slug' => $this->makeFixturePlugin(['version' => "1.0.{$i}"]), 'is_active' => false]);
        }
        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            if (preg_match('/from ["`]?plugins["`]?/i', $query->sql) === 1) {
                $queries++;
            }
        });

        $plugins = app(PluginService::class)->getAllPlugins();

        $this->assertGreaterThanOrEqual(3, count($plugins));
        $this->assertSame(1, $queries);
    }

    public function test_member_cannot_view_plugins(): void
    {
        $response = $this->actingAs($this->member)
            ->get(route('plugins.index'));

        $response->assertStatus(403);
    }

    public function test_guest_cannot_view_plugins(): void
    {
        $response = $this->get(route('plugins.index'));

        $response->assertRedirect(route('login'));
    }

    // ==================== UPLOAD TESTS (P0-4) ====================

    /**
     * Track plugin directories created during a test so we can scrub them
     * after the case completes. RefreshDatabase doesn't touch the
     * filesystem.
     *
     * @var string[]
     */
    protected array $createdPluginDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->createdPluginDirs as $dir) {
            if (File::isDirectory($dir)) {
                File::deleteDirectory($dir);
            }
        }
        $this->createdPluginDirs = [];
        $this->tearDownFixturePlugins();

        parent::tearDown();
    }

    protected function makePluginZip(array $entries): UploadedFile
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'inv-plugin-').'.zip';
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE);
        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();

        return new UploadedFile($zipPath, 'plugin.zip', 'application/zip', null, true);
    }

    public function test_upload_route_rejects_when_uploads_disabled_by_default(): void
    {
        config(['plugins.upload_enabled' => false]);

        $file = $this->makePluginZip([
            'sample-plugin/plugin.json' => json_encode([
                'name' => 'Sample', 'version' => '1.0.0', 'main_file' => 'Plugin.php',
            ]),
            'sample-plugin/Plugin.php' => "<?php\n",
        ]);

        $response = $this->actingAs($this->admin)
            ->post(route('plugins.upload'), ['plugin' => $file]);

        $response->assertRedirect(route('plugins.index'));
        $response->assertSessionHas('error');
        $this->assertStringContainsString('disabled', session('error'));
        $this->assertFalse(File::isDirectory(base_path('plugins/sample-plugin')));
    }

    public function test_upload_with_feature_enabled_succeeds_for_valid_zip(): void
    {
        config(['plugins.upload_enabled' => true]);

        $this->createdPluginDirs[] = base_path('plugins/p4-happy-path');

        $file = $this->makePluginZip([
            'p4-happy-path/plugin.json' => json_encode([
                'name' => 'Happy', 'version' => '1.0.0', 'main_file' => 'Plugin.php',
            ]),
            'p4-happy-path/Plugin.php' => "<?php\n// noop\n",
        ]);

        $response = $this->actingAs($this->admin)
            ->post(route('plugins.upload'), ['plugin' => $file]);

        $response->assertRedirect(route('plugins.index'));
        $response->assertSessionHas('success');
        $this->assertTrue(File::isFile(base_path('plugins/p4-happy-path/plugin.json')));
    }

    public function test_an_upload_over_a_leftover_active_row_leaves_the_plugin_inactive(): void
    {
        config(['plugins.upload_enabled' => true]);
        $this->createdPluginDirs[] = base_path('plugins/p4-leftover');

        // The folder of an active plugin was removed by hand: its row stays.
        Plugin::create(['slug' => 'p4-leftover', 'is_active' => true, 'activated_at' => now()->subDay()]);

        $this->actingAs($this->admin)
            ->post(route('plugins.upload'), ['plugin' => $this->versionedPluginZip('p4-leftover', '1.0.0')])
            ->assertSessionHas('success');

        $row = Plugin::where('slug', 'p4-leftover')->sole();
        $this->assertFalse($row->is_active);
        $this->assertNull($row->activated_at);
        $this->assertNull($row->source);
        $this->assertCount(0, $this->securityEvents('plugin.activated'));
    }

    public function test_upload_rejects_zipslip_parent_directory_entry(): void
    {
        config(['plugins.upload_enabled' => true]);

        $file = $this->makePluginZip([
            'evil/plugin.json' => json_encode(['name' => 'Evil', 'version' => '1', 'main_file' => 'P.php']),
            'evil/../../../etc/passwd-poc' => 'pwned',
        ]);

        $response = $this->actingAs($this->admin)
            ->post(route('plugins.upload'), ['plugin' => $file]);

        $response->assertSessionHas('error');
        $this->assertStringContainsString('unsafe path entry', session('error'));
        $this->assertFalse(File::isDirectory(base_path('plugins/evil')));
        $this->assertFalse(File::exists(base_path('../etc/passwd-poc')));
    }

    public function test_upload_rejects_absolute_path_entry(): void
    {
        config(['plugins.upload_enabled' => true]);

        $file = $this->makePluginZip([
            'good/plugin.json' => json_encode(['name' => 'Good', 'version' => '1', 'main_file' => 'P.php']),
            '/absolute/leak.txt' => 'leak',
        ]);

        $response = $this->actingAs($this->admin)
            ->post(route('plugins.upload'), ['plugin' => $file]);

        $response->assertSessionHas('error');
        $this->assertStringContainsString('absolute path entry', session('error'));
        $this->assertFalse(File::isDirectory(base_path('plugins/good')));
    }

    public function test_upload_rejects_zip_exceeding_entry_count_limit(): void
    {
        config([
            'plugins.upload_enabled' => true,
            'plugins.max_entry_count' => 5,
        ]);

        $entries = [
            'too-big/plugin.json' => json_encode(['name' => 'TB', 'version' => '1', 'main_file' => 'P.php']),
        ];
        for ($i = 0; $i < 10; $i++) {
            $entries["too-big/extra-{$i}.txt"] = 'x';
        }
        $file = $this->makePluginZip($entries);

        $response = $this->actingAs($this->admin)
            ->post(route('plugins.upload'), ['plugin' => $file]);

        $response->assertSessionHas('error');
        $this->assertStringContainsString('entry count limit', session('error'));
        $this->assertFalse(File::isDirectory(base_path('plugins/too-big')));
    }

    /**
     * Configure required plugin signing with a fresh keypair.
     *
     * @return callable(UploadedFile): string Signs a ZIP's bytes -> base64 sig.
     */
    private function requirePluginSignatures(): callable
    {
        $keypair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($keypair);

        config([
            'plugins.upload_enabled' => true,
            'plugins.signature.required' => true,
            'plugins.signature.public_key' => base64_encode(sodium_crypto_sign_publickey($keypair)),
        ]);

        return fn (UploadedFile $file): string => base64_encode(
            sodium_crypto_sign_detached(file_get_contents($file->getRealPath()), $secret)
        );
    }

    public function test_upload_requires_signature_when_signing_enforced(): void
    {
        $this->requirePluginSignatures();

        $file = $this->makePluginZip([
            'p4-sig-missing/plugin.json' => json_encode(['name' => 'S', 'version' => '1', 'main_file' => 'P.php']),
            'p4-sig-missing/P.php' => "<?php\n",
        ]);

        $response = $this->actingAs($this->admin)
            ->post(route('plugins.upload'), ['plugin' => $file]);

        $response->assertSessionHas('error');
        $this->assertStringContainsString('signature is required', session('error'));
        $this->assertFalse(File::isDirectory(base_path('plugins/p4-sig-missing')));
    }

    public function test_upload_rejects_invalid_plugin_signature(): void
    {
        $this->requirePluginSignatures();

        $file = $this->makePluginZip([
            'p4-sig-bad/plugin.json' => json_encode(['name' => 'S', 'version' => '1', 'main_file' => 'P.php']),
            'p4-sig-bad/P.php' => "<?php\n",
        ]);

        // A syntactically valid but wrong signature (signed by a different key).
        $otherKeypair = sodium_crypto_sign_keypair();
        $wrongSig = base64_encode(sodium_crypto_sign_detached(
            file_get_contents($file->getRealPath()),
            sodium_crypto_sign_secretkey($otherKeypair)
        ));

        $response = $this->actingAs($this->admin)
            ->post(route('plugins.upload'), ['plugin' => $file, 'signature' => $wrongSig]);

        $response->assertSessionHas('error');
        $this->assertStringContainsString('failed signature verification', session('error'));
        $this->assertFalse(File::isDirectory(base_path('plugins/p4-sig-bad')));
    }

    public function test_upload_accepts_valid_plugin_signature(): void
    {
        $sign = $this->requirePluginSignatures();

        $this->createdPluginDirs[] = base_path('plugins/p4-sig-ok');

        $file = $this->makePluginZip([
            'p4-sig-ok/plugin.json' => json_encode(['name' => 'S', 'version' => '1', 'main_file' => 'P.php']),
            'p4-sig-ok/P.php' => "<?php\n// noop\n",
        ]);

        $response = $this->actingAs($this->admin)
            ->post(route('plugins.upload'), ['plugin' => $file, 'signature' => $sign($file)]);

        $response->assertRedirect(route('plugins.index'));
        $response->assertSessionHas('success');
        $this->assertTrue(File::isFile(base_path('plugins/p4-sig-ok/plugin.json')));
    }

    public function test_upload_fails_closed_when_required_but_no_public_key(): void
    {
        config([
            'plugins.upload_enabled' => true,
            'plugins.signature.required' => true,
            'plugins.signature.public_key' => '',
        ]);

        $file = $this->makePluginZip([
            'p4-no-key/plugin.json' => json_encode(['name' => 'S', 'version' => '1', 'main_file' => 'P.php']),
            'p4-no-key/P.php' => "<?php\n",
        ]);

        $response = $this->actingAs($this->admin)
            ->post(route('plugins.upload'), ['plugin' => $file, 'signature' => 'irrelevant']);

        $response->assertSessionHas('error');
        $this->assertStringContainsString('no public key is configured', session('error'));
        $this->assertFalse(File::isDirectory(base_path('plugins/p4-no-key')));
    }

    // ==================== DOWNGRADE PROTECTION ====================

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function versionedPluginZip(string $slug, string $version, array $manifest = []): UploadedFile
    {
        return $this->makePluginZip([
            "{$slug}/plugin.json" => json_encode(array_merge(['name' => 'Versioned', 'version' => $version, 'main_file' => 'P.php'], $manifest)),
            "{$slug}/P.php" => "<?php\n",
        ]);
    }

    /**
     * Every entry under /plugins, dot-directories (staging) included.
     *
     * @return array<int, string>
     */
    private function pluginsDirectoryListing(): array
    {
        $entries = scandir(base_path('plugins')) ?: [];
        sort($entries);

        return $entries;
    }

    public function test_signed_upload_older_than_a_deleted_version_is_refused(): void
    {
        $sign = $this->requirePluginSignatures();
        $this->createdPluginDirs[] = base_path('plugins/p4-downgrade');
        $service = app(PluginService::class);

        $current = $this->versionedPluginZip('p4-downgrade', '2.0.0');
        $service->uploadPlugin($current, $sign($current));
        $service->deletePlugin('p4-downgrade');
        $this->assertFalse(File::isDirectory(base_path('plugins/p4-downgrade')));

        $before = $this->pluginsDirectoryListing();
        $older = $this->versionedPluginZip('p4-downgrade', '1.0.0');

        $refused = null;
        try {
            $service->uploadPlugin($older, $sign($older));
        } catch (\RuntimeException $e) {
            $refused = $e;
        }

        $this->assertNotNull($refused, 'An older signed version was installed again.');
        $this->assertStringContainsString('older than version 2.0.0', $refused->getMessage());
        $this->assertSame($before, $this->pluginsDirectoryListing());
    }

    public function test_signed_upload_of_the_same_or_a_newer_version_after_deletion_is_accepted(): void
    {
        $sign = $this->requirePluginSignatures();
        $this->createdPluginDirs[] = base_path('plugins/p4-reinstall');
        $service = app(PluginService::class);

        $first = $this->versionedPluginZip('p4-reinstall', '2.0.0');
        $service->uploadPlugin($first, $sign($first));
        $service->deletePlugin('p4-reinstall');

        $same = $this->versionedPluginZip('p4-reinstall', '2.0.0');
        $service->uploadPlugin($same, $sign($same));
        $service->deletePlugin('p4-reinstall');

        $newer = $this->versionedPluginZip('p4-reinstall', '2.1.0');
        $service->uploadPlugin($newer, $sign($newer));

        $this->assertTrue(File::isFile(base_path('plugins/p4-reinstall/plugin.json')));
    }

    public function test_the_operator_can_allow_a_signed_downgrade(): void
    {
        $sign = $this->requirePluginSignatures();
        config(['plugins.allow_downgrade' => true]);
        $this->createdPluginDirs[] = base_path('plugins/p4-rollback');
        $service = app(PluginService::class);

        $current = $this->versionedPluginZip('p4-rollback', '2.0.0');
        $service->uploadPlugin($current, $sign($current));
        $service->deletePlugin('p4-rollback');

        $older = $this->versionedPluginZip('p4-rollback', '1.0.0');
        $service->uploadPlugin($older, $sign($older));

        $this->assertTrue(File::isFile(base_path('plugins/p4-rollback/plugin.json')));
    }

    public function test_a_hand_installed_version_counts_once_it_is_deleted(): void
    {
        $sign = $this->requirePluginSignatures();
        $slug = $this->makeFixturePlugin(['version' => '3.0.0']);
        $service = app(PluginService::class);

        $service->deletePlugin($slug);

        $older = $this->versionedPluginZip($slug, '2.9.9');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('older than version 3.0.0');

        $service->uploadPlugin($older, $sign($older));
    }

    public function test_signed_upload_whose_manifest_names_another_slug_is_refused(): void
    {
        $sign = $this->requirePluginSignatures();
        $this->createdPluginDirs[] = base_path('plugins/p4-renamed');

        $file = $this->versionedPluginZip('p4-renamed', '1.0.0', ['slug' => 'p4-original']);

        $response = $this->actingAs($this->admin)
            ->post(route('plugins.upload'), ['plugin' => $file, 'signature' => $sign($file)]);

        $response->assertSessionHas('error', fn (string $error) => str_contains($error, 'p4-original'));
        $this->assertFalse(File::isDirectory(base_path('plugins/p4-renamed')));
    }

    // ==================== AUDIT TRAIL ====================

    /**
     * @return Collection<int, ActivityLog>
     */
    private function securityEvents(string $action)
    {
        return ActivityLog::query()->withoutGlobalScopes()
            ->where('category', 'security')
            ->where('action', $action)
            ->get();
    }

    public function test_activating_a_plugin_records_who_activated_it(): void
    {
        $assetsExisted = File::isDirectory(public_path('plugin-assets/hello-world'));
        $version = json_decode((string) file_get_contents(base_path('plugins/hello-world/plugin.json')), true)['version'];

        try {
            $this->actingAs($this->admin)
                ->from(route('plugins.index'))
                ->post(route('plugins.activate', 'hello-world'))
                ->assertSessionHas('success');
        } finally {
            if (! $assetsExisted) {
                File::deleteDirectory(public_path('plugin-assets/hello-world'));
            }
        }

        $events = $this->securityEvents('plugin.activated');
        $this->assertCount(1, $events);

        $event = $events->first();
        $this->assertEquals($this->admin->id, $event->user_id);
        $this->assertEquals($this->organization->id, $event->organization_id);
        $this->assertSame(Plugin::class, $event->subject_type);
        $this->assertEquals(Plugin::where('slug', 'hello-world')->value('id'), $event->subject_id);
        $this->assertSame('hello-world', $event->properties['slug']);
        $this->assertSame($version, $event->properties['version']);
        $this->assertSame('local', $event->properties['source']);
    }

    public function test_deactivating_and_deleting_a_plugin_are_recorded(): void
    {
        $slug = $this->makeFixturePlugin(['version' => '4.5.6']);
        app(PluginService::class)->activatePlugin($slug);

        $this->actingAs($this->admin)
            ->from(route('plugins.index'))
            ->post(route('plugins.deactivate', $slug))
            ->assertSessionHas('success');

        $this->actingAs($this->admin)
            ->from(route('plugins.index'))
            ->delete(route('plugins.destroy', $slug))
            ->assertSessionHas('success');

        foreach (['plugin.deactivated', 'plugin.deleted'] as $action) {
            $events = $this->securityEvents($action);
            $this->assertCount(1, $events, $action);
            $this->assertEquals($this->admin->id, $events->first()->user_id);
            $this->assertSame($slug, $events->first()->properties['slug']);
            $this->assertSame('4.5.6', $events->first()->properties['version']);
        }
    }

    public function test_a_signed_upload_is_recorded_with_its_signature_status(): void
    {
        $sign = $this->requirePluginSignatures();
        $this->createdPluginDirs[] = base_path('plugins/p4-audited');
        $file = $this->versionedPluginZip('p4-audited', '1.4.0');

        $this->actingAs($this->admin)
            ->post(route('plugins.upload'), ['plugin' => $file, 'signature' => $sign($file)])
            ->assertSessionHas('success');

        $events = $this->securityEvents('plugin.uploaded');
        $this->assertCount(1, $events);
        $this->assertEquals($this->admin->id, $events->first()->user_id);
        $this->assertEqualsCanonicalizing([
            'slug' => 'p4-audited',
            'version' => '1.4.0',
            'source' => 'upload',
            'signature' => 'verified',
        ], array_intersect_key($events->first()->properties, array_flip(['slug', 'version', 'source', 'signature'])));
    }

    public function test_an_unsigned_upload_is_recorded_as_not_signature_checked(): void
    {
        config(['plugins.upload_enabled' => true]);
        $this->createdPluginDirs[] = base_path('plugins/p4-unsigned');
        $file = $this->versionedPluginZip('p4-unsigned', '0.9.0');

        $this->actingAs($this->admin)
            ->post(route('plugins.upload'), ['plugin' => $file])
            ->assertSessionHas('success');

        $event = $this->securityEvents('plugin.uploaded')->sole();
        $this->assertSame('not_required', $event->properties['signature']);
    }

    public function test_a_refused_upload_or_failed_activation_records_nothing(): void
    {
        config(['plugins.upload_enabled' => false]);
        $file = $this->versionedPluginZip('p4-refused', '1.0.0');
        $this->actingAs($this->admin)->post(route('plugins.upload'), ['plugin' => $file]);

        $slug = $this->makeFixturePlugin(files: [
            'hooks/activate.php' => "<?php\nthrow new \\RuntimeException('nope');\n",
        ]);
        $this->actingAs($this->admin)->from(route('plugins.index'))->post(route('plugins.activate', $slug));

        $this->assertCount(0, $this->securityEvents('plugin.uploaded'));
        $this->assertCount(0, $this->securityEvents('plugin.activated'));
    }

    // ==================== LIFECYCLE FEEDBACK ====================

    public function test_failed_activation_flashes_the_reason_and_leaves_the_plugin_inactive(): void
    {
        $slug = $this->makeFixturePlugin(['name' => 'Broken'], [
            'hooks/activate.php' => "<?php\nthrow new \\RuntimeException('database unreachable');\n",
        ]);

        $this->actingAs($this->admin)
            ->from(route('plugins.index'))
            ->post(route('plugins.activate', $slug))
            ->assertRedirect(route('plugins.index'))
            ->assertSessionHas('error', 'Broken could not be activated: database unreachable');

        $this->assertFalse((bool) Plugin::where('slug', $slug)->value('is_active'));
    }

    public function test_failed_deactivate_hook_flashes_a_warning(): void
    {
        $slug = $this->makeFixturePlugin(files: [
            'hooks/deactivate.php' => "<?php\nthrow new \\RuntimeException('cache locked');\n",
        ]);
        app(PluginService::class)->activatePlugin($slug);

        $this->actingAs($this->admin)
            ->from(route('plugins.index'))
            ->post(route('plugins.deactivate', $slug))
            ->assertSessionHas('warning', fn (string $warning) => str_contains($warning, 'cache locked'))
            ->assertSessionMissing('error');

        $this->assertFalse((bool) Plugin::where('slug', $slug)->value('is_active'));
    }
}
