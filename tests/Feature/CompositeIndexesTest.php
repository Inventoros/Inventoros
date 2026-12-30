<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CompositeIndexesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Assert that an index covering exactly these columns (in order) exists
     * on $table. Uses Schema::getIndexes which is portable across MySQL,
     * Postgres, and SQLite in Laravel 11+.
     */
    protected function assertIndexExists(string $table, array $columns, ?string $message = null): void
    {
        $indexes = collect(Schema::getIndexes($table));

        $matched = $indexes->contains(
            fn ($index) => array_values($index['columns']) === array_values($columns)
        );

        $this->assertTrue(
            $matched,
            $message ?? "Expected an index on {$table}(".implode(', ', $columns).') to exist. Got: '
                .json_encode($indexes->pluck('columns')->all())
        );
    }

    public function test_products_org_active_created_index_exists(): void
    {
        $this->assertIndexExists('products', ['organization_id', 'is_active', 'created_at']);
    }

    public function test_products_org_category_index_exists(): void
    {
        $this->assertIndexExists('products', ['organization_id', 'category_id']);
    }

    public function test_products_org_location_index_exists(): void
    {
        $this->assertIndexExists('products', ['organization_id', 'location_id']);
    }

    public function test_orders_org_source_date_index_exists(): void
    {
        $this->assertIndexExists('orders', ['organization_id', 'source', 'order_date']);
    }

    public function test_order_items_product_order_index_exists(): void
    {
        $this->assertIndexExists('order_items', ['product_id', 'order_id']);
    }

    /**
     * An index that serves "this organization's orders for this customer":
     * one leading with customer_id (MySQL's foreign key index) or with
     * organization_id then customer_id.
     */
    private function customerOrderIndexes(): array
    {
        return collect(Schema::getIndexes('orders'))
            ->filter(function (array $index): bool {
                $columns = array_values($index['columns']);

                return ($columns[0] ?? null) === 'customer_id'
                    || array_slice($columns, 0, 2) === ['organization_id', 'customer_id'];
            })
            ->values()
            ->all();
    }

    public function test_a_customers_orders_are_indexed_on_every_driver(): void
    {
        $this->assertNotEmpty($this->customerOrderIndexes(), 'Expected an index for a customer\'s orders. Got: '
            .json_encode(collect(Schema::getIndexes('orders'))->pluck('columns')->all()));
    }

    public function test_the_customer_order_index_migration_reverses_and_never_duplicates_an_index(): void
    {
        $migration = require base_path('database/migrations/2026_12_27_000002_index_orders_by_customer.php');
        $before = count($this->customerOrderIndexes());

        $migration->down();
        $this->assertFalse(Schema::hasIndex('orders', 'orders_org_customer_index'));

        $migration->up();
        // Already covered now: a second run adds nothing and does not fail.
        $migration->up();

        $this->assertCount($before, $this->customerOrderIndexes());
    }

    public function test_scan_sessions_org_shipment_index_exists(): void
    {
        $this->assertIndexExists('scan_sessions', ['organization_id', 'shipment_id']);
    }

    public function test_the_scan_session_shipment_index_migration_reverses_and_reruns(): void
    {
        $migration = require base_path('database/migrations/2026_12_29_000002_index_scan_sessions_by_shipment.php');

        $migration->down();
        $this->assertFalse(Schema::hasIndex('scan_sessions', 'scan_sessions_org_shipment_idx'));

        $migration->up();
        // A second run (an install that added the index by hand) does not fail.
        $migration->up();

        $this->assertIndexExists('scan_sessions', ['organization_id', 'shipment_id']);
    }
}
