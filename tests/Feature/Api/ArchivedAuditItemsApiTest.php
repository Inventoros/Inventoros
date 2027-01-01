<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\ProductVariant;
use App\Services\ProductLocationStockService;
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

    public function test_a_count_response_and_an_audit_name_an_archived_variant(): void
    {
        $this->setUpWarehouseAccess();
        $this->productA->update(['has_variants' => true]);
        $variant = ProductVariant::create([
            'organization_id' => $this->organization->id, 'product_id' => $this->productA->id,
            'sku' => 'SHIRT-BLUE', 'title' => 'Blue', 'option_values' => ['Color' => 'Blue'], 'stock' => 20, 'is_active' => true,
        ]);
        DB::transaction(fn () => app(ProductLocationStockService::class)->move($variant, $this->locationA->id, $this->locationB->id, 7));
        $audits = app(StockAuditService::class);
        $audit = $audits->create($this->organization->id, $this->admin, ['name' => 'Shirts', 'audit_type' => 'full', 'warehouse_location_id' => $this->locationB->id]);
        $audits->start($audit, $this->admin);
        $line = $audit->items()->where('product_variant_id', $variant->id)->sole();
        Sanctum::actingAs($this->admin, ['*']);

        $variant->delete();

        $this->postJson("/api/v1/stock-audits/{$audit->id}/items/{$line->id}/count", ['counted_quantity' => 7])
            ->assertOk()
            ->assertJsonPath('data.variant.sku', 'SHIRT-BLUE')
            ->assertJsonPath('data.location.name', 'Bravo Shelf');
        $items = collect($this->getJson("/api/v1/stock-audits/{$audit->id}")->assertOk()->json('data.items'));
        $this->assertSame('SHIRT-BLUE', $items->firstWhere('id', $line->id)['variant']['sku'] ?? null);
    }
}
