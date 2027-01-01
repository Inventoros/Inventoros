<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * The stock page starts from the warehouse picked in the header. When that
 * warehouse was since deleted by someone else, or the user lost access to
 * it, the page opens unfiltered instead of failing.
 */
class StaleActiveWarehouseStockPageTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
    }

    public function test_a_deleted_active_warehouse_no_longer_filters_the_page(): void
    {
        Warehouse::whereKey($this->warehouseB->id)->update(['deleted_at' => now()]);

        $this->actingAs($this->admin)->withSession(['active_warehouse_id' => $this->warehouseB->id])
            ->get(route('stock.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('filters.warehouse_id', null));
    }

    public function test_an_active_warehouse_the_user_lost_access_to_no_longer_filters_the_page(): void
    {
        $this->warehouseB->users()->attach($this->restricted->id);
        $this->warehouseA->users()->detach($this->restricted->id);

        $this->actingAs($this->restricted)->withSession(['active_warehouse_id' => $this->warehouseA->id])
            ->get(route('stock.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('filters.warehouse_id', null));
    }

    public function test_a_live_active_warehouse_still_filters_the_page(): void
    {
        $this->actingAs($this->admin)->withSession(['active_warehouse_id' => $this->warehouseB->id])
            ->get(route('stock.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('filters.warehouse_id', $this->warehouseB->id));
    }

    public function test_an_explicit_deleted_warehouse_is_still_not_found(): void
    {
        Warehouse::whereKey($this->warehouseB->id)->update(['deleted_at' => now()]);

        $this->actingAs($this->admin)->get(route('stock.index', ['warehouse_id' => $this->warehouseB->id]))
            ->assertNotFound();
    }
}
