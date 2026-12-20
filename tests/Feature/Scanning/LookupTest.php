<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Stock\Models\ProductBatch;
use App\Domains\Stock\Models\ProductLocationStock;
use App\Domains\Stock\Models\ProductSerial;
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
        $user = $this->workerFor('identify');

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

    public function test_locate_lists_bin_contents_only_in_the_users_warehouses(): void
    {
        $user = $this->restrictTo($this->workerFor('locate'), $this->main);
        $session = $this->sessionId($user, 'locate');

        $this->resolveCode($user, 'A-01', ['session_id' => $session])
            ->assertOk()
            ->assertJsonPath('contents.items.0.sku', 'BOLT-1')
            ->assertJsonPath('contents.total', 10);

        $this->resolveCode($user, 'X-01', ['session_id' => $session])->assertForbidden();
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
