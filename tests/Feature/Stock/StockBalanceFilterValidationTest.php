<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * The stock page, its export and the REST list read their filters from the
 * query string. A malformed filter is a validation error, not a server error.
 */
class StockBalanceFilterValidationTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
    }

    public function test_a_search_sent_as_a_list_is_a_field_error(): void
    {
        $this->actingAs($this->admin)->get(route('stock.index', ['search' => ['ALPHA']]))
            ->assertSessionHasErrors('search');
        $this->actingAs($this->admin)->get(route('stock.export', ['search' => ['ALPHA']]))
            ->assertSessionHasErrors('search');
        $this->actingAs($this->admin)->getJson('/api/v1/stock-balances?search[]=ALPHA')
            ->assertUnprocessable()->assertJsonValidationErrors('search');
    }

    public function test_a_warehouse_or_location_that_is_not_a_number_is_a_field_error(): void
    {
        $this->actingAs($this->admin)->getJson('/api/v1/stock-balances?warehouse_id[]=1&location_id=abc')
            ->assertUnprocessable()->assertJsonValidationErrors(['warehouse_id', 'location_id']);
    }

    public function test_plain_filters_still_work(): void
    {
        $this->actingAs($this->admin)->getJson('/api/v1/stock-balances?search=ALPHA&warehouse_id='.$this->warehouseA->id.'&sort_by=on_hand&sort_dir=desc&per_page=10&out_of_stock=0&include_zero=1')
            ->assertOk();
        $this->actingAs($this->admin)->get(route('stock.index', ['search' => 'ALPHA']))->assertOk();
    }
}
