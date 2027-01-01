<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Models\Auth\Organization;
use App\Models\Inventory\ProductLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * Scanning a location label and importing products look a location up by
 * its code, so two live locations of one organization must not share one.
 */
class LocationCodeUniquenessTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
    }

    public function test_a_new_location_cannot_reuse_a_code_in_the_organization(): void
    {
        $this->actingAs($this->admin)
            ->post(route('locations.store'), ['name' => 'Second shelf', 'code' => 'A-1', 'warehouse_id' => $this->warehouseA->id])
            ->assertSessionHasErrors('code');

        $this->assertSame(1, ProductLocation::where('organization_id', $this->organization->id)->where('code', 'A-1')->count());
    }

    public function test_renaming_a_location_to_another_locations_code_is_refused(): void
    {
        $this->actingAs($this->admin)
            ->put(route('locations.update', $this->locationB), ['name' => 'Bravo Shelf', 'code' => 'A-1', 'warehouse_id' => $this->warehouseB->id])
            ->assertSessionHasErrors('code');

        $this->assertSame('B-1', $this->locationB->fresh()->code);
    }

    public function test_a_location_keeps_its_own_code_on_update(): void
    {
        $this->actingAs($this->admin)
            ->put(route('locations.update', $this->locationA), ['name' => 'Alpha Shelf renamed', 'code' => 'A-1', 'warehouse_id' => $this->warehouseA->id])
            ->assertSessionHasNoErrors();

        $this->assertSame('Alpha Shelf renamed', $this->locationA->fresh()->name);
    }

    public function test_a_location_that_already_shares_its_code_can_still_be_edited(): void
    {
        // Saved before codes were unique: renaming it must not be refused.
        ProductLocation::whereKey($this->locationB->id)->update(['code' => 'A-1']);

        $this->actingAs($this->admin)
            ->put(route('locations.update', $this->locationB), ['name' => 'Bravo Shelf renamed', 'code' => 'A-1', 'warehouse_id' => $this->warehouseB->id])
            ->assertSessionHasNoErrors();

        $this->assertSame('Bravo Shelf renamed', $this->locationB->fresh()->name);
    }

    public function test_codes_of_deleted_locations_and_other_organizations_are_free(): void
    {
        $retired = ProductLocation::create(['organization_id' => $this->organization->id, 'name' => 'Old', 'code' => 'OLD-1', 'is_active' => true]);
        $retired->delete();
        $other = Organization::create(['name' => 'Other', 'email' => 'other@org.test', 'currency' => 'USD', 'timezone' => 'UTC']);
        ProductLocation::create(['organization_id' => $other->id, 'name' => 'Theirs', 'code' => 'THEIRS-1', 'is_active' => true]);

        $this->actingAs($this->admin)
            ->post(route('locations.store'), ['name' => 'Reused', 'code' => 'OLD-1', 'warehouse_id' => $this->warehouseA->id])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)
            ->post(route('locations.store'), ['name' => 'Mine', 'code' => 'THEIRS-1', 'warehouse_id' => $this->warehouseA->id])
            ->assertSessionHasNoErrors();
    }
}
