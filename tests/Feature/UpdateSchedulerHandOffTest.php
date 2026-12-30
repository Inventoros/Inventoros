<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\Update\UpdateState;
use App\Support\SchedulerHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Updates started on the Updates page are handed to the scheduler, which
 * runs them in CLI PHP with no web time limit, when it is running with the
 * same PHP version as the web server.
 */
final class UpdateSchedulerHandOffTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        $organization = Organization::create(['name' => 'Test Organization', 'email' => 'test@organization.com', 'currency' => 'USD', 'timezone' => 'UTC']);
        $this->admin = User::create(['name' => 'Admin', 'email' => 'admin@test.com', 'password' => bcrypt('password'), 'organization_id' => $organization->id, 'role' => 'admin']);
        $role = Role::firstOrCreate(['slug' => 'system-administrator'], ['name' => 'Administrator', 'is_system' => true, 'permissions' => ['manage_organization']]);
        $this->admin->roles()->syncWithoutDetaching([$role->id]);

        $this->root = storage_path('framework/testing/update_handoff_'.uniqid());
        File::ensureDirectoryExists($this->root.'/temp');
        $this->app->instance(UpdateState::class, $this->state());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    private function state(): UpdateState
    {
        return new UpdateState($this->root.'/update-state.json', $this->root.'/temp/update.lock');
    }

    public function test_the_updates_page_shows_the_php_version_the_scheduler_runs(): void
    {
        $this->actingAs($this->admin)->get(route('admin.update.index'))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('schedulerPhpVersion', null)
                ->where('webPhpVersion', PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'.'.PHP_RELEASE_VERSION));

        app(SchedulerHealth::class)->beat();

        $this->assertSame(PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'.'.PHP_RELEASE_VERSION, app(SchedulerHealth::class)->schedulerPhpVersion());
        $this->get(route('admin.update.index'))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('schedulerPhpVersion', PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'.'.PHP_RELEASE_VERSION));

        // A cron PHP that differs from the web one.
        Cache::forever(SchedulerHealth::PHP_VERSION_KEY, '8.2.30');
        $this->get(route('admin.update.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('schedulerPhpVersion', '8.2.30'));
    }
}
