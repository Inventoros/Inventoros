<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Models\Auth\Organization;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Organizations\ActiveOrganization;
use App\Services\Organizations\OrganizationMembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

final class CreateOrganizationTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
    }

    public function test_an_admin_creates_from_the_active_organization_and_switches_to_the_new_members_screen(): void
    {
        $home = $this->organization('Home');
        $installation = $this->organization('Installation', 'EUR');
        $installation->update(['timezone' => 'Europe/Berlin']);
        config(['plugins.admin_organization_id' => $installation->id]);
        $actor = $this->homeUser($home, 'member');
        $this->addMember($installation, $actor, 'admin');
        $this->actingAs($actor)->post(route('organizations.switch'), ['organization_id' => $installation->id])->assertRedirect();
        $this->withCookie(config('session.cookie'), session()->getId());

        add_page_component('organizations.create', 'before-submit', ['plugin' => 'billing', 'component' => 'PlanPicker']);
        $this->get(route('organizations.create'))->assertOk()->assertInertia(fn ($page) => $page
            ->component('Organizations/Create')
            ->where('regional.currency', 'EUR')
            ->where('timezone', 'Europe/Berlin')
            ->where('timezones', fn ($zones) => $zones->contains('Europe/Berlin'))
            ->where('pluginComponents.beforeSubmit.0.component', 'PlanPicker'));

        $seen = [];
        add_action('organization_created', function (Organization $organization, User $actor, array $context) use (&$seen) {
            $warehouseName = DB::table('warehouses')->where('organization_id', $organization->id)
                ->where('is_default', true)->value('name');
            $seen[] = [$organization->id, $actor->id, $context, $warehouseName];
        });
        $oldId = session()->getId();
        $oldToken = session()->token();
        $this->withCookie(config('session.cookie'), $oldId)->post(route('organizations.store'), [
            'name' => 'Client', 'currency' => 'JPY', 'timezone' => 'Asia/Tokyo',
            'create_warehouse' => true, 'warehouse_name' => 'Tokyo depot',
        ])->assertRedirect(route('organization.members.index'))->assertSessionHas('success');

        $client = Organization::where('name', 'Client')->sole();
        $this->assertSame('JPY', $client->currency);
        $this->assertSame('Asia/Tokyo', $client->timezone);
        $this->assertDatabaseHas('organization_user', ['organization_id' => $client->id, 'user_id' => $actor->id, 'role' => 'admin']);
        $this->assertDatabaseHas('users', ['id' => $actor->id, 'organization_id' => $home->id, 'role' => 'member']);
        $this->assertDatabaseCount('warehouses', 1);
        $this->assertDatabaseHas('warehouses', [
            'organization_id' => $client->id, 'name' => 'Tokyo depot', 'is_default' => true, 'is_active' => true,
            'currency' => 'JPY', 'timezone' => 'Asia/Tokyo',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'organization.created', 'organization_id' => $client->id, 'user_id' => $actor->id, 'subject_id' => $client->id,
        ]);
        $this->assertSame([[$client->id, $actor->id, [
            'source' => 'web', 'created_from_organization_id' => $installation->id, 'plugins' => [],
        ], 'Tokyo depot']], $seen);
        $this->assertNotSame($oldId, session()->getId());
        $this->assertNotSame($oldToken, session()->token());
        $this->assertSame(['user_id' => $actor->id, 'organization_id' => $client->id], session(ActiveOrganization::SESSION_KEY));
        $this->withCookie(config('session.cookie'), session()->getId())->get(route('organization.members.index'))
            ->assertOk()->assertInertia(fn ($page) => $page->where('auth.organization.id', $client->id));
    }

    #[TestWith(['installation', 'admin', false])]
    #[TestWith(['administrators', 'member', true])]
    #[TestWith(['off', 'admin', true])]
    public function test_refused_actors_cannot_open_or_submit_the_form(string $mode, string $role, bool $inInstallation): void
    {
        $installation = $this->organization('Installation');
        $other = $this->organization('Other');
        config(['organizations.creation' => $mode, 'plugins.admin_organization_id' => $installation->id]);
        $actor = $this->homeUser($inInstallation ? $installation : $other, $role);

        $this->actingAs($actor)->get(route('organizations.create'))->assertForbidden();
        $this->post(route('organizations.store'), ['name' => 'Client', 'currency' => 'USD', 'timezone' => 'UTC'])->assertForbidden();
        $this->assertDatabaseCount('organizations', 2);
        $this->assertDatabaseCount('warehouses', 0);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'organization.created']);
    }

    public function test_invalid_regional_settings_and_missing_names_are_rejected(): void
    {
        $actor = $this->homeUser($this->organization('Installation'));
        $this->actingAs($actor)->post(route('organizations.store'), [
            'name' => str_repeat('x', 256), 'currency' => 'XXX', 'timezone' => 'Not/A_Zone', 'create_warehouse' => true,
        ])->assertSessionHasErrors(['name', 'currency', 'timezone', 'warehouse_name']);
        $this->assertDatabaseCount('organizations', 1);
        $this->assertDatabaseCount('warehouses', 0);
    }

    public function test_only_namespaced_plugin_rules_apply_and_only_validated_fields_reach_the_hook(): void
    {
        $home = $this->organization('Installation', 'XYZ');
        $actor = $this->homeUser($home);
        add_filter('organization_store_validation_rules', fn (array $rules) => $rules + [
            'name' => 'nullable', 'source' => 'required', 'plugins' => 'required|array',
            'plugins.billing' => 'array', 'plugins.*.required_field' => 'required',
            'plugins.billing.plan' => 'required|in:monthly',
        ]);
        $contexts = [];
        add_action('organization_created', function ($organization, $actor, $context) use (&$contexts) {
            $contexts[] = $context;
        });
        $data = ['currency' => 'XYZ', 'timezone' => 'UTC', 'create_warehouse' => false, 'warehouse_name' => ''];
        $this->actingAs($actor)->post(route('organizations.store'), $data)
            ->assertSessionHasErrors(['name', 'plugins.billing.plan'])->assertSessionDoesntHaveErrors(['source']);
        $this->post(route('organizations.store'), $data + [
            'name' => 'Client', 'plugins' => ['billing' => ['plan' => 'monthly', 'extra' => 1], 'other' => ['extra' => 2]],
        ])->assertRedirect(route('organization.members.index'));

        $this->assertSame([[
            'source' => 'web', 'created_from_organization_id' => $home->id, 'plugins' => ['billing' => ['plan' => 'monthly']],
        ]], $contexts);
        $this->assertDatabaseHas('organizations', ['name' => 'Client', 'currency' => 'XYZ']);
        $this->assertDatabaseCount('warehouses', 0);
    }

    public function test_a_warehouse_failure_rolls_back_the_organization_and_its_hook(): void
    {
        $home = $this->organization('Installation');
        $actor = $this->homeUser($home);
        $seen = [];
        add_action('organization_created', function ($organization) use (&$seen) {
            $seen[] = $organization->id;
        });
        Warehouse::creating(static function () {
            throw ValidationException::withMessages(['warehouse_name' => 'Warehouse creation failed.']);
        });

        $this->actingAs($actor)->post(route('organizations.store'), [
            'name' => 'Client', 'currency' => 'EUR', 'timezone' => 'UTC',
            'create_warehouse' => true, 'warehouse_name' => 'Main warehouse',
        ])->assertSessionHasErrors('warehouse_name');
        $this->assertDatabaseCount('organizations', 1);
        $this->assertDatabaseCount('warehouses', 0);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'organization.created']);
        $this->assertNull(session(ActiveOrganization::SESSION_KEY));
        $this->assertSame([], $seen);
    }

    public function test_a_service_can_create_an_organization_without_a_web_session(): void
    {
        config(['organizations.creation' => 'off']);
        $admin = $this->homeUser($this->organization('Home'));
        $seen = [];
        add_action('organization_created', function ($organization, $actor, $context) use (&$seen) {
            $seen[] = [$organization->id, $actor->id, $context];
        });

        $client = app(OrganizationMembershipService::class)->createOrganization(['name' => 'Service client'], $admin);

        $this->assertGuest();
        $this->assertSame([[$client->id, $admin->id, ['source' => 'service']]], $seen);
        $this->assertDatabaseHas('organization_user', ['organization_id' => $client->id, 'user_id' => $admin->id, 'role' => 'admin']);
    }
}
