<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Domains\Stock\Services\StockAuditReadService;
use App\Models\Inventory\ProductLocationStock;
use App\Services\StockAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * A finished audit still names the products and locations it counted after
 * they were archived, as its count history already does.
 */
class ArchivedAuditHistoryTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
    }

    public function test_a_completed_audit_names_an_archived_product_and_location(): void
    {
        $audits = app(StockAuditService::class);
        $audit = $audits->create($this->organization->id, $this->admin, [
            'name' => 'Bravo count', 'audit_type' => 'spot', 'warehouse_location_id' => $this->locationB->id, 'product_ids' => [$this->productB->id],
        ]);
        $audits->start($audit, $this->admin);
        $line = $audit->items()->sole();
        $audits->recordCount($audit, $line, $this->admin, 50);
        $audits->complete($audit, $this->admin);

        $this->productB->delete();
        ProductLocationStock::where('location_id', $this->locationB->id)->delete();
        $this->productA->update(['location_id' => $this->locationA->id]);
        $this->locationB->delete();

        $this->actingAs($this->admin)->get(route('stock-audits.show', $audit))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('audit.items.0.product.name', 'Bravo Widget')
                ->where('audit.items.0.product.sku', 'BRAVO-1')
                ->where('audit.items.0.location.name', 'Bravo Shelf'));

        $this->actingAs($this->admin)->getJson(route('stock-audits.items.show', ['stockAudit' => $audit, 'item' => $line]))
            ->assertOk()
            ->assertJsonPath('data.product.name', 'Bravo Widget');
    }

    public function test_the_relation_list_plugins_eager_load_still_resolves(): void
    {
        $audit = app(StockAuditService::class)->create($this->organization->id, $this->admin, [
            'name' => 'Shelf count', 'audit_type' => 'spot', 'product_ids' => [$this->productA->id],
        ]);

        $line = $audit->items()->with(StockAuditReadService::RELATIONS)->sole();

        $this->assertSame('Alpha Widget', $line->product->name);
        $this->assertTrue($line->relationLoaded('location'));
        $this->assertTrue($line->relationLoaded('countedByUser'));
    }
}
