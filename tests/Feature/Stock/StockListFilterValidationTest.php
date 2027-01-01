<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * The stock lists read their filters from the query string. A filter sent as
 * a list (?search[]=x) is a field error, not a server error.
 */
class StockListFilterValidationTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function lists(): array
    {
        return [
            'warehouses' => ['warehouses.index', ['search']],
            'locations' => ['locations.index', ['search']],
            'adjustments' => ['stock-adjustments.index', ['search', 'type', 'product_id', 'user_id', 'date_from', 'date_to']],
            'transfers' => ['stock-transfers.index', ['search', 'status']],
            'audits' => ['stock-audits.index', ['search', 'status', 'audit_type']],
        ];
    }

    /**
     * @param  list<string>  $filters
     */
    #[DataProvider('lists')]
    public function test_a_filter_sent_as_a_list_is_a_field_error(string $route, array $filters): void
    {
        foreach ($filters as $filter) {
            $this->actingAs($this->admin)->get(route($route, [$filter => ['x']]))
                ->assertSessionHasErrors($filter);
        }
    }

    /**
     * @param  list<string>  $filters
     */
    #[DataProvider('lists')]
    public function test_plain_filters_still_work(string $route, array $filters): void
    {
        $this->actingAs($this->admin)->get(route($route, ['search' => 'ALPHA']))->assertOk();
    }
}
