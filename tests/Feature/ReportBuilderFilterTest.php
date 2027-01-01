<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Customer;
use App\Models\Inventory\Supplier;
use App\Models\User;
use App\Services\ReportDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * Report builder filters: whole days on date columns, order and product
 * counts whether or not the column is selected, words for yes/no columns, and
 * unfinished or malformed values.
 */
class ReportBuilderFilterTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->markInstalled();
        $this->org = $this->makeOrganization();
        $this->admin = $this->makeAdmin($this->org);
    }

    private function order(string $number, string $date, float $total = 10, ?int $customerId = null): void
    {
        DB::table('orders')->insert([
            'organization_id' => $this->org->id, 'order_number' => $number, 'status' => 'pending', 'customer_id' => $customerId,
            'subtotal' => $total, 'tax' => 0, 'total' => $total, 'currency' => 'USD',
            'order_date' => $date, 'created_at' => $date, 'updated_at' => $date,
        ]);
    }

    /**
     * @param  array<int, string>  $columns
     * @param  array<int, array<string, mixed>>|null  $filters
     * @param  array<string, string>|null  $sort
     * @return array<int, mixed> the first column's values
     */
    private function report(string $source, array $columns, ?array $filters = null, ?array $sort = null): array
    {
        return app(ReportDataService::class)
            ->executeReport($this->admin, $this->org->id, $source, $columns, $filters, $sort)
            ->map(fn ($row) => array_values((array) $row)[0])
            ->all();
    }

    /** @return array<string, mixed> */
    private function filter(string $field, string $operator, mixed $value = null): array
    {
        return ['field' => $field, 'operator' => $operator, 'value' => $value];
    }

    // --------------------------------------------------------------- dates

    /** @return array<string, array{0: string, 1: array<int, string>}> */
    public static function dayOperators(): array
    {
        return [
            'on the day' => ['eq', ['MID', 'LATE']],
            'not on the day' => ['neq', ['BEFORE', 'AFTER']],
            'up to the day' => ['lte', ['BEFORE', 'MID', 'LATE']],
            'before the day' => ['lt', ['BEFORE']],
            'from the day' => ['gte', ['MID', 'LATE', 'AFTER']],
            'after the day' => ['gt', ['AFTER']],
        ];
    }

    /** @param  array<int, string>  $expected */
    #[DataProvider('dayOperators')]
    public function test_a_day_covers_the_whole_day(string $operator, array $expected): void
    {
        $this->order('BEFORE', '2026-11-09 23:59:59');
        $this->order('MID', '2026-11-10 00:00:00');
        $this->order('LATE', '2026-11-10 15:00:00');
        $this->order('AFTER', '2026-11-11 00:00:00');

        foreach (['order_date', 'created_at'] as $field) {
            $this->assertSame($expected, $this->report(
                'orders', ['order_number'], [$this->filter($field, $operator, '2026-11-10')], ['field' => 'order_date', 'direction' => 'asc'],
            ), $field);
        }
    }

    /** @param  array<int, string>  $expected */
    #[DataProvider('dayOperators')]
    public function test_a_day_also_matches_a_date_only_column(string $operator, array $expected): void
    {
        $supplier = Supplier::create(['organization_id' => $this->org->id, 'name' => 'S', 'is_active' => true]);
        // One stored with a time of day (as a date cast writes on SQLite), one without.
        foreach (['BEFORE' => '2026-11-09', 'MID' => '2026-11-10', 'LATE' => '2026-11-10 00:00:00', 'AFTER' => '2026-11-11'] as $number => $date) {
            DB::table('purchase_orders')->insert([
                'organization_id' => $this->org->id, 'supplier_id' => $supplier->id, 'created_by' => $this->admin->id,
                'po_number' => $number, 'status' => 'draft', 'currency' => 'USD', 'order_date' => $date, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->assertEqualsCanonicalizing($expected, $this->report(
            'purchase_orders', ['po_number'], [$this->filter('order_date', $operator, '2026-11-10')],
        ));
    }

    public function test_a_date_with_a_time_is_compared_exactly(): void
    {
        $this->order('EARLY', '2026-11-10 08:00:00');
        $this->order('LATE', '2026-11-10 15:00:00');

        $this->assertSame(['LATE'], $this->report('orders', ['order_number'], [$this->filter('order_date', 'gt', '2026-11-10 12:00:00')]));
        $this->assertSame(['LATE'], $this->report('orders', ['order_number'], [$this->filter('order_date', 'gt', '2026-11-10T12:00:00Z')]));
        $this->assertSame(['EARLY'], $this->report('orders', ['order_number'], [$this->filter('order_date', 'eq', '2026-11-10 08:00:00')]));
    }

    public function test_a_day_on_a_timestamp_is_the_organizations_day(): void
    {
        $this->org->update(['timezone' => 'America/New_York']);
        // Created at 22:00 on 1 December in New York.
        $this->order('LATE', '2026-12-02 03:00:00');

        $this->assertSame(['LATE'], $this->report('orders', ['order_number'], [$this->filter('created_at', 'eq', '2026-12-01')]));
        $this->assertSame([], $this->report('orders', ['order_number'], [$this->filter('created_at', 'eq', '2026-12-02')]));
        $this->assertSame(['LATE'], $this->report('orders', ['order_number'], [$this->filter('created_at', 'lt', '2026-12-02')]));
        $this->assertSame([], $this->report('orders', ['order_number'], [$this->filter('created_at', 'gte', '2026-12-02')]));
        $this->assertSame([], $this->report('orders', ['order_number'], [$this->filter('created_at', 'gt', '2026-12-01')]));
    }

    /** @return array<string, array{string}> */
    public static function timezonesEitherSideOfUtc(): array
    {
        return ['west of UTC' => ['America/New_York'], 'east of UTC' => ['Asia/Tokyo']];
    }

    /**
     * An order's order date is a calendar day (stored at midnight), so it
     * matches its own day in any time zone.
     */
    #[DataProvider('timezonesEitherSideOfUtc')]
    public function test_an_order_date_is_a_calendar_day_in_any_time_zone(string $timezone): void
    {
        $this->org->update(['timezone' => $timezone]);
        DB::table('orders')->insert([
            'organization_id' => $this->org->id, 'order_number' => 'DEC-1', 'status' => 'pending',
            'subtotal' => 10, 'tax' => 0, 'total' => 10, 'currency' => 'USD',
            'order_date' => '2026-12-01 00:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $orders = fn (string $operator, string $day): array => $this->report('orders', ['order_number'], [$this->filter('order_date', $operator, $day)]);

        $this->assertSame(['DEC-1'], $orders('eq', '2026-12-01'));
        $this->assertSame([], $orders('eq', '2026-11-30'));
        $this->assertSame([], $orders('eq', '2026-12-02'));
        $this->assertSame([], $orders('neq', '2026-12-01'));
        $this->assertSame(['DEC-1'], $orders('gte', '2026-12-01'));
        $this->assertSame(['DEC-1'], $orders('lte', '2026-12-01'));
        $this->assertSame([], $orders('lt', '2026-12-01'));
        $this->assertSame([], $orders('gt', '2026-12-01'));
    }

    public function test_a_date_and_time_without_an_offset_is_the_organizations_time(): void
    {
        $this->org->update(['timezone' => 'America/New_York']);
        $this->order('LATE', '2026-12-02 03:00:00');

        $this->assertSame(['LATE'], $this->report('orders', ['order_number'], [$this->filter('created_at', 'gt', '2026-12-01 21:00:00')]));
        $this->assertSame([], $this->report('orders', ['order_number'], [$this->filter('created_at', 'gt', '2026-12-01 23:00:00')]));
        $this->assertSame(['LATE'], $this->report('orders', ['order_number'], [$this->filter('created_at', 'eq', '2026-12-01 22:00:00')]));
        // A value with its own offset keeps it.
        $this->assertSame(['LATE'], $this->report('orders', ['order_number'], [$this->filter('created_at', 'eq', '2026-12-02T03:00:00Z')]));
    }

    public function test_a_date_only_column_keeps_its_day_in_any_time_zone(): void
    {
        $this->org->update(['timezone' => 'America/New_York']);
        $supplier = Supplier::create(['organization_id' => $this->org->id, 'name' => 'S', 'is_active' => true]);
        DB::table('purchase_orders')->insert([
            'organization_id' => $this->org->id, 'supplier_id' => $supplier->id, 'created_by' => $this->admin->id,
            'po_number' => 'PO-1', 'status' => 'draft', 'currency' => 'USD', 'order_date' => '2026-12-01', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(['PO-1'], $this->report('purchase_orders', ['po_number'], [$this->filter('order_date', 'eq', '2026-12-01')]));
        $this->assertSame([], $this->report('purchase_orders', ['po_number'], [$this->filter('order_date', 'eq', '2026-11-30')]));
        $this->assertSame(['PO-1'], $this->report('purchase_orders', ['po_number'], [$this->filter('order_date', 'lte', '2026-12-01')]));
    }

    // -------------------------------------------------------------- counts

    public function test_customers_filter_and_sort_by_order_count_without_selecting_it(): void
    {
        foreach (['None' => 0, 'One' => 1, 'Two' => 2] as $name => $orders) {
            $customer = Customer::create(['organization_id' => $this->org->id, 'name' => $name]);
            for ($i = 0; $i < $orders; $i++) {
                $this->order("{$name}-{$i}", '2026-11-10 10:00:00', 10, $customer->id);
            }
        }
        DB::table('orders')->where('order_number', 'Two-1')->update(['deleted_at' => now()]);
        $this->order('Two-2', '2026-11-10 10:00:00', 10, (int) Customer::where('name', 'Two')->value('id'));

        $this->assertSame(['Two', 'One', 'None'], $this->report('customers', ['name'], null, ['field' => 'orders_count', 'direction' => 'desc']));
        $this->assertSame(['Two'], $this->report('customers', ['name'], [$this->filter('orders_count', 'gt', '1')]));
        $this->assertSame(['One'], $this->report('customers', ['name', 'orders_count'], [$this->filter('orders_count', 'eq', '1')]));
        $this->assertSame(['Two'], $this->report('customers', ['name'], [$this->filter('orders_count', 'contains', '2')]));
        $this->assertSame([0, 1, 2], array_map('intval', $this->report('customers', ['orders_count', 'name'], null, ['field' => 'orders_count', 'direction' => 'asc'])));
        $this->assertSame(['None', 'One', 'Two'], $this->report('customers', ['name'], [$this->filter('orders_count', 'is_not_null')], ['field' => 'name', 'direction' => 'asc']));
    }

    public function test_suppliers_filter_and_sort_by_product_count_without_selecting_it(): void
    {
        foreach (['None' => 0, 'One' => 1, 'Two' => 2] as $name => $products) {
            $supplier = Supplier::create(['organization_id' => $this->org->id, 'name' => $name, 'is_active' => true]);
            for ($i = 0; $i < $products; $i++) {
                DB::table('product_supplier')->insert([
                    'product_id' => $this->makeProduct($this->org)->id, 'supplier_id' => $supplier->id,
                    'cost_price' => 1, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        $this->assertSame(['Two', 'One', 'None'], $this->report('suppliers', ['name'], null, ['field' => 'products_count', 'direction' => 'desc']));
        $this->assertSame(['Two'], $this->report('suppliers', ['name'], [$this->filter('products_count', 'gte', '2')]));
        $this->assertSame(['None', 'One'], $this->report('suppliers', ['name', 'products_count'], [$this->filter('products_count', 'lt', '2')], ['field' => 'name', 'direction' => 'asc']));
    }

    public function test_a_suppliers_product_count_leaves_out_deleted_products(): void
    {
        $supplier = Supplier::create(['organization_id' => $this->org->id, 'name' => 'S', 'is_active' => true]);
        foreach ([false, true] as $deleted) {
            $product = $this->makeProduct($this->org);
            DB::table('product_supplier')->insert([
                'product_id' => $product->id, 'supplier_id' => $supplier->id,
                'cost_price' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($deleted) {
                $product->delete();
            }
        }

        // The same count as the supplier's own page.
        $this->assertSame(1, $supplier->products()->count());
        $this->assertSame([1], array_map('intval', $this->report('suppliers', ['products_count'])));
    }

    public function test_a_saved_report_sorted_by_an_unselected_count_opens(): void
    {
        $this->withoutVite();
        Customer::create(['organization_id' => $this->org->id, 'name' => 'Acme']);
        $this->actingAs($this->admin)->post(route('reports.builder.store'), [
            'name' => 'By orders', 'data_source' => 'customers', 'columns' => ['name'],
            'sort' => ['field' => 'orders_count', 'direction' => 'desc'],
        ])->assertSessionHasNoErrors();

        $this->get(route('reports.builder.show', DB::table('saved_reports')->max('id')))->assertOk();
    }

    // --------------------------------------------------- booleans and blanks

    /** @return array<string, array{0: string, 1: string, 2: array<int, string>}> */
    public static function booleanWords(): array
    {
        return [
            'true' => ['eq', 'true', ['ON']],
            'Yes' => ['eq', 'Yes', ['ON']],
            '1' => ['eq', '1', ['ON']],
            'false' => ['eq', 'false', ['OFF']],
            'no' => ['eq', 'no', ['OFF']],
            '0' => ['eq', '0', ['OFF']],
            'not true' => ['neq', 'true', ['OFF']],
        ];
    }

    /** @param  array<int, string>  $expected */
    #[DataProvider('booleanWords')]
    public function test_yes_no_columns_accept_words_and_numbers(string $operator, string $value, array $expected): void
    {
        $this->makeProduct($this->org, ['sku' => 'ON', 'is_active' => true]);
        $this->makeProduct($this->org, ['sku' => 'OFF', 'is_active' => false]);

        $this->assertSame($expected, $this->report('products', ['sku'], [$this->filter('is_active', $operator, $value)]));
    }

    public function test_an_unfinished_comparison_is_left_out(): void
    {
        $this->order('A', '2026-11-10 10:00:00');

        foreach (['gt', 'lt', 'gte', 'lte'] as $operator) {
            foreach (['total', 'order_date', 'order_number'] as $field) {
                $this->assertSame(['A'], $this->report('orders', ['order_number'], [$this->filter($field, $operator)]), "{$field} {$operator}");
            }
        }
        $this->assertSame([], $this->report('orders', ['order_number'], [$this->filter('total', 'eq')]));
        $this->assertSame(['A'], $this->report('orders', ['order_number'], [$this->filter('total', 'neq')]));
    }

    public function test_the_preview_of_an_unfinished_comparison_loads(): void
    {
        $this->order('A', '2026-11-10 10:00:00');

        $this->actingAs($this->admin)->postJson(route('reports.builder.preview'), [
            'data_source' => 'orders', 'columns' => ['order_number'],
            'filters' => [['field' => 'total', 'operator' => 'gt', 'value' => '']],
        ])->assertOk()->assertJsonPath('total', 1);
    }

    public function test_a_preview_without_a_known_column_answers_in_the_users_language(): void
    {
        $this->admin->update(['notification_preferences' => ['preferences' => ['language' => 'de']]]);

        $this->actingAs($this->admin)->postJson(route('reports.builder.preview'), [
            'data_source' => 'orders', 'columns' => ['no_such_column'],
        ])->assertStatus(422)->assertJsonPath('error', 'Keine gültigen Spalten ausgewählt.');
    }

    public function test_the_number_of_filters_and_columns_is_bounded(): void
    {
        $filters = array_fill(0, 51, ['field' => 'order_number', 'operator' => 'contains', 'value' => 'A']);
        $columns = array_fill(0, 101, 'order_number');

        $this->actingAs($this->admin)->postJson(route('reports.builder.preview'), [
            'data_source' => 'orders', 'columns' => ['order_number'], 'filters' => $filters,
        ])->assertStatus(422)->assertJsonValidationErrors('filters');
        $this->actingAs($this->admin)->postJson(route('reports.builder.preview'), [
            'data_source' => 'orders', 'columns' => $columns,
        ])->assertStatus(422)->assertJsonValidationErrors('columns');
        $this->actingAs($this->admin)->post(route('reports.builder.store'), [
            'name' => 'Many', 'data_source' => 'orders', 'columns' => ['order_number'], 'filters' => $filters,
        ])->assertSessionHasErrors('filters');

        $this->actingAs($this->admin)->postJson(route('reports.builder.preview'), [
            'data_source' => 'orders', 'columns' => ['order_number'], 'filters' => array_slice($filters, 0, 50),
        ])->assertOk();
    }

    public function test_a_value_of_the_wrong_kind_is_left_out(): void
    {
        $this->order('A', '2026-11-10 10:00:00');
        $this->makeProduct($this->org, ['sku' => 'P', 'is_active' => true]);

        $this->assertSame(['A'], $this->report('orders', ['order_number'], [$this->filter('total', 'gt', 'lots')]));
        $this->assertSame(['A'], $this->report('orders', ['order_number'], [$this->filter('order_date', 'gt', 'soon')]));
        $this->assertSame(['A'], $this->report('orders', ['order_number'], [$this->filter('order_date', 'eq', '2026-02-31')]));
        $this->assertSame(['P'], $this->report('products', ['sku'], [$this->filter('is_active', 'eq', 'perhaps')]));
    }

    public function test_numbers_compare_as_numbers(): void
    {
        $this->makeProduct($this->org, ['sku' => 'FEW', 'stock' => 9]);
        $this->makeProduct($this->org, ['sku' => 'MANY', 'stock' => 100]);

        $this->assertSame(['MANY'], $this->report('products', ['sku'], [$this->filter('stock', 'gt', '9')]));
        $this->assertSame(['FEW'], $this->report('products', ['sku'], [$this->filter('stock', 'lt', '9.5')]));
        $this->assertSame([], $this->report('products', ['sku'], [$this->filter('stock', 'gt', '99999999999999999999')]));
        $this->assertSame([], $this->report('products', ['sku'], [$this->filter('stock', 'gt', '1e999')]));
    }

    public function test_text_filters_match_percent_and_underscore_literally(): void
    {
        $this->makeProduct($this->org, ['sku' => 'A_B-1', 'name' => '50% off']);
        $this->makeProduct($this->org, ['sku' => 'AXB-1', 'name' => '500 off']);

        $sorted = ['field' => 'sku', 'direction' => 'asc'];
        $this->assertSame(['A_B-1'], $this->report('products', ['sku'], [$this->filter('sku', 'contains', '_B')], $sorted));
        $this->assertSame(['A_B-1'], $this->report('products', ['sku'], [$this->filter('sku', 'starts_with', 'A_')], $sorted));
        $this->assertSame(['A_B-1'], $this->report('products', ['sku'], [$this->filter('name', 'contains', '0%')], $sorted));
        $this->assertSame(['A_B-1'], $this->report('products', ['sku'], [$this->filter('name', 'ends_with', '% off')], $sorted));
        $this->assertEqualsCanonicalizing(['A_B-1', 'AXB-1'], $this->report('products', ['sku'], [$this->filter('sku', 'ends_with', 'b-1')]));
    }

    public function test_a_sort_without_a_direction_is_ascending(): void
    {
        $this->order('B', '2026-11-10 10:00:00');
        $this->order('A', '2026-11-10 10:00:00');

        $this->assertSame(['A', 'B'], $this->report('orders', ['order_number'], null, ['field' => 'order_number']));
    }
}
