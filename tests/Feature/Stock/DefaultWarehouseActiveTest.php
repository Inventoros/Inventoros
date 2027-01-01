<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Models\Auth\Organization;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\WarehouseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * Orders and order imports without a warehouse fall back to the default
 * warehouse, and an inactive warehouse takes no orders, so the default
 * stays active: on the web, over the API, for an organization's first
 * warehouse, and when a deactivation and a make-default race.
 */
class DefaultWarehouseActiveTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
    }

    public function test_the_default_warehouse_cannot_be_deactivated(): void
    {
        $this->actingAs($this->admin)
            ->put(route('warehouses.update', $this->warehouseA), ['name' => 'Alpha Warehouse', 'code' => 'WH-ALPHA', 'is_active' => false])
            ->assertSessionHasErrors(['is_active' => 'The default warehouse must stay active. Make another warehouse the default first.']);

        $this->assertTrue($this->warehouseA->fresh()->is_active);
    }

    public function test_the_warehouse_forms_show_the_active_field_error(): void
    {
        // The refusals above come back as an is_active field error; the
        // create and edit pages must show it, or the save fails silently.
        foreach (['Create', 'Edit'] as $page) {
            $template = (string) file_get_contents(resource_path("js/Pages/Warehouses/{$page}.vue"));
            $this->assertStringContainsString('<p v-if="form.errors.is_active" :class="fieldError">{{ form.errors.is_active }}</p>', $template, $page);
        }
    }

    public function test_the_default_warehouse_cannot_be_deactivated_over_the_api(): void
    {
        Sanctum::actingAs($this->admin);

        $this->putJson('/api/v1/warehouses/'.$this->warehouseA->id, ['name' => 'Alpha Warehouse', 'code' => 'WH-ALPHA', 'is_active' => false])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_active');

        $this->assertTrue($this->warehouseA->fresh()->is_active);
    }

    public function test_another_warehouse_can_still_be_deactivated(): void
    {
        $this->actingAs($this->admin)
            ->put(route('warehouses.update', $this->warehouseB), ['name' => 'Bravo Warehouse', 'code' => 'WH-BRAVO', 'is_active' => false])
            ->assertSessionHasNoErrors();

        $this->assertFalse($this->warehouseB->fresh()->is_active);
    }

    public function test_an_inactive_warehouse_cannot_be_made_the_default(): void
    {
        $this->warehouseB->update(['is_active' => false]);

        $this->actingAs($this->admin)
            ->post(route('warehouses.set-default', $this->warehouseB))
            ->assertSessionHas('error');

        $this->assertTrue($this->warehouseA->fresh()->is_default);
        $this->assertFalse($this->warehouseB->fresh()->is_default);
    }

    public function test_making_a_warehouse_deleted_meanwhile_the_default_says_so(): void
    {
        // Another admin deletes it just after this request has read it.
        $armed = true;
        Warehouse::retrieved(function (Warehouse $read) use (&$armed): void {
            if ($armed && $read->id === $this->warehouseB->id) {
                $armed = false;
                Warehouse::whereKey($this->warehouseB->id)->update(['deleted_at' => now()]);
            }
        });

        $this->actingAs($this->admin)->from(route('warehouses.index'))
            ->post(route('warehouses.set-default', $this->warehouseB))
            ->assertRedirect(route('warehouses.index'))
            ->assertSessionHas('error', 'This warehouse no longer exists.');

        $this->assertTrue($this->warehouseA->fresh()->is_default);
    }

    public function test_a_deactivation_read_before_a_make_default_is_refused(): void
    {
        $stale = Warehouse::findOrFail($this->warehouseB->id);
        app(WarehouseService::class)->makeDefault(Warehouse::findOrFail($this->warehouseB->id));

        $this->expectRefusal(fn () => app(WarehouseService::class)->update($stale, ['is_active' => false]));

        $this->assertTrue($this->warehouseB->fresh()->is_active);
        $this->assertTrue($this->warehouseB->fresh()->is_default);
    }

    public function test_a_make_default_read_before_a_deactivation_is_refused(): void
    {
        $stale = Warehouse::findOrFail($this->warehouseB->id);
        app(WarehouseService::class)->update(Warehouse::findOrFail($this->warehouseB->id), ['is_active' => false]);

        $this->expectRefusal(fn () => app(WarehouseService::class)->makeDefault($stale));

        $this->assertTrue($this->warehouseA->fresh()->is_default);
        $this->assertFalse($this->warehouseB->fresh()->is_default);
    }

    public function test_an_organizations_first_warehouse_cannot_be_created_inactive(): void
    {
        $organization = Organization::create(['name' => 'Fresh Org', 'email' => 'fresh@org.test', 'currency' => 'USD', 'timezone' => 'UTC']);
        $admin = User::factory()->admin()->forOrganization($organization->id)->create();

        $this->actingAs($admin)
            ->post(route('warehouses.store'), ['name' => 'First', 'code' => 'WH-1', 'is_active' => false])
            ->assertSessionHasErrors(['is_active' => 'The first warehouse becomes the default and must be active.']);
        $this->assertSame(0, Warehouse::withoutGlobalScopes()->where('organization_id', $organization->id)->count());

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/warehouses', ['name' => 'First', 'code' => 'WH-1', 'is_active' => false])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_active');

        $this->actingAs($admin)
            ->post(route('warehouses.store'), ['name' => 'First', 'code' => 'WH-1'])
            ->assertSessionHasNoErrors();
        $first = Warehouse::withoutGlobalScopes()->where('organization_id', $organization->id)->sole();
        $this->assertTrue($first->is_default);
        $this->assertTrue($first->is_active);
    }

    private function expectRefusal(callable $action): void
    {
        try {
            $action();
            $this->fail('The default warehouse must stay active.');
        } catch (ValidationException) {
            // Refused under the lock.
        }
    }
}
