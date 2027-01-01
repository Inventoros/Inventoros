<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Inventory\ProductLocationStock;
use App\Services\StockAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * A finished audit read over REST still names the products and locations it
 * counted after they were archived, as the web page does.
 */
class ArchivedAuditItemsApiTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    public function test_an_audit_names_an_archived_product_and_location(): void
    {
        $this->setUpWarehouseAccess();
        $audits = app(StockAuditService::class);
        $audit = $audits->create($this->organization->id, $this->admin, [
            'name' => 'Bravo count', 'audit_type' => 'spot', 'warehouse_location_id' => $this->locationB->id, 'product_ids' => [$this->productB->id],
        ]);
        $audits->start($audit, $this->admin);
        $audits->recordCount($audit, $audit->items()->sole(), $this->admin, 50);
        $audits->complete($audit, $this->admin);

        $this->productB->delete();
        ProductLocationStock::where('location_id', $this->locationB->id)->delete();
        $this->productA->update(['location_id' => $this->locationA->id]);
        $this->locationB->delete();

        Sanctum::actingAs($this->admin, ['*']);

        $this->getJson("/api/v1/stock-audits/{$audit->id}")
            ->assertOk()
            ->assertJsonPath('data.items.0.product.name', 'Bravo Widget')
            ->assertJsonPath('data.items.0.product.sku', 'BRAVO-1')
            ->assertJsonPath('data.items.0.location.name', 'Bravo Shelf');
    }

    public function test_audit_lines_read_only_the_counter_and_location_columns_they_show(): void
    {
        $this->setUpWarehouseAccess();
        $audits = app(StockAuditService::class);
        $audit = $audits->create($this->organization->id, $this->admin, [
            'name' => 'Bravo count', 'audit_type' => 'spot', 'warehouse_location_id' => $this->locationB->id, 'product_ids' => [$this->productB->id],
        ]);
        $audits->start($audit, $this->admin);
        $audits->recordCount($audit, $audit->items()->sole(), $this->admin, 50);
        Sanctum::actingAs($this->admin, ['*']);

        DB::enableQueryLog();
        $this->getJson("/api/v1/stock-audits/{$audit->id}")
            ->assertOk()
            ->assertJsonPath('data.items.0.counted_by_user.name', $this->admin->name)
            ->assertJsonPath('data.items.0.location.code', $this->locationB->code);
        $wide = collect(DB::getQueryLog())->pluck('query')
            ->filter(fn (string $sql) => preg_match('/select \* from ["`]?(users|product_locations)["`]? where ["`]?\1["`]?\.["`]?id["`]? in/i', $sql));

        // The password hash and two-factor secrets have no business in an audit line.
        $this->assertSame([], $wide->values()->all());
    }
}
