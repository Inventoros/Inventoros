<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\DataExport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * A saved export needs the same view permission to download as it needed to
 * create: products need view_products, orders and order lines view_orders,
 * users view_users. Losing that permission after exporting closes the file.
 */
final class ExportDownloadViewPermissionTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        Storage::fake('local');
        $this->org = $this->makeOrganization('Acme');
    }

    private function export(User $owner, string $type): DataExport
    {
        $path = "exports/{$this->org->id}/{$type}.xlsx";
        Storage::disk('local')->put($path, 'fake-xlsx-bytes');

        return DataExport::create([
            'organization_id' => $this->org->id, 'user_id' => $owner->id, 'type' => $type,
            'filename' => "{$type}.xlsx", 'disk' => 'local', 'path' => $path,
            'status' => 'completed', 'completed_at' => now(),
        ]);
    }

    public function test_a_saved_export_needs_the_view_permission_of_its_data(): void
    {
        $exporter = $this->makeMember($this->org, ['export_data']);

        foreach (['products', 'orders', 'order_lines', 'users'] as $type) {
            $this->actingAs($exporter)
                ->get(route('import-export.download', $this->export($exporter, $type)))
                ->assertForbidden();
        }
    }

    public function test_the_matching_view_permission_downloads_it(): void
    {
        foreach (['products' => 'view_products', 'orders' => 'view_orders', 'order_lines' => 'view_orders', 'users' => 'view_users'] as $type => $permission) {
            $exporter = $this->makeMember($this->org, ['export_data', $permission]);

            $this->actingAs($exporter)
                ->get(route('import-export.download', $this->export($exporter, $type)))
                ->assertOk()
                ->assertDownload("{$type}.xlsx");
        }
    }
}
