<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * warehouses.priority is a 32-bit integer column: a larger value is a field
 * error, not a database failure on MySQL and PostgreSQL.
 */
class WarehouseFormBoundsTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
    }

    public function test_a_priority_beyond_the_column_range_is_a_field_error(): void
    {
        $this->actingAs($this->admin)
            ->post(route('warehouses.store'), ['name' => 'Charlie', 'code' => 'WH-C', 'priority' => 2147483648])
            ->assertSessionHasErrors('priority');

        $this->actingAs($this->admin)
            ->put(route('warehouses.update', $this->warehouseB), ['name' => 'Bravo Warehouse', 'code' => 'WH-BRAVO', 'priority' => 2147483648])
            ->assertSessionHasErrors('priority');

        $this->actingAs($this->admin)
            ->put(route('warehouses.update', $this->warehouseB), ['name' => 'Bravo Warehouse', 'code' => 'WH-BRAVO', 'priority' => 2147483647])
            ->assertSessionHasNoErrors();
        $this->assertSame(2147483647, (int) $this->warehouseB->fresh()->priority);
    }
}
