<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Models\Auth\Organization;
use App\Models\Role;
use App\Models\User;
use App\Services\Organizations\ActiveOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

/**
 * isAdmin() and isManager() run on most permission checks, several times a
 * page. They read the user's built-in roles once and answer from them after
 * that, and read them again whenever the roles or the active organization
 * change.
 */
final class SystemRoleChecksTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    private Organization $alpha;

    private Organization $beta;

    private User $user;

    private Role $administrator;

    private Role $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();

        $this->alpha = $this->organization('Alpha');
        $this->beta = $this->organization('Beta');
        // A plain member by base role: only the assigned roles can make
        // them an administrator or manager.
        $this->user = $this->homeUser($this->alpha, 'member');
        $this->addMember($this->beta, $this->user, 'member');

        $this->administrator = Role::firstOrCreate(['slug' => 'system-administrator'], ['name' => 'Administrator', 'is_system' => true, 'permissions' => []]);
        $this->manager = Role::firstOrCreate(['slug' => 'system-manager'], ['name' => 'Manager', 'is_system' => true, 'permissions' => []]);
    }

    private function grant(Role $role, Organization $organization): void
    {
        DB::table('role_user')->insert([
            'role_id' => $role->id, 'user_id' => $this->user->id, 'organization_id' => $organization->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Queries that read the user's role assignments while $check runs.
     */
    private function roleQueries(callable $check): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $check();
        $count = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], 'role_user'))->count();
        DB::disableQueryLog();

        return $count;
    }

    public function test_repeated_checks_read_the_roles_once(): void
    {
        $this->grant($this->administrator, $this->alpha);
        $user = User::findOrFail($this->user->id);

        $queries = $this->roleQueries(function () use ($user) {
            $this->assertTrue($user->isAdmin());
            $this->assertTrue($user->isAdmin());
            $this->assertTrue($user->isManager());
            $this->assertTrue($user->hasPermission('view_products'));
            $this->assertTrue($user->holdsSystemRole(['system-administrator']));
        });

        $this->assertSame(1, $queries);
    }

    public function test_loaded_roles_answer_without_a_query(): void
    {
        $this->grant($this->manager, $this->alpha);
        $user = User::findOrFail($this->user->id)->load('roles');

        $queries = $this->roleQueries(function () use ($user) {
            $this->assertFalse($user->isAdmin());
            $this->assertTrue($user->isManager());
        });

        $this->assertSame(0, $queries);
    }

    public function test_an_organization_role_with_a_built_in_slug_never_counts(): void
    {
        $own = Role::create(['name' => 'Manager', 'slug' => 'manager', 'organization_id' => $this->alpha->id, 'is_system' => false, 'permissions' => []]);
        $this->grant($own, $this->alpha);
        $user = User::findOrFail($this->user->id);

        $this->assertFalse($user->isManager());
        $this->assertFalse($user->load('roles')->isManager());
    }

    public function test_assigning_a_role_is_seen_at_once(): void
    {
        $this->assertFalse($this->user->isAdmin());

        $this->user->assignRole($this->administrator);

        $this->assertTrue($this->user->isAdmin());
    }

    public function test_removing_a_role_is_seen_at_once(): void
    {
        $this->grant($this->administrator, $this->alpha);
        $this->assertTrue($this->user->isAdmin());

        $this->user->removeRole($this->administrator);

        $this->assertFalse($this->user->isAdmin());
    }

    public function test_syncing_roles_is_seen_at_once(): void
    {
        $this->grant($this->administrator, $this->alpha);
        $this->user->load('roles');
        $this->assertTrue($this->user->isAdmin());

        $this->user->syncRoles([$this->manager]);

        $this->assertFalse($this->user->isAdmin());
        $this->assertTrue($this->user->isManager());
    }

    public function test_writing_the_assignments_directly_is_seen_after_forgetting_the_roles(): void
    {
        $this->assertFalse($this->user->isAdmin());
        $this->user->roles()->sync([$this->administrator->id]);

        $this->user->forgetRoles();

        $this->assertTrue($this->user->isAdmin());
    }

    public function test_switching_organization_answers_for_the_new_one(): void
    {
        $this->grant($this->administrator, $this->alpha);
        $active = app(ActiveOrganization::class);
        $this->assertTrue($this->user->isAdmin());

        $active->activate($this->user, $this->beta->id);
        $this->assertFalse($this->user->isAdmin());

        $active->activate($this->user, $this->alpha->id);
        $this->assertTrue($this->user->isAdmin());

        // Granted in Beta while the user works in Alpha: switching back to
        // Beta reads the roles again instead of reusing the earlier answer.
        $this->grant($this->administrator, $this->beta);
        $active->activate($this->user, $this->beta->id);
        $this->assertTrue($this->user->isAdmin());
    }

    public function test_refreshing_the_user_reads_the_roles_again(): void
    {
        $this->assertFalse($this->user->isAdmin());
        $this->grant($this->administrator, $this->alpha);

        $this->assertTrue($this->user->refresh()->isAdmin());
    }
}
