<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Models\Auth\Organization;
use App\Models\Inventory\CycleCountSchedule;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The cycle-count form takes the next run as a wall-clock time without a
 * zone (a datetime-local field). It is the organization's local time.
 */
class CycleCountLocalTimeTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        SystemSetting::set('installed', true, 'boolean');
        Carbon::setTestNow('2027-01-10 12:00:00');

        $this->org = Organization::create(['name' => 'Acme', 'email' => 'ops@acme.test', 'currency' => 'CAD', 'timezone' => 'America/Toronto']);
        $role = Role::create([
            'slug' => 'auditor', 'name' => 'Auditor', 'is_system' => false, 'organization_id' => $this->org->id,
            'permissions' => ['view_products', 'view_stock_audits', 'create_stock_audits', 'manage_stock_audits'],
        ]);
        $this->manager = User::create(['name' => 'Mia', 'email' => 'mia@acme.test', 'password' => bcrypt('x'), 'organization_id' => $this->org->id, 'role' => 'member']);
        $this->manager->roles()->attach($role->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function form(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Daily count', 'frequency' => 'daily', 'scope_type' => 'all',
            'products_per_run' => 5, 'is_active' => true, 'next_run_at' => '2027-01-15T06:00',
        ], $overrides);
    }

    public function test_the_first_run_entered_on_the_form_is_the_organizations_local_time(): void
    {
        $this->actingAs($this->manager)->post(route('cycle-counts.store'), $this->form())
            ->assertSessionHasNoErrors();

        // 06:00 in Toronto (EST, UTC-5) is 11:00 UTC.
        $this->assertSame('2027-01-15 11:00:00', CycleCountSchedule::sole()->next_run_at->utc()->toDateTimeString());
    }

    public function test_the_edit_form_shows_the_next_run_in_local_time_and_saving_it_unchanged_keeps_it(): void
    {
        $this->actingAs($this->manager)->post(route('cycle-counts.store'), $this->form());
        $schedule = CycleCountSchedule::sole();

        $this->actingAs($this->manager)->get(route('cycle-counts.edit', $schedule))
            ->assertInertia(fn (Assert $page) => $page->where('schedule.next_run_at', '2027-01-15T06:00'));

        $this->actingAs($this->manager)->put(route('cycle-counts.update', $schedule), $this->form(['next_run_at' => '2027-01-15T06:00']))
            ->assertSessionHasNoErrors();

        $this->assertSame('2027-01-15 11:00:00', $schedule->fresh()->next_run_at->utc()->toDateTimeString());
    }
}
