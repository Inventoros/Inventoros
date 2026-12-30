<?php

declare(strict_types=1);

namespace Tests\Feature\Warehouses;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Location QR labels, the location pickers on the products and
 * import/export pages, and the dashboard's location count and stock
 * movement chart follow the user's warehouse assignments like the locations
 * page does.
 */
class LocationPickerWarehouseAccessTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        array_push($this->stockPermissions, 'export_data', 'create_products');
        $this->setUpWarehouseAccess();
    }

    public function test_a_location_label_in_another_warehouse_is_refused(): void
    {
        $this->actingAs($this->restricted)
            ->get(route('locations.qr.print', $this->locationB))
            ->assertForbidden();

        $this->actingAs($this->restricted)
            ->get(route('locations.qr.print', $this->locationA))
            ->assertOk()
            ->assertSee('Alpha Shelf');
    }

    public function test_bulk_location_labels_leave_out_other_warehouses(): void
    {
        $this->actingAs($this->restricted)
            ->get(route('locations.qr.bulk-print'))
            ->assertOk()
            ->assertSee('Alpha Shelf')
            ->assertDontSee('Bravo Shelf');

        $this->actingAs($this->restricted)
            ->get(route('locations.qr.bulk-print', ['ids' => $this->locationA->id.','.$this->locationB->id]))
            ->assertOk()
            ->assertSee('Alpha Shelf')
            ->assertDontSee('Bravo Shelf');
    }

    public function test_the_products_page_offers_only_accessible_locations(): void
    {
        $this->actingAs($this->restricted)
            ->get(route('products.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('locations', 1)
                ->where('locations.0.name', 'Alpha Shelf'));
    }

    public function test_the_import_export_page_offers_only_accessible_locations(): void
    {
        $this->actingAs($this->restricted)
            ->get(route('import-export.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('locations', 1)
                ->where('locations.0.name', 'Alpha Shelf'));
    }

    public function test_the_dashboard_counts_only_accessible_locations_and_movements(): void
    {
        $this->makeAdjustment($this->productA, $this->locationA, 'Alpha count')->forceFill(['adjustment_quantity' => 3])->save();
        $this->makeAdjustment($this->productB, $this->locationB, 'Bravo count')->forceFill(['adjustment_quantity' => 7])->save();

        $this->actingAs($this->restricted)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.locations', 1)
                ->where('stockMovements.29.in', 3));

        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.locations', 2)
                ->where('stockMovements.29.in', 10));
    }

    public function test_the_product_forms_offer_only_accessible_locations_and_keep_the_current_one(): void
    {
        $this->actingAs($this->restricted)
            ->get(route('products.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('locations', 1)->where('locations.0.name', 'Alpha Shelf'));

        $this->actingAs($this->restricted)
            ->get(route('products.edit', $this->productA))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('locations', 1)->where('locations.0.name', 'Alpha Shelf'));

        // productB sits in Bravo: its current location stays listed so the
        // form does not silently change it.
        $names = array_column($this->actingAs($this->restricted)->get(route('products.edit', $this->productB))
            ->assertOk()->viewData('page')['props']['locations'], 'name');
        sort($names);
        $this->assertSame(['Alpha Shelf', 'Bravo Shelf'], $names);

        // Unrestricted users keep every location.
        $this->actingAs($this->admin)
            ->get(route('products.edit', $this->productA))
            ->assertInertia(fn (Assert $page) => $page->has('locations', 2));
    }
}
