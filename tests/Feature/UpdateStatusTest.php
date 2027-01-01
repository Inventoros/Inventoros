<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\Update\UpdateState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * GET admin/update/status: what the Updates page polls while an update,
 * restore or recovery runs, so a request cut off by a proxy does not read as
 * a failure.
 */
final class UpdateStatusTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        $organization = Organization::create(['name' => 'Test Organization', 'email' => 'test@organization.com', 'currency' => 'USD', 'timezone' => 'UTC']);
        $this->admin = User::create(['name' => 'Admin', 'email' => 'admin@test.com', 'password' => bcrypt('password'), 'organization_id' => $organization->id, 'role' => 'admin']);
        $this->member = User::create(['name' => 'Member', 'email' => 'member@test.com', 'password' => bcrypt('password'), 'organization_id' => $organization->id, 'role' => 'member']);

        $adminRole = Role::firstOrCreate(['slug' => 'system-administrator'], ['name' => 'Administrator', 'is_system' => true, 'permissions' => ['manage_organization']]);
        $memberRole = Role::firstOrCreate(['slug' => 'system-member'], ['name' => 'Member', 'is_system' => true, 'permissions' => []]);
        $this->admin->roles()->syncWithoutDetaching([$adminRole->id]);
        $this->member->roles()->syncWithoutDetaching([$memberRole->id]);

        $this->root = storage_path('framework/testing/update_status_'.uniqid());
        File::ensureDirectoryExists($this->root);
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

    public function test_a_running_update_shows_its_phase_while_another_process_holds_the_run_lock(): void
    {
        $backup = storage_path('app/backups/backup_pre-update_1.zip');
        $writer = $this->state();
        $writer->begin('update', 'maintenance', null, '3.2.7', '3.3.0');
        $writer->advance('install', ['backup_path' => $backup]);
        $writer->startProgress();
        $writer->appendProgress('Creating backup...');
        $writer->appendProgress('Replacing application files...');

        // The update's own process.
        $runner = $this->state();
        $this->assertTrue($runner->acquireRunLock());

        try {
            $response = $this->actingAs($this->admin)->getJson(route('admin.update.status'))->assertOk();
        } finally {
            $runner->releaseRunLock();
        }

        $response->assertJson([
            'running' => true,
            'interrupted' => false,
            'record' => ['operation' => 'update', 'phase' => 'install', 'backup_path' => 'backup_pre-update_1.zip'],
            'last_result' => null,
        ]);
        $this->assertSame(['Creating backup...', 'Replacing application files...'], array_column($response->json('progress'), 'message'));
        $this->assertSame(trim((string) file_get_contents(base_path('VERSION'))), $response->json('current_version'));
        $this->assertStringNotContainsString(str_replace('\\', '/', storage_path()), str_replace(['\\\\', '\\/', '\\'], '/', $response->getContent()));
    }

    public function test_a_run_whose_process_is_gone_reads_as_interrupted(): void
    {
        // The record of a started update, and no process holding the run lock.
        $this->state()->begin('update', 'install', null, '3.2.7', '3.3.0');

        $this->actingAs($this->admin)->getJson(route('admin.update.status'))->assertOk()
            ->assertJson(['running' => false, 'interrupted' => true, 'record' => ['phase' => 'install']]);
    }

    public function test_an_update_waiting_for_the_scheduler_is_not_interrupted(): void
    {
        $this->state()->request('3.2.7', $this->admin->id);

        $this->actingAs($this->admin)->getJson(route('admin.update.status'))->assertOk()
            ->assertJson(['running' => false, 'interrupted' => false]);
    }

    public function test_nothing_running_and_the_last_result_once_a_run_finished(): void
    {
        $this->state()->recordResult('update', ['success' => false, 'message' => 'Update failed: could not open '.storage_path('app/temp/update_1.zip'), 'error' => 'x'], '2026-12-30T10:00:00+00:00', '3.2.7', '3.3.0');

        $response = $this->actingAs($this->admin)->getJson(route('admin.update.status'))->assertOk()
            ->assertJson([
                'running' => false,
                'interrupted' => false,
                'record' => null,
                'last_result' => [
                    'operation' => 'update', 'success' => false, 'from_version' => '3.2.7', 'to_version' => '3.3.0',
                    'started_at' => '2026-12-30T10:00:00+00:00',
                ],
            ]);

        $this->assertSame('Update failed: could not open storage/app/temp/update_1.zip', $response->json('last_result.message'));
        $this->assertNotNull($response->json('last_result.finished_at'));
    }

    public function test_the_status_never_shows_the_bypass_secret_or_a_server_path(): void
    {
        $this->actingAs($this->admin);
        $secret = basename((string) $this->postJson(route('admin.update.prepare'))->json('bypass_url'));
        $state = $this->state();
        $state->begin('restore', 'restore', storage_path('app/backups/backup_2.zip'), '3.2.7', null);
        $state->startProgress();
        $state->appendProgress('Restore failed: '.storage_path('app/backups/backup_2.zip').' could not be read');
        $state->recordResult('restore', ['success' => false, 'message' => 'Restore '.base_path('storage/app/backups/backup_2.zip').' by hand.'], now()->toIso8601String(), '3.2.7', null);

        $body = $this->getJson(route('admin.update.status'))->assertOk()->getContent();
        $plain = str_replace(['\\\\', '\\/', '\\'], '/', $body);

        $this->assertSame(32, strlen($secret));
        $this->assertStringNotContainsString($secret, $body);
        $this->assertStringNotContainsString(str_replace('\\', '/', storage_path()), $plain);
        $this->assertStringNotContainsString(str_replace('\\', '/', base_path()), $plain);
    }

    public function test_the_status_never_shows_the_web_root_of_a_split_install(): void
    {
        $webRoot = dirname(base_path()).DIRECTORY_SEPARATOR.'public_html';
        $this->app->usePublicPath($webRoot);
        $state = $this->state();
        $state->startProgress();
        $state->appendProgress("Could not find the web root (no index.php in {$webRoot}).");
        $state->recordResult('update', ['success' => false, 'message' => "Not writable: {$webRoot}".DIRECTORY_SEPARATOR.'index.php'], now()->toIso8601String(), '3.2.7', '3.3.0');

        $plain = str_replace(['\\\\', '\\/', '\\'], '/', $this->actingAs($this->admin)->getJson(route('admin.update.status'))->assertOk()->getContent());

        $this->assertStringNotContainsString(str_replace('\\', '/', $webRoot), $plain);
        $this->assertStringContainsString('Not writable: public/index.php', $plain);
    }

    public function test_only_installation_administrators_see_the_status(): void
    {
        $this->actingAs($this->member)->getJson(route('admin.update.status'))->assertForbidden();

        $manager = User::create(['name' => 'Manager', 'email' => 'manager@test.com', 'password' => bcrypt('password'), 'organization_id' => $this->admin->organization_id, 'role' => 'member']);
        $manager->roles()->syncWithoutDetaching([Role::where('slug', 'system-administrator')->value('id')]);
        $this->assertTrue($manager->fresh()->hasPermission('manage_organization'));
        $this->actingAs($manager)->getJson(route('admin.update.status'))->assertForbidden();

        $tenant = Organization::create(['name' => 'Other tenant', 'currency' => 'USD', 'timezone' => 'UTC']);
        $tenantAdmin = User::create(['name' => 'Tenant admin', 'email' => 'tenant-admin@test.com', 'password' => bcrypt('password'), 'organization_id' => $tenant->id, 'role' => 'admin']);
        $this->actingAs($tenantAdmin)->getJson(route('admin.update.status'))->assertForbidden();
    }

    public function test_prepare_tells_the_page_the_server_time(): void
    {
        // A result started from then on belongs to the run the page starts.
        $this->freezeSecond();

        $this->actingAs($this->admin)->postJson(route('admin.update.prepare'))
            ->assertOk()
            ->assertJson(['server_time' => now()->toIso8601String()]);
    }
}
