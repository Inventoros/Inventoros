<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Plugin;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\PluginService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\InteractsWithFixturePlugins;
use Tests\TestCase;

/**
 * Plugins are installed, updated, activated and removed for the whole
 * installation (files in /plugins, one `plugins` table), but manage_plugins
 * is a per-organization permission. On a multi-organization install that let
 * any organization's admin run code for every tenant. Only the plugin
 * administrator organization (INVENTOROS_PLUGIN_ADMIN_ORG, or the first
 * organization) may change plugins.
 */
final class PluginInstanceAdministrationTest extends TestCase
{
    use InteractsWithFixturePlugins;
    use RefreshDatabase;

    private Organization $home;

    private Organization $tenant;

    private User $homeAdmin;

    private User $tenantAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');
        Http::preventStrayRequests();

        $this->home = Organization::create(['name' => 'Home', 'email' => 'home@example.com', 'currency' => 'USD', 'timezone' => 'UTC']);
        $this->tenant = Organization::create(['name' => 'Tenant', 'email' => 'tenant@example.com', 'currency' => 'USD', 'timezone' => 'UTC']);

        $this->homeAdmin = User::create([
            'name' => 'Home Admin', 'email' => 'admin@home.test', 'password' => bcrypt('password'),
            'organization_id' => $this->home->id, 'role' => 'admin',
        ]);
        $this->tenantAdmin = User::create([
            'name' => 'Tenant Admin', 'email' => 'admin@tenant.test', 'password' => bcrypt('password'),
            'organization_id' => $this->tenant->id, 'role' => 'admin',
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownFixturePlugins();
        parent::tearDown();
    }

    public function test_another_organizations_admin_cannot_change_plugins(): void
    {
        config(['plugins.upload_enabled' => true]);
        $inactive = $this->makeFixturePlugin();
        $active = $this->makeFixturePlugin();
        app(PluginService::class)->activatePlugin($active);

        $this->actingAs($this->tenantAdmin);

        $this->post(route('plugins.activate', $inactive))->assertForbidden();
        $this->post(route('plugins.deactivate', $active))->assertForbidden();
        $this->delete(route('plugins.destroy', $inactive))->assertForbidden();
        $this->post(route('plugins.upload'), ['plugin' => UploadedFile::fake()->create('evil.zip', 1, 'application/zip')])->assertForbidden();
        $this->post(route('plugins.marketplace.install', 'some-plugin'))->assertForbidden();
        $this->post(route('plugins.marketplace.update', $active))->assertForbidden();

        $this->assertFalse((bool) Plugin::where('slug', $inactive)->value('is_active'));
        $this->assertTrue((bool) Plugin::where('slug', $active)->value('is_active'));
        $this->assertFileExists(base_path("plugins/{$inactive}/plugin.json"));
        Http::assertNothingSent();
    }

    public function test_the_first_organization_administers_plugins_by_default(): void
    {
        $slug = $this->makeFixturePlugin();

        $this->actingAs($this->homeAdmin)
            ->post(route('plugins.activate', $slug))
            ->assertSessionHasNoErrors();

        $this->assertTrue((bool) Plugin::where('slug', $slug)->value('is_active'));
    }

    public function test_the_configured_organization_administers_plugins(): void
    {
        config(['plugins.admin_organization_id' => $this->tenant->id]);
        $slug = $this->makeFixturePlugin();

        $this->actingAs($this->homeAdmin)->post(route('plugins.activate', $slug))->assertForbidden();
        $this->assertFalse((bool) Plugin::where('slug', $slug)->value('is_active'));

        $this->actingAs($this->tenantAdmin)->post(route('plugins.activate', $slug));
        $this->assertTrue((bool) Plugin::where('slug', $slug)->value('is_active'));
    }

    public function test_the_plugins_page_says_whether_this_organization_administers_plugins(): void
    {
        $this->actingAs($this->homeAdmin)->get(route('plugins.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('canAdministerPlugins', true));

        $this->actingAs($this->tenantAdmin)->get(route('plugins.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('canAdministerPlugins', false));
    }

    /**
     * A member of the plugin administrator organization who was given
     * manage_plugins through a custom role but is not an administrator.
     */
    private function pluginManager(): User
    {
        $role = Role::create([
            'name' => 'Plugin Manager', 'slug' => 'plugin-manager', 'organization_id' => $this->home->id,
            'is_system' => false, 'permissions' => ['view_plugins', 'manage_plugins'],
        ]);
        $manager = User::create([
            'name' => 'Plugin Manager', 'email' => 'plugins@home.test', 'password' => bcrypt('password'),
            'organization_id' => $this->home->id, 'role' => 'member',
        ]);
        $manager->roles()->attach($role->id);

        return $manager;
    }

    public function test_adding_or_activating_plugin_code_needs_an_administrator(): void
    {
        config(['plugins.upload_enabled' => true]);
        $inactive = $this->makeFixturePlugin();
        $installed = $this->makeFixturePlugin();

        $this->actingAs($this->pluginManager());

        $this->post(route('plugins.upload'), ['plugin' => UploadedFile::fake()->create('code.zip', 1, 'application/zip')])->assertForbidden();
        $this->post(route('plugins.activate', $inactive))->assertForbidden();
        $this->post(route('plugins.marketplace.install', 'some-plugin'))->assertForbidden();
        $this->post(route('plugins.marketplace.update', $installed))->assertForbidden();

        $this->assertFalse((bool) Plugin::where('slug', $inactive)->value('is_active'));
        Http::assertNothingSent();
    }

    public function test_a_non_administrator_plugin_manager_can_still_deactivate_and_delete(): void
    {
        $active = $this->makeFixturePlugin();
        $inactive = $this->makeFixturePlugin();
        app(PluginService::class)->activatePlugin($active);

        $this->actingAs($this->pluginManager());

        $this->post(route('plugins.deactivate', $active))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->delete(route('plugins.destroy', $inactive))->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertFalse((bool) Plugin::where('slug', $active)->value('is_active'));
        $this->assertFileDoesNotExist(base_path("plugins/{$inactive}/plugin.json"));
    }

    public function test_the_plugins_page_says_whether_the_user_may_add_plugin_code(): void
    {
        $this->actingAs($this->homeAdmin)->get(route('plugins.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('canInstallPlugins', true));

        $this->actingAs($this->pluginManager())->get(route('plugins.marketplace'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('canAdministerPlugins', true)->where('canInstallPlugins', false));

        $this->actingAs($this->tenantAdmin)->get(route('plugins.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('canInstallPlugins', false));
    }
}
