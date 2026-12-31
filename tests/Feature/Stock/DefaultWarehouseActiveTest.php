<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * Orders and order imports without a warehouse fall back to the default
 * warehouse, and an inactive warehouse takes no orders, so the default
 * stays active.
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
            ->assertSessionHasErrors('is_active')
            ->assertSessionHas('error');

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
}
