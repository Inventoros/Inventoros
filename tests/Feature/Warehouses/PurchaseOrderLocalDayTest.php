<?php

declare(strict_types=1);

namespace Tests\Feature\Warehouses;

use App\Models\Inventory\ProductVariant;
use App\Models\Inventory\Supplier;
use App\Models\Inventory\VariantLocationStock;
use App\Models\Purchasing\PurchaseOrder;
use App\Services\ReorderService;
use App\Services\VariantReplenishmentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Purchase order dates are calendar days in the organization's time zone.
 * At 7:30 pm in Los Angeles it is already the next day in UTC; a receipt or
 * a generated order then must still carry the Los Angeles date.
 */
final class PurchaseOrderLocalDayTest extends TestCase
{
    use RefreshDatabase, WarehouseAccessFixture;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Mail::fake();
        Notification::fake();
        $this->setUpWarehouseAccess();
        $this->organization->update(['timezone' => 'America/Los_Angeles']);
        $this->admin->refresh();
        $this->actingAs($this->admin);
        $this->supplier = Supplier::create(['organization_id' => $this->organization->id,
            'name' => 'Local supplier', 'currency' => 'USD', 'is_active' => true]);

        // 2026-12-28 03:30 UTC.
        $this->travelTo(CarbonImmutable::parse('2026-12-27 19:30:00', 'America/Los_Angeles'));
    }

    public function test_a_purchase_order_received_in_the_evening_is_dated_that_day(): void
    {
        $po = PurchaseOrder::create([
            'organization_id' => $this->organization->id, 'supplier_id' => $this->supplier->id,
            'po_number' => PurchaseOrder::generatePONumber($this->organization->id),
            'status' => PurchaseOrder::STATUS_SENT, 'currency' => 'USD', 'order_date' => '2026-12-20',
            'subtotal' => 20, 'tax' => 0, 'shipping' => 0, 'total' => 20,
        ]);
        $line = $po->items()->create([
            'product_id' => $this->productA->id, 'product_name' => $this->productA->name, 'sku' => $this->productA->sku,
            'quantity_ordered' => 2, 'quantity_received' => 0, 'unit_cost' => '10.00', 'subtotal' => 20, 'tax' => 0, 'total' => 20,
        ]);

        $line->receive(2, $this->locationA->id);

        $po->refresh();
        $this->assertSame(PurchaseOrder::STATUS_RECEIVED, $po->status);
        $this->assertSame('2026-12-27', $po->received_date->toDateString());
    }

    public function test_a_reorder_drafted_in_the_evening_is_dated_that_day(): void
    {
        $this->productA->suppliers()->attach($this->supplier, ['is_primary' => true, 'cost_price' => '4.00']);
        $this->productA->update(['stock' => 1, 'min_stock' => 10, 'reorder_point' => 10, 'reorder_quantity' => 20]);
        $product = $this->productA->fresh()->load(ReorderService::primarySupplierEagerLoad());

        $po = app(ReorderService::class)->createDraftPurchaseOrder(
            $this->organization->id, $this->supplier->id, [$product], $this->admin->id,
            'Reorder', 'quick_reorder', 'Quick reorder',
        );

        $this->assertSame('2026-12-27', $po->fresh()->order_date->toDateString());
    }

    public function test_a_variant_replenishment_drafted_in_the_evening_is_dated_that_day(): void
    {
        $this->productA->update(['has_variants' => true]);
        $variant = ProductVariant::create(['organization_id' => $this->organization->id,
            'product_id' => $this->productA->id, 'sku' => 'ALPHA-RED', 'title' => 'Red', 'option_values' => [], 'stock' => 2, 'is_active' => true]);
        VariantLocationStock::updateOrCreate(['organization_id' => $this->organization->id,
            'product_variant_id' => $variant->id, 'location_id' => $this->locationB->id], ['quantity' => 2]);
        $service = app(VariantReplenishmentService::class);
        $policy = $service->save($this->admin, ['product_variant_id' => $variant->id, 'warehouse_id' => $this->warehouseB->id,
            'location_id' => $this->locationB->id, 'supplier_id' => $this->supplier->id, 'reorder_point' => 5,
            'target_stock' => 10, 'minimum_order_quantity' => 1, 'unit_cost' => '2.50', 'currency' => 'USD']);

        $po = $service->createDraft($this->admin, $policy);

        $this->assertNotNull($po);
        $this->assertSame('2026-12-27', $po->fresh()->order_date->toDateString());
    }

    public function test_an_organization_in_utc_keeps_the_utc_day(): void
    {
        $this->organization->update(['timezone' => 'UTC']);
        $this->productA->suppliers()->attach($this->supplier, ['is_primary' => true, 'cost_price' => '4.00']);
        $this->productA->update(['stock' => 1, 'min_stock' => 10, 'reorder_point' => 10, 'reorder_quantity' => 20]);
        $product = $this->productA->fresh()->load(ReorderService::primarySupplierEagerLoad());

        $po = app(ReorderService::class)->createDraftPurchaseOrder(
            $this->organization->id, $this->supplier->id, [$product], $this->admin->id,
            'Reorder', 'quick_reorder', 'Quick reorder',
        );

        $this->assertSame('2026-12-28', $po->fresh()->order_date->toDateString());
    }
}
