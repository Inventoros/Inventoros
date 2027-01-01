<?php

declare(strict_types=1);

namespace Tests\Feature\Warehouses;

use App\Mail\ScheduledReportEmail;
use App\Models\ReportSchedule;
use App\Models\Role;
use App\Models\SavedReport;
use App\Models\User;
use App\Services\Reports\ScheduledReportRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ReportAccessBoundariesTest extends TestCase
{
    use RefreshDatabase, WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
        $this->grantReports($this->restricted);
        $this->grantReports($this->unassigned);
        $this->makeAdjustment($this->productA, $this->locationA, 'Alpha visible movement');
        $this->makeAdjustment($this->productB, $this->locationB, 'Bravo private movement');
        $this->makeAdjustment($this->productA, null, 'Unassigned private movement');
    }

    private function grantReports(User $user, array $permissions = ['view_reports']): void
    {
        $role = Role::create([
            'organization_id' => $this->organization->id,
            'name' => 'Reporter', 'slug' => 'reporter-'.uniqid(), 'permissions' => $permissions,
        ]);
        $user->roles()->attach($role->id);
    }

    public static function sourcePermissions(): array
    {
        return [
            'valuation' => ['reports.inventory-valuation', 'view_products'],
            'low stock' => ['reports.low-stock', 'view_products'],
            'categories' => ['reports.category-performance', 'view_products'],
            'sales' => ['reports.sales-analysis', 'view_orders'],
        ];
    }

    #[DataProvider('sourcePermissions')]
    public function test_fixed_pages_and_exports_require_the_source_permission(string $route, string $permission): void
    {
        $reporter = User::factory()->forOrganization($this->organization->id)->create(['role' => 'member']);
        $this->grantReports($reporter);
        foreach ([null, 'csv', 'xlsx', 'pdf'] as $format) {
            $this->actingAs($reporter)->get(route($route, $format ? ['export' => $format] : []))->assertForbidden();
        }
        $this->grantReports($reporter, [$permission]);
        $reporter->unsetRelation('roles');
        $this->actingAs($reporter->fresh())->get(route($route))->assertOk();
    }

    public function test_fixed_movement_rows_totals_and_csv_follow_the_viewers_warehouses(): void
    {
        $this->actingAs($this->restricted)->get(route('reports.stock-movement'))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('adjustments.data', 1)
            ->where('adjustments.data.0.reason', 'Alpha visible movement')
            ->where('summary.total_adjustments', 1)
            ->where('summary.net_change', 1));
        $csv = $this->get(route('reports.stock-movement', ['export' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Alpha visible movement', $csv);
        $this->assertStringNotContainsString('Bravo private movement', $csv);
        $this->assertStringNotContainsString('Unassigned private movement', $csv);
        $this->actingAs($this->unassigned)->get(route('reports.stock-movement'))
            ->assertInertia(fn (Assert $page) => $page->has('adjustments.data', 3)->where('summary.total_adjustments', 3));
        $this->actingAs($this->admin)->get(route('reports.stock-movement'))
            ->assertInertia(fn (Assert $page) => $page->has('adjustments.data', 3));
    }

    public function test_builder_preview_and_shared_export_use_the_viewers_warehouse_scope(): void
    {
        $this->actingAs($this->restricted)->postJson(route('reports.builder.preview'), [
            'data_source' => 'stock_adjustments', 'columns' => ['reason', 'quantity'],
        ])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.reason', 'Alpha visible movement');

        $report = $this->movementReport($this->admin);
        $csv = $this->get(route('reports.builder.export', $report))->assertOk()->streamedContent();
        $this->assertStringContainsString('Alpha visible movement', $csv);
        $this->assertStringNotContainsString('Bravo private movement', $csv);
        $this->assertStringNotContainsString('Unassigned private movement', $csv);
    }

    private function movementReport(User $owner): SavedReport
    {
        return SavedReport::create([
            'organization_id' => $this->organization->id, 'created_by' => $owner->id,
            'name' => 'Movement', 'data_source' => 'stock_adjustments',
            'columns' => ['reason', 'quantity'], 'is_shared' => true,
        ]);
    }

    private function schedule(SavedReport $report, array $recipients): ReportSchedule
    {
        return ReportSchedule::create([
            'organization_id' => $this->organization->id, 'saved_report_id' => $report->id,
            'created_by' => $report->created_by, 'frequency' => 'daily', 'time_of_day' => '09:00',
            'format' => 'csv', 'recipients' => $recipients, 'is_active' => true, 'next_run_at' => now(),
        ]);
    }

    public function test_org_wide_scheduled_movements_are_not_mailed_to_warehouse_restricted_recipients(): void
    {
        Mail::fake();
        $emails = [$this->restricted->email, $this->admin->email];
        $schedule = $this->schedule($this->movementReport($this->admin), $emails);
        $this->assertSame('sent', app(ScheduledReportRunner::class)->deliver($schedule->id, $emails));
        Mail::assertSent(ScheduledReportEmail::class, 1);
        Mail::assertSent(ScheduledReportEmail::class, fn ($mail) => $mail->hasTo($this->admin->email));
    }

    public function test_warehouse_scoped_scheduled_movements_stay_scoped_for_unrestricted_recipients(): void
    {
        Mail::fake();
        $emails = [$this->restricted->email, $this->admin->email];
        $schedule = $this->schedule($this->movementReport($this->restricted), $emails);
        $this->assertSame('sent', app(ScheduledReportRunner::class)->deliver($schedule->id, $emails));
        Mail::assertSent(ScheduledReportEmail::class, 2);
        Mail::assertSent(ScheduledReportEmail::class, function ($mail) {
            $this->assertStringContainsString('Alpha visible movement', $mail->attachmentContent());
            $this->assertStringNotContainsString('Bravo private movement', $mail->attachmentContent());
            $this->assertStringNotContainsString('Unassigned private movement', $mail->attachmentContent());

            return true;
        });
    }

    private function makeOrder(string $number, ?int $warehouseId, ?int $customerId = null): void
    {
        DB::table('orders')->insert([
            'organization_id' => $this->organization->id, 'order_number' => $number, 'status' => 'pending', 'customer_id' => $customerId,
            'warehouse_id' => $warehouseId, 'subtotal' => 10, 'tax' => 0, 'total' => 10, 'currency' => 'USD',
            'order_date' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function ordersReport(User $owner): SavedReport
    {
        return SavedReport::create([
            'organization_id' => $this->organization->id, 'created_by' => $owner->id,
            'name' => 'Orders', 'data_source' => 'orders',
            'columns' => ['order_number'], 'is_shared' => true,
        ]);
    }

    public function test_builder_orders_follow_the_viewers_warehouses(): void
    {
        $this->grantReports($this->restricted, ['view_orders']);
        $this->restricted->unsetRelation('roles');
        $this->makeOrder('ORD-ALPHA', $this->warehouseA->id);
        $this->makeOrder('ORD-BRAVO', $this->warehouseB->id);
        $this->makeOrder('ORD-NONE', null);

        $rows = $this->actingAs($this->restricted)->postJson(route('reports.builder.preview'), [
            'data_source' => 'orders', 'columns' => ['order_number'], 'sort' => ['field' => 'order_number', 'direction' => 'asc'],
        ])->assertOk()->json('data');
        $this->assertSame(['ORD-ALPHA', 'ORD-NONE'], array_column($rows, 'order_number'));

        $csv = $this->get(route('reports.builder.export', $this->ordersReport($this->admin)))->assertOk()->streamedContent();
        $this->assertStringContainsString('ORD-ALPHA', $csv);
        $this->assertStringNotContainsString('ORD-BRAVO', $csv);

        $this->actingAs($this->admin)->postJson(route('reports.builder.preview'), [
            'data_source' => 'orders', 'columns' => ['order_number'],
        ])->assertOk()->assertJsonCount(3, 'data');
    }

    public function test_org_wide_scheduled_orders_are_not_mailed_to_warehouse_restricted_recipients(): void
    {
        Mail::fake();
        $this->grantReports($this->restricted, ['view_orders']);
        $this->makeOrder('ORD-BRAVO', $this->warehouseB->id);
        $emails = [$this->restricted->email, $this->admin->email];
        $schedule = $this->schedule($this->ordersReport($this->admin), $emails);

        $this->assertSame('sent', app(ScheduledReportRunner::class)->deliver($schedule->id, $emails));
        Mail::assertSent(ScheduledReportEmail::class, 1);
        Mail::assertSent(ScheduledReportEmail::class, fn ($mail) => $mail->hasTo($this->admin->email));
    }

    public function test_a_customers_order_count_follows_the_viewers_warehouses(): void
    {
        Mail::fake();
        $this->grantReports($this->restricted, ['view_customers']);
        $this->restricted->unsetRelation('roles');
        $customer = DB::table('customers')->insertGetId([
            'organization_id' => $this->organization->id, 'name' => 'Cleo', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->makeOrder('ORD-ALPHA', $this->warehouseA->id, $customer);
        $this->makeOrder('ORD-BRAVO', $this->warehouseB->id, $customer);
        $this->makeOrder('ORD-BRAVO-2', $this->warehouseB->id, $customer);
        $preview = ['data_source' => 'customers', 'columns' => ['name', 'orders_count']];

        $this->actingAs($this->restricted)->postJson(route('reports.builder.preview'), $preview)
            ->assertOk()->assertJsonPath('data.0.orders_count', 1);
        $this->actingAs($this->admin)->postJson(route('reports.builder.preview'), $preview)
            ->assertOk()->assertJsonPath('data.0.orders_count', 3);

        // An org-wide owner's count is not mailed to a restricted recipient.
        $report = SavedReport::create([
            'organization_id' => $this->organization->id, 'created_by' => $this->admin->id,
            'name' => 'Customers', 'data_source' => 'customers', 'columns' => ['name', 'orders_count'], 'is_shared' => true,
        ]);
        $emails = [$this->restricted->email, $this->admin->email];
        $this->assertSame('sent', app(ScheduledReportRunner::class)->deliver($this->schedule($report, $emails)->id, $emails));
        Mail::assertSent(ScheduledReportEmail::class, 1);
        Mail::assertSent(ScheduledReportEmail::class, fn ($mail) => $mail->hasTo($this->admin->email));
    }

    public function test_receivables_follow_the_viewers_warehouses(): void
    {
        $this->grantReports($this->restricted, ['view_reports', 'view_payments']);
        $this->restricted->unsetRelation('roles');
        $this->makeOrder('ORD-ALPHA', $this->warehouseA->id);
        $this->makeOrder('ORD-BRAVO', $this->warehouseB->id);
        $this->makeOrder('ORD-NONE', null);
        DB::table('orders')->update(['payment_status' => 'unpaid', 'amount_paid' => 0]);

        $this->actingAs($this->restricted)->get(route('reports.receivables'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('summary.total_outstanding', '20.00')
                ->where('orders', fn ($orders) => collect($orders)->pluck('order_number')->sort()->values()->all() === ['ORD-ALPHA', 'ORD-NONE']));
        $csv = $this->get(route('reports.receivables', ['export' => 'csv', 'group' => 'orders']))->assertOk()->streamedContent();
        $this->assertStringNotContainsString('ORD-BRAVO', $csv);

        $this->actingAs($this->admin)->get(route('reports.receivables'))
            ->assertInertia(fn (Assert $page) => $page->where('summary.total_outstanding', '30.00'));
    }
}
