<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Models\Auth\Organization;
use App\Models\Auth\OrganizationMembership;
use App\Models\User;
use App\Services\Organizations\OrganizationMembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

final class OrganizationLifecycleHooksTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    public function test_creation_delivers_the_actor_and_context_once_after_commit(): void
    {
        $home = $this->organization('Home');
        $admin = $this->homeUser($home);
        $actor = $this->homeUser($home, 'admin', 'Alice');
        $this->actingAs($actor);
        $context = ['source' => 'web', 'created_from_organization_id' => $home->id, 'plugins' => ['billing' => ['plan' => 'storage']]];
        $seen = [];
        add_action('organization_created', function (Organization $organization, User $actor, array $context) use (&$seen) {
            $seen[] = [$organization->id, $actor->id, $context];
        });

        $service = app(OrganizationMembershipService::class);
        DB::beginTransaction();
        $service->createOrganization(['name' => 'Rolled back'], $admin);
        DB::rollBack();
        $this->assertDatabaseMissing('organizations', ['name' => 'Rolled back']);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'organization.created']);

        DB::beginTransaction();
        $organization = $service->createOrganization(['name' => 'Client'], $admin, $actor, $context);
        $this->assertSame([], $seen);
        DB::commit();

        $this->assertSame([[$organization->id, $actor->id, $context]], $seen);
        $this->assertSame('admin', $service->roleIn($admin, $organization->id));
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'organization.created', 'organization_id' => $organization->id, 'subject_id' => $organization->id, 'user_id' => $actor->id,
        ]);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'organization.created', 'organization_id' => $home->id]);

        $client = $service->createOrganization(['name' => 'Service client'], $admin);
        $this->assertSame([$client->id, $admin->id, ['source' => 'service']], $seen[1]);
    }

    public function test_status_changes_report_disable_enable_and_soft_delete_after_commit(): void
    {
        $organization = $this->organization('Client');
        $actor = $this->homeUser($this->organization('Home'));
        $seen = [];
        add_action('organization_status_changed', function (Organization $organization, bool $active, ?User $actor) use (&$seen) {
            $seen[] = [$organization->id, $active, $organization->is_active, $organization->trashed(), $actor?->id];
        });

        DB::beginTransaction();
        $organization->update(['is_active' => false]);
        DB::rollBack();
        $organization->refresh();
        $organization->update(['name' => 'Renamed']);
        DB::beginTransaction();
        $organization->update(['is_active' => false]);
        $this->actingAs($actor);
        $organization->update(['is_active' => true]);
        $organization->delete();
        $this->assertSame([], $seen);
        DB::commit();

        $this->assertSame([
            [$organization->id, false, false, false, null],
            [$organization->id, true, true, false, $actor->id],
            [$organization->id, false, true, true, $actor->id],
        ], $seen);
        $this->assertSame(3, DB::table('activity_logs')->where('action', 'organization.status_changed')
            ->where('organization_id', $organization->id)->count());
    }

    public function test_a_base_role_change_fires_with_the_previous_role_after_commit(): void
    {
        $organization = $this->organization('Client');
        $actor = $this->homeUser($organization);
        $user = $this->homeUser($this->organization('Home'));
        $this->addMember($organization, $user);
        $service = app(OrganizationMembershipService::class);
        $seen = [];
        add_action('organization_member_role_changed', function (OrganizationMembership $membership, string $from, User $actor) use (&$seen) {
            $seen[] = [$membership->organization_id, $membership->user_id, $from, $membership->role, $actor->id];
        });

        DB::beginTransaction();
        $service->changeRole($organization, $user, 'admin', $actor);
        DB::rollBack();
        DB::beginTransaction();
        $service->changeRole($organization, $user, 'manager', $actor);
        $service->changeRole($organization, $user, 'manager', $actor);
        $this->assertSame([], $seen);
        DB::commit();

        $this->assertSame([[$organization->id, $user->id, 'member', 'manager', $actor->id]], $seen);
    }
}
