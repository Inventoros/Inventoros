<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Purchasing\Models\Supplier;
use App\Domains\Reporting\Models\SavedReport;
use App\Domains\Reporting\Services\ReportDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * Money columns whose currency differs from row to row name the column that
 * holds it, so screens and exports never show them as organization currency.
 */
class ReportBuilderRowCurrencyTest extends TestCase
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

        foreach (['A' => 'EUR', 'B' => 'USD'] as $number => $currency) {
            DB::table('orders')->insert([
                'organization_id' => $this->org->id, 'order_number' => $number, 'status' => 'pending',
                'subtotal' => 1000, 'tax' => 0, 'total' => 1000, 'currency' => $currency,
                'order_date' => '2026-11-10', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** @param  array<int, string>  $columns */
    private function savedReport(string $source, array $columns): SavedReport
    {
        return SavedReport::create([
            'organization_id' => $this->org->id, 'created_by' => $this->admin->id,
            'name' => 'Money', 'data_source' => $source, 'columns' => $columns,
            'sort' => $source === 'orders' ? ['field' => 'order_number', 'direction' => 'asc'] : null,
        ]);
    }

    /** @return array<int, array<int, string>> */
    private function csv(SavedReport $report): array
    {
        $content = $this->actingAs($this->admin)
            ->get(route('reports.builder.export', $report))
            ->assertOk()
            ->streamedContent();

        $lines = array_filter(explode("\n", trim(preg_replace('/^\xEF\xBB\xBF/', '', $content))));

        return array_values(array_map(fn (string $line) => str_getcsv(rtrim($line, "\r"), ',', '"', ''), $lines));
    }

    /** @param  array<int, string>  $columns */
    private function rows(string $source, array $columns): array
    {
        return app(ReportDataService::class)
            ->executeReport($this->admin, $this->org->id, $source, $columns)
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    public function test_money_columns_name_the_column_holding_their_currency(): void
    {
        $sources = app(ReportDataService::class)->getAvailableDataSources();

        foreach (['orders' => ['total', 'subtotal', 'tax'], 'purchase_orders' => ['total'], 'products' => ['price', 'purchase_price']] as $source => $columns) {
            $this->assertArrayHasKey('currency', $sources[$source]['columns'], $source);
            foreach ($columns as $column) {
                $this->assertSame('currency', $sources[$source]['columns'][$column]['currency_column'] ?? null, "{$source}.{$column}");
            }
        }

        $this->assertArrayNotHasKey('currency_column', $sources['purchase_orders']['columns']['converted_total']);
    }

    public function test_order_rows_carry_their_currency_when_it_was_not_selected(): void
    {
        $rows = $this->rows('orders', ['order_number', 'total']);

        $this->assertEqualsCanonicalizing(['EUR', 'USD'], array_column($rows, 'currency'));
    }

    public function test_rows_without_a_money_column_are_left_as_they_were(): void
    {
        $rows = $this->rows('orders', ['order_number']);

        $this->assertSame(['order_number'], array_keys($rows[0]));
    }

    public function test_export_appends_the_currency_column_after_the_saved_columns(): void
    {
        $report = $this->savedReport('orders', ['total', 'order_number']);

        $csv = $this->csv($report);

        $this->assertSame(['Total', 'Order Number', 'Currency'], $csv[0]);
        $this->assertSame(['EUR', 'USD'], [$csv[1][2], $csv[2][2]]);
        $this->assertSame(['total', 'order_number'], $report->fresh()->columns);
    }

    public function test_export_does_not_move_or_repeat_a_chosen_currency_column(): void
    {
        $csv = $this->csv($this->savedReport('orders', ['currency', 'order_number', 'total']));

        $this->assertSame(['Currency', 'Order Number', 'Total'], $csv[0]);
        $this->assertCount(3, $csv[1]);
    }

    public function test_export_without_a_money_column_gains_no_currency_column(): void
    {
        $this->assertSame(['Order Number'], $this->csv($this->savedReport('orders', ['order_number']))[0]);
    }

    public function test_purchase_order_and_product_rows_carry_their_own_currency(): void
    {
        $supplier = Supplier::create(['organization_id' => $this->org->id, 'name' => 'S', 'is_active' => true]);
        DB::table('purchase_orders')->insert([
            'organization_id' => $this->org->id, 'supplier_id' => $supplier->id, 'created_by' => $this->admin->id,
            'po_number' => 'PO-1', 'status' => 'draft', 'currency' => 'EUR', 'total' => 1000,
            'order_date' => '2026-11-10', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->makeProduct($this->org, ['currency' => 'GBP']);

        $this->assertSame(['EUR'], array_column($this->rows('purchase_orders', ['po_number', 'total']), 'currency'));
        $this->assertSame(['GBP'], array_column($this->rows('products', ['name', 'price']), 'currency'));
        $this->assertSame(['po_number', 'converted_total'], array_keys($this->rows('purchase_orders', ['po_number', 'converted_total'])[0]));
    }

    public function test_the_report_page_keeps_the_saved_columns_and_sends_each_row_currency(): void
    {
        $report = $this->savedReport('orders', ['order_number', 'total']);

        $this->actingAs($this->admin)
            ->get(route('reports.builder.show', $report))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('report.columns', ['order_number', 'total'])
                ->where('data.0.currency', 'EUR')
                ->where('data.1.currency', 'USD'));
    }

    public function test_a_plugin_currency_column_stays_in_the_organization_currency(): void
    {
        add_filter('report_data_sources', fn (array $sources) => $sources + [
            'widgets' => [
                'label' => 'Widgets',
                'columns' => ['value' => ['label' => 'Value', 'type' => 'currency']],
            ],
        ]);
        add_filter('report_query_widgets', fn ($rows, int $organizationId, array $columns) => collect([
            (object) ['value' => 5, 'asked' => implode(',', $columns)],
        ]));

        $this->assertSame('value', $this->rows('widgets', ['value'])[0]['asked']);
        $this->assertSame(['Value'], $this->csv($this->savedReport('widgets', ['value']))[0]);
    }
}
