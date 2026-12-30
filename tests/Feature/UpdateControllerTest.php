<?php

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\Update\DatabaseBackupFailedException;
use App\Services\Update\UpdateState;
use App\Services\UpdateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UpdateControllerTest extends TestCase
{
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
                'permissions' => ['manage_organization'],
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

    public function test_admin_can_view_update_page(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('admin.update.index'));

        $response->assertStatus(200);
    }

    public function test_admin_can_check_for_updates(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('admin.update.check'));

        $response->assertStatus(200);
    }

    private function fakeLatestRelease(int $status = 200): void
    {
        config(['app.github_repo' => 'Inventoros/Inventoros']);

        Http::fake([
            'api.github.com/repos/Inventoros/Inventoros/releases/latest' => $status === 200
                ? Http::response(['tag_name' => 'v99.0.0', 'name' => 'v99.0.0', 'body' => 'notes', 'assets' => []])
                : Http::response('', $status),
        ]);
    }

    private function releaseLookups(): int
    {
        return count(Http::recorded(fn ($request) => str_contains($request->url(), '/releases/latest')));
    }

    public function test_the_updates_page_looks_the_release_up_once_and_then_uses_the_cached_answer(): void
    {
        $this->fakeLatestRelease();

        $this->actingAs($this->admin)->get(route('admin.update.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('updateAvailable', true)->where('latestRelease.version', 'v99.0.0'));
        $this->assertSame(1, $this->releaseLookups());

        $this->get(route('admin.update.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('updateAvailable', true));
        $this->assertSame(1, $this->releaseLookups());

        // The Check button asks GitHub again.
        $this->getJson(route('admin.update.check'))->assertOk()->assertJson(['updateAvailable' => true]);
        $this->assertSame(2, $this->releaseLookups());
    }

    public function test_a_failed_release_lookup_is_retried_after_five_minutes(): void
    {
        $this->fakeLatestRelease(500);

        $this->actingAs($this->admin)->get(route('admin.update.index'))->assertOk();
        $this->get(route('admin.update.index'))->assertOk();
        $this->assertSame(1, $this->releaseLookups());

        $this->travel(6)->minutes();
        $this->get(route('admin.update.index'))->assertOk();
        $this->assertSame(2, $this->releaseLookups());
    }

    public function test_release_lookups_give_up_after_ten_seconds(): void
    {
        $this->assertLessThanOrEqual(10, config('limits.timeouts.github_api'));
    }

    public function test_member_cannot_view_update_page(): void
    {
        $response = $this->actingAs($this->member)
            ->get(route('admin.update.index'));

        $response->assertStatus(403);
    }

    public function test_guest_cannot_view_update_page(): void
    {
        $response = $this->get(route('admin.update.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_non_admin_with_manage_permission_cannot_check_for_updates(): void
    {
        // A non-admin (role=member → is_admin false) who nonetheless holds
        // manage_organization, so they pass the route middleware and reach the
        // controller guard. They must still be rejected by the is_admin check.
        $manager = User::create([
            'name' => 'Org Manager',
            'email' => 'manager@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
            'role' => 'member',
        ]);
        $adminRole = Role::where('slug', 'system-administrator')->first();
        $manager->roles()->syncWithoutDetaching([$adminRole->id]);

        // sanity: they DO have the permission (so a 403 proves the guard, not the middleware)
        $this->assertTrue($manager->fresh()->hasPermission('manage_organization'));

        $response = $this->actingAs($manager)->get(route('admin.update.check'));

        $response->assertStatus(403);
    }

    public function test_restore_rejects_non_zip_backup_name(): void
    {
        $response = $this->actingAs($this->admin)
            ->postJson(route('admin.update.restore'), ['backup_file' => 'backup_x.php']);

        $response->assertStatus(422);
    }

    public function test_restore_rejects_backup_not_in_listing(): void
    {
        $response = $this->actingAs($this->admin)
            ->postJson(route('admin.update.restore'), ['backup_file' => 'backup_phantom.zip']);

        $response->assertStatus(404);
    }

    public function test_delete_backup_rejects_non_zip_backup_name(): void
    {
        $response = $this->actingAs($this->admin)
            ->deleteJson(route('admin.update.backup.delete'), ['backup_file' => 'evil.php']);

        $response->assertStatus(422);
    }

    public function test_backup_response_reports_the_database_backup_method(): void
    {
        $this->mock(UpdateService::class, function ($mock) {
            $mock->shouldReceive('createBackup')->once()->andReturn('/backups/backup_x.zip');
            $mock->shouldReceive('lastDatabaseBackupMethod')->andReturn('pg_dump');
        });

        $response = $this->actingAs($this->admin)->postJson(route('admin.update.backup'));

        $response->assertOk()
            ->assertJson(['success' => true, 'databaseMethod' => 'pg_dump']);
        $this->assertStringContainsString('pg_dump', $response->json('message'));
    }

    public function test_a_web_backup_keeps_running_past_the_request_limit_and_a_closed_browser(): void
    {
        ignore_user_abort(false);
        set_time_limit(30);
        $this->mock(UpdateService::class, function ($mock) {
            $mock->shouldReceive('createBackup')->once()->andReturnUsing(function () {
                // A browser that gives up, or PHP's request limit, must not
                // stop the backup between the dump and the archive.
                $this->assertSame(1, ignore_user_abort());
                $this->assertSame((string) config('limits.timeouts.update_operation'), ini_get('max_execution_time'));

                return '/backups/backup_x.zip';
            });
            $mock->shouldReceive('lastDatabaseBackupMethod')->andReturn('pg_dump');
        });

        try {
            $this->actingAs($this->admin)->postJson(route('admin.update.backup'))->assertOk();
        } finally {
            ignore_user_abort(false);
            set_time_limit(0);
        }
    }

    public function test_backup_response_surfaces_a_database_backup_failure(): void
    {
        $this->mock(UpdateService::class, function ($mock) {
            $mock->shouldReceive('createBackup')->once()->andThrow(
                new DatabaseBackupFailedException('Could not back up the database with any available method')
            );
        });

        $response = $this->actingAs($this->admin)->postJson(route('admin.update.backup'));

        $response->assertStatus(500)->assertJson(['success' => false]);
        $this->assertStringContainsString('Could not back up the database', $response->json('message'));
    }

    public function test_another_tenants_admin_cannot_access_any_installation_update_or_backup_route(): void
    {
        $tenant = Organization::create(['name' => 'Other tenant', 'currency' => 'USD', 'timezone' => 'UTC']);
        $admin = User::create([
            'name' => 'Tenant admin', 'email' => 'tenant-admin@test.com', 'password' => bcrypt('password'),
            'organization_id' => $tenant->id, 'role' => 'admin',
        ]);
        $this->mock(UpdateService::class, function ($mock) {
            foreach (['getCurrentVersion', 'getLatestRelease', 'isUpdateAvailable', 'listBackups', 'update', 'createBackup', 'restoreFromBackup', 'recover', 'interruptedOperation', 'discardInterrupted', 'isRecordedBackup', 'requestUpdate', 'withdrawRequest'] as $method) {
                $mock->shouldNotReceive($method);
            }
        });
        $this->actingAs($admin);

        foreach (['index', 'check', 'status', 'backups.list'] as $route) {
            $this->get(route('admin.update.'.$route))->assertForbidden();
        }
        foreach (['prepare', 'perform', 'withdraw', 'backup', 'restore', 'recover', 'discard'] as $route) {
            $this->postJson(route('admin.update.'.$route), ['backup_file' => 'backup_known.zip'])->assertForbidden();
        }
        $this->deleteJson(route('admin.update.backup.delete'), ['backup_file' => 'backup_known.zip'])->assertForbidden();

        $this->get(route('settings.index'))->assertInertia(fn ($page) => $page
            ->where('auth.canManageUpdates', false));
    }

    public function test_the_configured_installation_administrator_can_manage_updates(): void
    {
        $tenant = Organization::create(['name' => 'Configured owner', 'currency' => 'USD', 'timezone' => 'UTC']);
        $admin = User::create([
            'name' => 'Owner admin', 'email' => 'owner-admin@test.com', 'password' => bcrypt('password'),
            'organization_id' => $tenant->id, 'role' => 'admin',
        ]);
        config(['plugins.admin_organization_id' => $tenant->id]);
        $this->mock(UpdateService::class, function ($mock) {
            $mock->shouldReceive('listBackups')->once()->andReturn([]);
            $mock->shouldReceive('update')->once()->andReturn(['success' => true]);
        });

        $this->actingAs($this->admin)->get(route('admin.update.backups.list'))->assertForbidden();
        $this->actingAs($admin)->get(route('admin.update.backups.list'))->assertOk();
        $this->postJson(route('admin.update.perform'))->assertOk()->assertJson(['success' => true]);
        $this->get(route('settings.index'))->assertInertia(fn ($page) => $page
            ->where('auth.canManageUpdates', true));
    }

    public function test_an_update_keeps_running_when_the_browser_disconnects(): void
    {
        $previous = ignore_user_abort(false);
        $this->mock(UpdateService::class, function ($mock) {
            $mock->shouldReceive('update')->once()->andReturnUsing(function () {
                $this->assertSame(1, ignore_user_abort());

                return ['success' => true];
            });
        });

        try {
            $this->actingAs($this->admin)->postJson(route('admin.update.perform'))->assertOk();
        } finally {
            ignore_user_abort((bool) $previous);
        }
    }

    public function test_a_restore_keeps_running_when_the_browser_disconnects(): void
    {
        $previous = ignore_user_abort(false);
        $backup = storage_path('app/backups/backup_abort_test.zip');
        $created = ! is_file($backup);
        if ($created) {
            @mkdir(dirname($backup), 0755, true);
            file_put_contents($backup, 'zip');
        }
        $this->mock(UpdateService::class, function ($mock) {
            $mock->shouldReceive('listBackups')->andReturn([['filename' => 'backup_abort_test.zip']]);
            $mock->shouldReceive('restoreFromBackup')->once()->andReturnUsing(function () {
                $this->assertSame(1, ignore_user_abort());

                return ['success' => true, 'message' => 'ok'];
            });
        });

        try {
            $this->actingAs($this->admin)
                ->postJson(route('admin.update.restore'), ['backup_file' => 'backup_abort_test.zip'])
                ->assertOk();
        } finally {
            ignore_user_abort((bool) $previous);
            if ($created) {
                @unlink($backup);
            }
        }
    }

    public function test_the_page_gets_the_maintenance_bypass_link_before_the_update_starts(): void
    {
        $secret = null;
        $this->mock(UpdateService::class, function ($mock) use (&$secret) {
            $mock->shouldReceive('update')->once()->andReturnUsing(function ($url, $progress, $bypassSecret) use (&$secret) {
                $secret = $bypassSecret;

                return ['success' => true];
            });
        });

        $prepared = $this->actingAs($this->admin)->postJson(route('admin.update.prepare'))->assertOk();
        $url = $prepared->json('bypass_url');
        $this->assertMatchesRegularExpression('#^'.preg_quote(url('/'), '#').'/[a-f0-9]{32}$#', $url);

        $this->postJson(route('admin.update.perform'))->assertOk();

        // The update enters maintenance mode with the secret the admin was shown.
        $this->assertSame($url, url('/'.$secret));
    }

    public function test_while_the_site_is_down_the_page_gets_the_link_that_already_works(): void
    {
        // The admin came back through the bypass link of an update that was
        // cut off; a recovery does not run down again, so a new secret would
        // be a link that does not work.
        $this->mock(UpdateService::class, function ($mock) {
            $mock->shouldReceive('recover')->once()->with('existing-secret-123')->andReturn(['success' => true, 'recovered' => true, 'message' => 'Recovered']);
        });
        app()->maintenanceMode()->activate(['secret' => 'existing-secret-123', 'retry' => null, 'status' => 503, 'template' => null, 'redirect' => null, 'refresh' => null, 'except' => []]);

        try {
            $this->actingAs($this->admin)->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance::class);
            $this->postJson(route('admin.update.prepare'))
                ->assertOk()
                ->assertJson(['bypass_url' => url('/existing-secret-123')]);
            $this->postJson(route('admin.update.recover'))->assertOk();
        } finally {
            app()->maintenanceMode()->deactivate();
        }
    }

    public function test_a_restore_enters_maintenance_with_the_secret_the_admin_was_shown(): void
    {
        $backup = storage_path('app/backups/backup_bypass_test.zip');
        $created = ! is_file($backup);
        if ($created) {
            @mkdir(dirname($backup), 0755, true);
            file_put_contents($backup, 'zip');
        }
        $secret = null;
        $this->mock(UpdateService::class, function ($mock) use (&$secret) {
            $mock->shouldReceive('listBackups')->andReturn([['filename' => 'backup_bypass_test.zip']]);
            $mock->shouldReceive('restoreFromBackup')->once()->andReturnUsing(function ($path, $bypassSecret) use (&$secret) {
                $secret = $bypassSecret;

                return ['success' => true, 'message' => 'ok'];
            });
        });

        try {
            $url = $this->actingAs($this->admin)->postJson(route('admin.update.prepare'))->assertOk()->json('bypass_url');
            $this->postJson(route('admin.update.restore'), ['backup_file' => 'backup_bypass_test.zip'])->assertOk();
        } finally {
            if ($created) {
                @unlink($backup);
            }
        }

        $this->assertSame($url, url('/'.$secret));
    }

    public function test_the_page_warns_about_an_interrupted_update(): void
    {
        $interrupted = [
            'operation' => 'update', 'phase' => 'migrate', 'from_version' => '3.1.0', 'to_version' => '3.1.1',
            'started_at' => '2026-12-25T10:00:00+00:00', 'backup_file' => 'backup_1.zip',
        ];
        $this->mock(UpdateService::class, function ($mock) use ($interrupted) {
            $mock->shouldReceive('getCurrentVersion')->andReturn('3.1.0');
            $mock->shouldReceive('getLatestRelease')->andReturn(null);
            $mock->shouldReceive('isUpdateAvailable')->andReturn(false);
            $mock->shouldReceive('listBackups')->andReturn([]);
            $mock->shouldReceive('interruptedOperation')->andReturn($interrupted);
            $mock->shouldReceive('waitingRequest')->andReturn(null);
        });

        $this->actingAs($this->admin)->get(route('admin.update.index'))
            ->assertInertia(fn ($page) => $page->where('interruptedUpdate', $interrupted));
    }

    public function test_the_page_has_no_warning_without_an_interrupted_update(): void
    {
        $root = storage_path('framework/testing/update_page_'.uniqid());
        $this->app->instance(UpdateState::class, new UpdateState($root.'/update-state.json', $root.'/update.lock'));

        try {
            $this->actingAs($this->admin)->get(route('admin.update.index'))
                ->assertInertia(fn ($page) => $page->where('interruptedUpdate', null));
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_recover_runs_the_recovery_with_the_bypass_secret_the_admin_was_shown(): void
    {
        $previous = ignore_user_abort(false);
        $secret = null;
        $this->mock(UpdateService::class, function ($mock) use (&$secret) {
            $mock->shouldReceive('recover')->once()->andReturnUsing(function ($bypassSecret) use (&$secret) {
                $this->assertSame(1, ignore_user_abort());
                $secret = $bypassSecret;

                return ['success' => true, 'recovered' => true, 'message' => 'Recovered'];
            });
        });

        try {
            $url = $this->actingAs($this->admin)->postJson(route('admin.update.prepare'))->json('bypass_url');
            $this->postJson(route('admin.update.recover'))
                ->assertOk()
                ->assertJson(['success' => true, 'recovered' => true]);
        } finally {
            ignore_user_abort((bool) $previous);
        }

        $this->assertSame($url, url('/'.$secret));
    }

    public function test_discard_clears_the_record_through_the_service(): void
    {
        $this->mock(UpdateService::class, fn ($mock) => $mock->shouldReceive('discardInterrupted')->once()->andReturn(['success' => true, 'message' => 'Discarded']));

        $this->actingAs($this->admin)->postJson(route('admin.update.discard'))
            ->assertOk()
            ->assertJson(['success' => true]);
    }

    public function test_a_member_cannot_discard(): void
    {
        $this->mock(UpdateService::class, fn ($mock) => $mock->shouldNotReceive('discardInterrupted'));

        $this->actingAs($this->member)->postJson(route('admin.update.discard'))->assertForbidden();
    }

    public function test_the_backup_a_recovery_needs_is_only_deleted_when_confirmed(): void
    {
        $backup = storage_path('app/backups/backup_recorded_test.zip');
        @mkdir(dirname($backup), 0755, true);
        file_put_contents($backup, 'zip');
        $this->mock(UpdateService::class, function ($mock) use ($backup) {
            $mock->shouldReceive('listBackups')->andReturn([['filename' => 'backup_recorded_test.zip']]);
            $mock->shouldReceive('isRecordedBackup')->with($backup)->andReturn(true);
        });

        try {
            $this->actingAs($this->admin)
                ->deleteJson(route('admin.update.backup.delete'), ['backup_file' => 'backup_recorded_test.zip'])
                ->assertStatus(409)
                ->assertJson(['success' => false, 'error' => 'backup_needed_for_recovery']);
            $this->assertFileExists($backup);

            $this->deleteJson(route('admin.update.backup.delete'), ['backup_file' => 'backup_recorded_test.zip', 'force' => true])
                ->assertOk();
            $this->assertFileDoesNotExist($backup);
        } finally {
            @unlink($backup);
        }
    }

    public function test_a_member_cannot_recover(): void
    {
        $this->mock(UpdateService::class, fn ($mock) => $mock->shouldNotReceive('recover'));

        $this->actingAs($this->member)->postJson(route('admin.update.recover'))->assertForbidden();
    }

    public function test_a_non_admin_with_manage_organization_cannot_list_installation_backups(): void
    {
        $this->member->roles()->attach(Role::where('slug', 'system-administrator')->firstOrFail());
        $this->mock(UpdateService::class, fn ($mock) => $mock->shouldNotReceive('listBackups'));

        $this->actingAs($this->member)->get(route('admin.update.backups.list'))->assertForbidden();
    }
}
