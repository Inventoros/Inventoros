<?php

namespace Tests\Feature\Api;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Role;
use App\Models\SavedReport;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class SavedReportApiTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $otherUser;
    protected Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        $this->organization = Organization::create([
            'name' => 'Test Organization',
            'email' => 'test@organization.com',
            'currency' => 'USD',
            'timezone' => 'UTC',
        ]);

        $this->admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
            'role' => 'admin',
        ]);

        $this->otherUser = User::create([
            'name' => 'Other User',
            'email' => 'other@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
            'role' => 'member',
        ]);

        $this->createSystemRoles();
    }

    protected function createSystemRoles(): void
    {
        $adminRole = Role::firstOrCreate(
            ['slug' => 'system-administrator'],
            [
                'name' => 'Administrator',
                'is_system' => true,
                'permissions' => [
                    'view_reports',
                    'manage_reports',
                    'view_products',
                ],
            ]
        );

        $memberRole = Role::firstOrCreate(
            ['slug' => 'system-member'],
            [
                'name' => 'Member',
                'is_system' => true,
                'permissions' => [
                    'view_reports',
                    'view_products',
                ],
            ]
        );

        $this->admin->roles()->syncWithoutDetaching([$adminRole->id]);
        $this->otherUser->roles()->syncWithoutDetaching([$memberRole->id]);
    }

    protected function createSavedReport(array $attributes = []): SavedReport
    {
        return SavedReport::create(array_merge([
            'organization_id' => $this->organization->id,
            'created_by' => $this->admin->id,
            'name' => 'Test Report',
            'data_source' => 'products',
            'columns' => ['name', 'sku', 'stock'],
            'is_shared' => false,
        ], $attributes));
    }

    // ==================== INDEX TESTS ====================

    public function test_can_list_saved_reports(): void
    {
        Sanctum::actingAs($this->admin);

        $this->createSavedReport(['name' => 'Report 1']);
        $this->createSavedReport(['name' => 'Report 2']);

        $response = $this->getJson('/api/v1/reports');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    '*' => ['id', 'name', 'data_source', 'is_shared', 'is_owner'],
                ],
            ])
            ->assertJsonCount(2, 'data');
    }

    // ==================== STORE TESTS ====================

    public function test_can_create_saved_report(): void
    {
        Sanctum::actingAs($this->admin);

        $reportData = [
            'name' => 'Inventory Summary',
            'description' => 'A summary of all inventory',
            'data_source' => 'products',
            'columns' => ['name', 'sku', 'stock'],
            'is_shared' => true,
        ];

        $response = $this->postJson('/api/v1/reports', $reportData);

        $response->assertStatus(201)
            ->assertJsonPath('message', 'Report created successfully')
            ->assertJsonPath('data.name', 'Inventory Summary');

        $this->assertDatabaseHas('saved_reports', [
            'name' => 'Inventory Summary',
            'organization_id' => $this->organization->id,
            'created_by' => $this->admin->id,
        ]);
    }

    // ==================== SHOW TESTS ====================

    public function test_can_view_saved_report(): void
    {
        Sanctum::actingAs($this->admin);

        $report = $this->createSavedReport(['name' => 'View Test Report']);

        $response = $this->getJson("/api/v1/reports/{$report->id}");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'report' => ['id', 'name', 'data_source', 'columns'],
                    'rows',
                    'total',
                ],
            ]);
    }

    // ==================== UPDATE TESTS ====================

    public function test_can_update_own_report(): void
    {
        Sanctum::actingAs($this->admin);

        $report = $this->createSavedReport(['name' => 'Original Name']);

        $response = $this->putJson("/api/v1/reports/{$report->id}", [
            'name' => 'Updated Name',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('message', 'Report updated successfully');

        $this->assertDatabaseHas('saved_reports', [
            'id' => $report->id,
            'name' => 'Updated Name',
        ]);
    }

    public function test_changing_the_data_source_needs_its_columns(): void
    {
        Sanctum::actingAs($this->admin);

        $report = $this->createSavedReport(['data_source' => 'products', 'columns' => ['name', 'sku', 'stock']]);

        // The product columns used to be kept under the new source, leaving
        // a report that could no longer run.
        $this->putJson("/api/v1/reports/{$report->id}", ['data_source' => 'orders'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('columns');

        $this->assertSame('products', $report->fresh()->data_source);

        $this->putJson("/api/v1/reports/{$report->id}", ['data_source' => 'orders', 'columns' => ['order_number', 'total']])
            ->assertOk();

        $this->assertSame(['order_number', 'total'], $report->fresh()->columns);
        $this->getJson("/api/v1/reports/{$report->id}")->assertOk();

        // Resending the current source (a full-body client) needs no columns.
        $this->putJson("/api/v1/reports/{$report->id}", ['name' => 'Renamed', 'data_source' => 'orders'])->assertOk();
        $this->assertSame(['order_number', 'total'], $report->fresh()->columns);
    }

    public function test_the_number_of_filters_and_columns_is_bounded(): void
    {
        Sanctum::actingAs($this->admin);

        // Each filter is a condition in the report query; no source has
        // anywhere near this many columns. Same caps as the report builder.
        $filters = array_fill(0, 51, ['field' => 'name', 'operator' => 'contains', 'value' => 'a']);
        $columns = array_fill(0, 101, 'name');
        $base = ['name' => 'Big', 'data_source' => 'products'];

        $this->postJson('/api/v1/reports', $base + ['columns' => ['name'], 'filters' => $filters])
            ->assertStatus(422)->assertJsonValidationErrors('filters');
        $this->postJson('/api/v1/reports', $base + ['columns' => $columns])
            ->assertStatus(422)->assertJsonValidationErrors('columns');

        $report = $this->createSavedReport();
        $this->putJson("/api/v1/reports/{$report->id}", ['filters' => $filters])
            ->assertStatus(422)->assertJsonValidationErrors('filters');
        $this->putJson("/api/v1/reports/{$report->id}", ['columns' => $columns])
            ->assertStatus(422)->assertJsonValidationErrors('columns');

        $this->postJson('/api/v1/reports', $base + ['columns' => ['name'], 'filters' => array_slice($filters, 0, 50)])
            ->assertStatus(201);
    }

    public function test_sending_null_clears_the_optional_report_fields(): void
    {
        Sanctum::actingAs($this->admin);

        $report = $this->createSavedReport([
            'description' => 'Weekly stock list',
            'filters' => [['field' => 'stock', 'operator' => 'lt', 'value' => '5']],
            'sort' => ['field' => 'name', 'direction' => 'asc'],
            'chart_type' => 'bar',
            'chart_field' => 'stock',
        ]);

        $this->putJson("/api/v1/reports/{$report->id}", [
            'description' => null,
            'filters' => null,
            'sort' => null,
            'chart_type' => null,
            'chart_field' => null,
        ])->assertOk();

        $report->refresh();
        $this->assertNull($report->description);
        $this->assertEmpty($report->filters);
        $this->assertEmpty($report->sort);
        $this->assertNull($report->chart_type);
        $this->assertNull($report->chart_field);
        $this->assertSame('Test Report', $report->name);
        $this->assertSame(['name', 'sku', 'stock'], $report->columns);
    }

    public function test_cannot_update_another_users_report(): void
    {
        Sanctum::actingAs($this->otherUser);

        $report = $this->createSavedReport([
            'name' => 'Admin Report',
            'created_by' => $this->admin->id,
        ]);

        $response = $this->putJson("/api/v1/reports/{$report->id}", [
            'name' => 'Hijacked Name',
        ]);

        $response->assertStatus(404);

        $this->assertDatabaseHas('saved_reports', [
            'id' => $report->id,
            'name' => 'Admin Report',
        ]);
    }

    // ==================== DELETE TESTS ====================

    public function test_can_delete_own_report(): void
    {
        Sanctum::actingAs($this->admin);

        $report = $this->createSavedReport();

        $response = $this->deleteJson("/api/v1/reports/{$report->id}");

        $response->assertStatus(200)
            ->assertJsonPath('message', 'Report deleted successfully');

        $this->assertDatabaseMissing('saved_reports', [
            'id' => $report->id,
        ]);
    }

    // ==================== EXPORT TESTS ====================

    public function test_can_export_report_as_csv(): void
    {
        Sanctum::actingAs($this->admin);

        $report = $this->createSavedReport(['name' => 'Export Test']);

        $response = $this->get("/api/v1/reports/{$report->id}/export");

        $response->assertStatus(200)
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }

    public function test_export_of_a_report_named_with_slashes_downloads_with_a_safe_filename(): void
    {
        Sanctum::actingAs($this->admin);
        $this->travelTo(now()->setDate(2026, 11, 15));

        $report = $this->createSavedReport(['name' => 'Q1/Q2 Stock\Levels']);

        $response = $this->get("/api/v1/reports/{$report->id}/export");

        $response->assertOk();
        $this->assertStringContainsString(
            'filename=q1q2_stocklevels_2026-11-15.csv',
            (string) $response->headers->get('Content-Disposition'),
        );
    }

    public function test_the_export_is_named_on_the_organizations_day(): void
    {
        // 08:00 on New Year's Day in Auckland is still New Year's Eve in UTC.
        $this->organization->update(['timezone' => 'Pacific/Auckland']);
        Sanctum::actingAs($this->admin);
        $this->travelTo(Carbon::parse('2026-12-31 19:00:00', 'UTC'));

        $report = $this->createSavedReport(['name' => 'Stock']);

        $this->assertStringContainsString(
            'filename=stock_2027-01-01.csv',
            (string) $this->get("/api/v1/reports/{$report->id}/export")->assertOk()->headers->get('Content-Disposition'),
        );
    }

    public function test_export_supports_xlsx_and_pdf(): void
    {
        Sanctum::actingAs($this->admin);

        Product::create([
            'organization_id' => $this->organization->id, 'name' => '=HYPERLINK("x")', 'sku' => 'API-X',
            'price' => 5, 'currency' => 'USD', 'stock' => 7,
        ]);
        $report = $this->createSavedReport(['name' => 'Export Test']);

        $xlsx = $this->get("/api/v1/reports/{$report->id}/export?format=xlsx");
        $xlsx->assertStatus(200)
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $path = tempnam(sys_get_temp_dir(), 'api').'.xlsx';
        file_put_contents($path, $xlsx->streamedContent());
        $sheet = IOFactory::load($path)->getActiveSheet();
        @unlink($path);
        $this->assertSame("'=HYPERLINK(\"x\")", $sheet->getCell('A2')->getValue());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('C2')->getDataType());

        $pdf = $this->get("/api/v1/reports/{$report->id}/export?format=pdf");
        $pdf->assertStatus(200)->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->streamedContent());
    }

    public function test_export_rejects_an_unknown_format(): void
    {
        Sanctum::actingAs($this->admin);

        $report = $this->createSavedReport();

        $this->getJson("/api/v1/reports/{$report->id}/export?format=html")
            ->assertStatus(422)
            ->assertJsonPath('error', 'invalid_format');
    }

    public function test_export_without_the_source_permission_is_forbidden_in_every_format(): void
    {
        $report = $this->createSavedReport(['is_shared' => true]);
        $viewer = User::create([
            'name' => 'Viewer', 'email' => 'viewer@test.com', 'password' => bcrypt('x'),
            'organization_id' => $this->organization->id, 'role' => 'viewer',
        ]);
        $role = Role::create(['name' => 'Reports only', 'slug' => 'reports-only', 'is_system' => false, 'permissions' => ['view_reports']]);
        $viewer->roles()->syncWithoutDetaching([$role->id]);
        Sanctum::actingAs($viewer);

        foreach (['csv', 'xlsx', 'pdf'] as $format) {
            $this->getJson("/api/v1/reports/{$report->id}/export?format={$format}")
                ->assertStatus(403)
                ->assertJsonPath('error', 'forbidden');
        }
    }

    // ==================== AUTH TESTS ====================

    public function test_unauthenticated_gets_401(): void
    {
        $response = $this->getJson('/api/v1/reports');

        $response->assertStatus(401);
    }
}
