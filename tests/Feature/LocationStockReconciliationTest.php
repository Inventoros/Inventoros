<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductLocationStock;
use App\Services\LocationStockReconciliationService;
use App\Services\ProductLocationStockService;
use App\Services\StockReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The detection net for per-location drift: SUM(bins) should never exceed
 * products.stock, and reconcile() brings the bins back in line without
 * touching the total.
 */
class LocationStockReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private ProductLocation $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::create([
            'name' => 'Recon Org', 'email' => 'r@org.com', 'currency' => 'USD', 'timezone' => 'UTC',
        ]);
        $this->location = ProductLocation::create([
            'organization_id' => $this->org->id, 'name' => 'A', 'code' => 'A', 'is_active' => true,
        ]);
    }

    private function product(string $sku, int $stock, ?int $binned): Product
    {
        $product = Product::create([
            'organization_id' => $this->org->id, 'sku' => $sku, 'name' => $sku,
            'price' => 10, 'currency' => 'USD', 'stock' => $stock, 'min_stock' => 0,
            'location_id' => $this->location->id, 'is_active' => true,
        ]);
        if ($binned !== null) {
            ProductLocationStock::create([
                'organization_id' => $this->org->id, 'product_id' => $product->id,
                'location_id' => $this->location->id, 'quantity' => $binned,
            ]);
        }

        return $product;
    }

    private function binTotal(Product $product): int
    {
        return (int) ProductLocationStock::where('product_id', $product->id)->sum('quantity');
    }

    public function test_reports_over_claim_and_unassigned_but_not_in_sync_or_unbinned(): void
    {
        $overClaim = $this->product('OVER', 10, 15);  // bins claim 5 more than exist
        $unassigned = $this->product('UNDER', 10, 6);  // 4 units not yet binned
        $this->product('SYNC', 10, 10);               // in sync — excluded
        $this->product('NOBIN', 10, null);            // no bins — excluded

        $rows = app(LocationStockReconciliationService::class)
            ->discrepancies($this->org->id)
            ->keyBy(fn (array $r) => $r['product']->id);

        $this->assertCount(2, $rows);
        $this->assertSame(-5, $rows[$overClaim->id]['difference']);
        $this->assertSame(15, $rows[$overClaim->id]['binned_total']);
        $this->assertSame(4, $rows[$unassigned->id]['difference']);
    }

    public function test_reconcile_brings_bins_to_stock_without_changing_the_total(): void
    {
        $overClaim = $this->product('OVER', 10, 15);
        $unassigned = $this->product('UNDER', 10, 6);

        $fixed = app(LocationStockReconciliationService::class)->reconcile($this->org->id);

        $this->assertSame(2, $fixed);
        // Bins now sum to stock; the total itself is untouched.
        $this->assertSame(10, $this->binTotal($overClaim));
        $this->assertSame(10, (int) $overClaim->fresh()->stock);
        $this->assertSame(10, $this->binTotal($unassigned));
        $this->assertSame(10, (int) $unassigned->fresh()->stock);

        // Idempotent.
        $this->assertSame(0, app(LocationStockReconciliationService::class)->reconcile($this->org->id));
    }

    public function test_command_reports_without_fix_then_corrects(): void
    {
        $product = $this->product('OVER', 10, 15);

        $this->artisan('inventory:reconcile-location-stock')
            ->expectsOutputToContain('1 product(s) drifted')
            ->assertExitCode(0);
        $this->assertSame(15, $this->binTotal($product)); // report-only left it alone

        $this->artisan('inventory:reconcile-location-stock --fix')
            ->assertExitCode(0);
        $this->assertSame(10, $this->binTotal($product));
    }

    public function test_a_product_with_no_primary_location_is_reported_as_skipped(): void
    {
        $product = $this->product('NOHOME', 12, 5);
        Product::whereKey($product->id)->update(['location_id' => null]);
        $service = app(LocationStockReconciliationService::class);

        $skipped = [];
        $this->assertSame(0, $service->reconcile($this->org->id, $skipped));

        $this->assertCount(1, $skipped);
        $this->assertSame($product->id, $skipped[0]['product']->id);
        $this->assertSame('no primary location', $skipped[0]['reason']);
        // Nothing was placed anywhere, so the drift is still reported.
        $this->assertSame(5, $this->binTotal($product));
        $this->assertSame(7, $service->discrepancies($this->org->id)->first()['difference']);
    }

    public function test_a_failing_product_is_reported_and_the_run_continues(): void
    {
        $other = Organization::create([
            'name' => 'Other Org', 'email' => 'o@org.com', 'currency' => 'USD', 'timezone' => 'UTC',
        ]);
        $foreign = ProductLocation::create([
            'organization_id' => $other->id, 'name' => 'F', 'code' => 'F', 'is_active' => true,
        ]);
        $broken = $this->product('BROKEN', 12, 5);
        Product::whereKey($broken->id)->update(['location_id' => $foreign->id]);
        $healthy = $this->product('UNDER', 10, 6);

        $skipped = [];
        $fixed = app(LocationStockReconciliationService::class)->reconcile($this->org->id, $skipped);

        $this->assertSame(1, $fixed);
        $this->assertSame(10, $this->binTotal($healthy));
        $this->assertSame(5, $this->binTotal($broken));
        $this->assertCount(1, $skipped);
        $this->assertSame($broken->id, $skipped[0]['product']->id);
        $this->assertStringContainsString('ProductLocation', $skipped[0]['reason']);
    }

    public function test_command_names_skipped_products_and_how_to_resolve_them(): void
    {
        $product = $this->product('NOHOME', 12, 5);
        Product::whereKey($product->id)->update(['location_id' => null]);

        $this->artisan('inventory:reconcile-location-stock --fix')
            ->expectsOutputToContain('Skipped NOHOME: no primary location')
            ->expectsOutputToContain('Set a usable primary location on the product, then re-run.')
            ->expectsOutputToContain('Reconciled 0 product(s)')
            ->assertExitCode(0);
    }

    public function test_an_over_claim_with_no_units_to_drain_is_not_counted_as_fixed(): void
    {
        $product = $this->product('NEG', 10, 0);
        Product::whereKey($product->id)->update(['stock' => -2]);

        $skipped = [];
        $this->assertSame(0, app(LocationStockReconciliationService::class)->reconcile($this->org->id, $skipped));

        $this->assertSame('no bin units to remove', $skipped[0]['reason']);
    }

    public function test_command_gives_the_primary_location_hint_only_when_it_applies(): void
    {
        $product = $this->product('NEG', 10, 0);
        Product::whereKey($product->id)->update(['stock' => -2]);

        $this->artisan('inventory:reconcile-location-stock --fix')
            ->expectsOutputToContain('Skipped NEG: no bin units to remove')
            ->doesntExpectOutputToContain('primary location')
            ->assertExitCode(0);
    }

    public function test_command_gives_the_primary_location_hint_when_a_product_fails(): void
    {
        $other = Organization::create([
            'name' => 'Other Org', 'email' => 'o@org.com', 'currency' => 'USD', 'timezone' => 'UTC',
        ]);
        $foreign = ProductLocation::create([
            'organization_id' => $other->id, 'name' => 'F', 'code' => 'F', 'is_active' => true,
        ]);
        $broken = $this->product('BROKEN', 12, 5);
        Product::whereKey($broken->id)->update(['location_id' => $foreign->id]);

        $this->artisan('inventory:reconcile-location-stock --fix')
            ->expectsOutputToContain('Skipped BROKEN:')
            ->expectsOutputToContain('Set a usable primary location on the product, then re-run.')
            ->assertExitCode(0);
    }

    public function test_receive_counted_returns_the_quantity_booked(): void
    {
        $bins = app(ProductLocationStockService::class);
        $product = $this->product('BOOK', 10, 6);

        $this->assertSame(4, $bins->receiveCounted($product, 4));
        $this->assertSame(0, $bins->receiveCounted($product, 0));

        Product::whereKey($product->id)->update(['location_id' => null]);
        $this->assertSame(0, $bins->receiveCounted($product->fresh(), 4));
    }

    public function test_reconcile_drains_an_over_claim_that_reaches_reserved_units(): void
    {
        $product = $this->product('HELD', 10, 10);
        app(StockReservationService::class)->reserve($product, null, 5, 'booking', 'Z', $this->location->id);
        // The total was corrected without the bins.
        Product::whereKey($product->id)->update(['stock' => 2]);

        app(LocationStockReconciliationService::class)->reconcile($this->org->id);

        $this->assertSame(2, $this->binTotal($product));
        $this->assertSame(2, (int) $product->fresh()->stock);
        $this->assertCount(0, app(LocationStockReconciliationService::class)->discrepancies($this->org->id));
    }
}
