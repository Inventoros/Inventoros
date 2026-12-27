<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Stock\Models\ProductBatch;
use App\Domains\Stock\Models\ProductLocationStock;
use App\Domains\Stock\Models\ProductSerial;
use App\Domains\Stock\Models\VariantLocationStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

final class LookupTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_products_and_locations_resolve_through_the_core_scan_lookup(): void
    {
        $user = $this->workerFor('identify');

        $this->resolveCode($user, '0123456789012')->assertOk()->assertJsonPath('type', 'product')->assertJsonPath('product.id', $this->bolt->id);
        $this->resolveCode($user, 'bolt-1')->assertOk()->assertJsonPath('product.id', $this->bolt->id);
        $this->resolveCode($user, 'LOC:A-02')->assertOk()->assertJsonPath('type', 'location')->assertJsonPath('location.id', $this->binB->id);
        $this->resolveCode($user, 'NOPE')->assertNotFound()->assertJsonPath('found', false);
    }

    public function test_variants_batches_serials_and_documents_resolve(): void
    {
        $variant = ProductVariant::create([
            'organization_id' => $this->organization->id, 'product_id' => $this->bolt->id, 'sku' => 'BOLT-1-L', 'barcode' => 'VAR-777',
            'title' => 'Large', 'option_values' => ['Size' => 'L'], 'stock' => 2, 'is_active' => true,
        ]);
        ProductBatch::create(['organization_id' => $this->organization->id, 'product_id' => $this->bolt->id, 'batch_number' => 'LOT-42', 'quantity' => 5]);
        ProductSerial::create(['organization_id' => $this->organization->id, 'product_id' => $this->bolt->id, 'serial_number' => 'SN-9001', 'status' => 'in_stock']);
        $po = $this->sentPurchaseOrder([[$this->bolt, 1]]);
        $order = $this->order([[$this->bolt, 1]]);
        $audit = $this->auditInProgress([$this->bolt->id]);
        $user = $this->workerFor('identify', ['view_purchase_orders', 'view_orders', 'view_stock_audits']);

        $this->resolveCode($user, 'VAR-777')->assertJsonPath('variant.id', $variant->id)->assertJsonPath('product.id', $this->bolt->id);
        $this->resolveCode($user, 'LOT-42')->assertJsonPath('product.id', $this->bolt->id)->assertJsonPath('batch.batch_number', 'LOT-42');
        $this->resolveCode($user, 'SN-9001')->assertJsonPath('serial.status', 'in_stock');
        $this->resolveCode($user, $po->po_number)->assertJsonPath('type', 'purchase_order')->assertJsonPath('document.id', $po->id);
        $this->resolveCode($user, $order->order_number)->assertJsonPath('type', 'order')->assertJsonPath('document.id', $order->id);
        $this->resolveCode($user, $audit->audit_number)->assertJsonPath('type', 'stock_audit');
    }

    public function test_identify_shows_stock_per_location_the_user_may_see_and_logs_the_lookup(): void
    {
        ProductLocationStock::create([
            'organization_id' => $this->organization->id, 'product_id' => $this->bolt->id, 'location_id' => $this->annexBin->id, 'quantity' => 0,
        ]);
        $this->bolt->update(['stock' => 12]);
        ProductLocationStock::where('location_id', $this->annexBin->id)->update(['quantity' => 2]);

        $user = $this->restrictTo($this->workerFor('identify'), $this->main);
        $session = $this->sessionId($user, 'identify');

        $response = $this->resolveCode($user, 'BOLT-1', ['session_id' => $session])->assertOk();

        $this->assertSame([$this->binA->id], array_column($response->json('details.locations'), 'location_id'));
        $this->assertSame(1, Scan::where('scan_session_id', $session)->where('action', 'lookup')->count());
    }

    public function test_identify_does_not_call_stock_in_hidden_warehouses_unassigned(): void
    {
        ProductLocationStock::create([
            'organization_id' => $this->organization->id, 'product_id' => $this->bolt->id, 'location_id' => $this->annexBin->id, 'quantity' => 0,
        ]);
        $this->bolt->update(['stock' => 17]);
        ProductLocationStock::where('location_id', $this->annexBin->id)->update(['quantity' => 2]);

        $unrestricted = $this->workerFor('identify');
        $details = $this->resolveCode($unrestricted, 'BOLT-1', ['session_id' => $this->sessionId($unrestricted, 'identify')])->assertOk()->json('details');

        $this->assertSame(12, array_sum(array_column($details['locations'], 'quantity')));
        $this->assertSame(0, $details['other_warehouses']);
        $this->assertSame(5, $details['unassigned']);

        // Restricting comes second: it applies to the whole organization.
        $restricted = $this->restrictTo($this->workerFor('identify'), $this->main);
        $details = $this->resolveCode($restricted, 'BOLT-1', ['session_id' => $this->sessionId($restricted, 'identify')])->assertOk()->json('details');

        $this->assertSame(10, array_sum(array_column($details['locations'], 'quantity')));
        $this->assertSame(2, $details['other_warehouses']);
        $this->assertSame(5, $details['unassigned']);
    }

    public function test_identify_shows_a_variant_by_its_own_bins_and_stock(): void
    {
        $variant = ProductVariant::create([
            'organization_id' => $this->organization->id, 'product_id' => $this->bolt->id, 'sku' => 'BOLT-1-L', 'barcode' => 'VAR-777',
            'title' => 'Large', 'option_values' => ['Size' => 'L'], 'stock' => 9, 'is_active' => true,
        ]);
        foreach ([[$this->binA, 4], [$this->annexBin, 3]] as [$bin, $quantity]) {
            VariantLocationStock::updateOrCreate(
                ['product_variant_id' => $variant->id, 'location_id' => $bin->id],
                ['organization_id' => $this->organization->id, 'quantity' => $quantity],
            );
        }

        $unrestricted = $this->workerFor('identify');
        $details = $this->resolveCode($unrestricted, 'VAR-777', ['session_id' => $this->sessionId($unrestricted, 'identify')])->assertOk()->json('details');

        $this->assertSame([4, 3], array_column($details['locations'], 'quantity'));
        $this->assertSame(0, $details['other_warehouses']);
        $this->assertSame(2, $details['unassigned']);

        // Restricting comes second: it applies to the whole organization.
        $restricted = $this->restrictTo($this->workerFor('identify'), $this->main);
        $details = $this->resolveCode($restricted, 'VAR-777', ['session_id' => $this->sessionId($restricted, 'identify')])->assertOk()->json('details');

        $this->assertSame([$this->binA->id], array_column($details['locations'], 'location_id'));
        $this->assertSame([4], array_column($details['locations'], 'quantity'));
        $this->assertSame(3, $details['other_warehouses']);
        $this->assertSame(2, $details['unassigned']);
    }

    public function test_identify_counts_hidden_stock_for_a_user_with_no_visible_bin(): void
    {
        $user = $this->restrictTo($this->workerFor('identify'), $this->annex);

        $details = $this->resolveCode($user, 'BOLT-1', ['session_id' => $this->sessionId($user, 'identify')])->assertOk()->json('details');

        $this->assertSame([], $details['locations']);
        $this->assertSame(10, $details['other_warehouses']);
    }

    public function test_locate_lists_bin_contents_only_in_the_users_warehouses(): void
    {
        $user = $this->restrictTo($this->workerFor('locate'), $this->main);
        $session = $this->sessionId($user, 'locate');

        $this->resolveCode($user, 'A-01', ['session_id' => $session])
            ->assertOk()
            ->assertJsonPath('contents.items.0.sku', 'BOLT-1')
            ->assertJsonPath('contents.total', 10);

        // A bin in a warehouse the user can't access answers like an unknown code.
        $this->resolveCode($user, 'X-01', ['session_id' => $session])->assertNotFound();
    }

    public function test_hidden_warehouse_locations_are_unknown_codes_when_identifying(): void
    {
        $user = $this->restrictTo($this->workerFor('identify', ['transfer_stock']), $this->main);
        $session = $this->sessionId($user, 'identify');

        $this->resolveCode($user, 'X-01', ['session_id' => $session])->assertNotFound()->assertJsonPath('found', false);
        $this->resolveCode($user, 'LOC:X-01')->assertNotFound();
        $this->resolveCode($user, 'A-01', ['session_id' => $session])->assertOk()->assertJsonPath('location.id', $this->binA->id);
    }

    public function test_hidden_warehouse_locations_resolve_as_move_destinations(): void
    {
        $user = $this->restrictTo($this->workerFor('move'), $this->main);
        $session = $this->sessionId($user, 'move');

        $this->resolveCode($user, 'X-01', ['session_id' => $session])
            ->assertOk()
            ->assertJsonPath('type', 'location')
            ->assertJsonPath('location.id', $this->annexBin->id);
    }

    public function test_purchase_orders_need_a_purchase_order_permission(): void
    {
        $po = $this->sentPurchaseOrder([[$this->bolt, 1]]);

        $this->resolveCode($this->workerFor('identify'), $po->po_number)->assertNotFound();
        $this->resolveCode($this->workerFor('identify', ['view_purchase_orders']), $po->po_number)->assertJsonPath('type', 'purchase_order');
        $this->resolveCode($this->workerFor('identify', ['receive_purchase_orders']), $po->po_number)->assertJsonPath('document.id', $po->id);
    }

    public function test_orders_need_view_orders(): void
    {
        $order = $this->order([[$this->bolt, 1]]);

        $this->resolveCode($this->workerFor('identify', ['view_shipments']), $order->order_number)->assertNotFound();
        $this->resolveCode($this->workerFor('identify', ['view_orders']), $order->order_number)->assertJsonPath('document.id', $order->id);
    }

    public function test_shipments_need_view_shipments(): void
    {
        $order = $this->order([[$this->bolt, 1]]);
        $shipment = Shipment::create([
            'organization_id' => $this->organization->id, 'order_id' => $order->id, 'carrier' => 'manual',
            'status' => 'pending', 'tracking_number' => 'TRK-LOOKUP-1',
        ]);

        $this->resolveCode($this->workerFor('identify', ['view_orders']), 'TRK-LOOKUP-1')->assertNotFound();
        $this->resolveCode($this->workerFor('identify', ['view_orders']), 'SHP:'.$shipment->id)->assertNotFound();
        $this->resolveCode($this->workerFor('identify', ['view_shipments']), 'TRK-LOOKUP-1')->assertJsonPath('type', 'shipment')->assertJsonPath('document.id', $shipment->id);
    }

    public function test_stock_audits_need_a_stock_audit_permission(): void
    {
        $audit = $this->auditInProgress([$this->bolt->id]);

        $this->resolveCode($this->workerFor('identify', ['view_orders']), $audit->audit_number)->assertNotFound();
        $this->resolveCode($this->workerFor('identify', ['view_stock_audits']), $audit->audit_number)->assertJsonPath('type', 'stock_audit');
        $this->resolveCode($this->workerFor('identify', ['manage_stock_audits']), $audit->audit_number)->assertJsonPath('document.id', $audit->id);
    }

    public function test_documents_in_warehouses_the_user_cannot_access_are_unknown_codes(): void
    {
        $hidden = $this->order([[$this->bolt, 1]]);
        $hidden->forceFill(['warehouse_id' => $this->annex->id])->save();
        $visible = $this->order([[$this->bolt, 1]]);
        $visible->forceFill(['warehouse_id' => $this->main->id])->save();
        $hiddenAudit = $this->auditInProgress([$this->bolt->id], $this->annexBin);

        $user = $this->restrictTo($this->workerFor('pick', ['manage_stock_audits']), $this->main);

        $this->resolveCode($user, $hidden->order_number, ['expect' => 'order'])->assertNotFound();
        $this->resolveCode($user, $hidden->order_number)->assertNotFound();
        $this->resolveCode($user, $hiddenAudit->audit_number, ['expect' => 'stock_audit'])->assertNotFound();
        $this->resolveCode($user, $visible->order_number, ['expect' => 'order'])->assertJsonPath('document.id', $visible->id);
    }

    public function test_documents_with_no_warehouse_are_unknown_codes_to_restricted_users(): void
    {
        $order = $this->order([[$this->bolt, 1]]);
        $order->forceFill(['warehouse_id' => null])->save();
        $shipment = Shipment::create([
            'organization_id' => $this->organization->id, 'order_id' => $order->id, 'carrier' => 'manual',
            'status' => 'pending', 'tracking_number' => 'TRK-NOWH-1',
        ]);

        $unrestricted = $this->workerFor('verify', ['view_shipments']);
        $this->resolveCode($unrestricted, $order->order_number, ['expect' => 'order'])->assertJsonPath('document.id', $order->id);
        $this->resolveCode($unrestricted, 'SHP:'.$shipment->id, ['expect' => 'shipment'])->assertJsonPath('document.id', $shipment->id);
        $this->resolveCode($unrestricted, 'TRK-NOWH-1')->assertJsonPath('type', 'shipment')->assertJsonPath('document.id', $shipment->id);

        // A restricted user gets the same answer as for a document in another warehouse.
        $restricted = $this->restrictTo($this->workerFor('verify', ['view_shipments']), $this->main);

        $this->resolveCode($restricted, $order->order_number, ['expect' => 'order'])->assertNotFound();
        $this->resolveCode($restricted, $order->order_number)->assertNotFound();
        $this->resolveCode($restricted, 'SHP:'.$shipment->id, ['expect' => 'shipment'])->assertNotFound();
        $this->resolveCode($restricted, 'TRK-NOWH-1')->assertNotFound();
    }

    public function test_a_forbidden_expected_document_does_not_hide_a_product_with_the_same_code(): void
    {
        $order = $this->order([[$this->bolt, 1]]);
        $same = $this->product($order->order_number, 'Same code', 3);

        $this->resolveCode($this->workerFor('identify'), $order->order_number, ['expect' => 'order'])
            ->assertOk()
            ->assertJsonPath('type', 'product')
            ->assertJsonPath('product.id', $same->id);

        $this->resolveCode($this->workerFor('identify', ['view_orders']), $order->order_number, ['expect' => 'order'])
            ->assertJsonPath('type', 'order');
    }

    public function test_another_organizations_codes_never_resolve(): void
    {
        $other = $this->makeOrganization('Globex');
        $theirBin = $this->location('G-01', null, $other);
        $this->product('THEIRS-1', 'Theirs', 5, $theirBin, '999000111', $other);

        $user = $this->workerFor('identify');
        $this->resolveCode($user, 'THEIRS-1')->assertNotFound();
        $this->resolveCode($user, '999000111')->assertNotFound();
        $this->resolveCode($user, 'G-01')->assertNotFound();
    }

    public function test_resolving_needs_view_products(): void
    {
        $this->resolveCode($this->member, 'BOLT-1')->assertForbidden();
        $this->resolveCode($this->worker(['manage_stock']), 'BOLT-1')->assertForbidden();
        $this->resolveCode($this->worker(['view_products']), 'BOLT-1')->assertOk();
    }

    public function test_guests_are_refused(): void
    {
        $this->postJson('/scan/resolve', ['code' => 'BOLT-1'])->assertUnauthorized();
        $this->postJson('/scan/sessions', ['workflow' => 'identify'])->assertUnauthorized();
    }
}
