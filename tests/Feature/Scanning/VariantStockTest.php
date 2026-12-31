<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Models\StockTransfer;
use App\Domains\Stock\Models\StockTransferItem;
use App\Domains\Stock\Models\VariantLocationStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

/**
 * Variants keep their own stock in each bin, so the station moves, adjusts
 * and blind-receives them per location, with the same warehouse rule as the
 * stock transfer and adjustment screens.
 */
final class VariantStockTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    private Product $shirt;

    private ProductVariant $large;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();

        $this->shirt = $this->product('SHIRT-1', 'Shirt', 0, $this->binA);
        $this->large = $this->variantOf($this->shirt, 'SHIRT-1-L', 5, [$this->binA->id => 5]);
    }

    /**
     * @param  array<int, int>  $bins  location id => quantity
     */
    private function variantOf(Product $product, string $sku, int $stock, array $bins): ProductVariant
    {
        $product->forceFill(['has_variants' => true])->save();

        $variant = ProductVariant::create([
            'organization_id' => $this->organization->id,
            'product_id' => $product->id,
            'sku' => $sku,
            'title' => 'Large',
            'option_values' => ['size' => 'L'],
            'price' => 10,
            'stock' => $stock,
            'is_active' => true,
        ]);

        VariantLocationStock::where('product_variant_id', $variant->id)->delete();
        foreach ($bins as $locationId => $quantity) {
            VariantLocationStock::create([
                'organization_id' => $this->organization->id,
                'product_variant_id' => $variant->id,
                'location_id' => $locationId,
                'quantity' => $quantity,
            ]);
        }

        return $variant;
    }

    private function variantBin(ProductVariant $variant, ProductLocation $location): int
    {
        return (int) (VariantLocationStock::query()
            ->where('product_variant_id', $variant->id)
            ->where('location_id', $location->id)
            ->value('quantity') ?? 0);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function variantMove(ProductLocation $from, ProductLocation $to, int $quantity, array $extra = []): array
    {
        return array_merge([
            'product_id' => $this->shirt->id, 'variant_id' => $this->large->id,
            'location_id' => $from->id, 'to_location_id' => $to->id, 'quantity' => $quantity,
        ], $extra);
    }

    // ---------- move ----------

    public function test_a_variant_moves_between_its_own_bins_and_undo_moves_it_back(): void
    {
        $user = $this->workerFor('move');
        $session = $this->sessionId($user, 'move');

        $scanId = $this->scan($user, $session, $this->variantMove($this->binA, $this->binB, 2))
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'applied')
            ->json('scan.id');

        $this->assertSame(3, $this->variantBin($this->large, $this->binA));
        $this->assertSame(2, $this->variantBin($this->large, $this->binB));
        $this->assertSame(5, (int) $this->large->fresh()->stock, 'a move never changes the total');
        $this->assertSame(0, $this->binQuantity($this->shirt, $this->binA), 'the parent product bins are not touched');
        $this->assertSame(0, $this->binQuantity($this->shirt, $this->binB));

        $this->assertSame($this->large->id, (int) StockTransferItem::sole()->product_variant_id);
        $scan = Scan::findOrFail($scanId);
        $this->assertSame($this->large->id, (int) $scan->product_variant_id);
        $this->assertStringStartsWith('Moved 2 x SHIRT-1-L Large from A-01 to A-02', $scan->message);

        $this->undo($user, $scanId)->assertOk()->assertJsonPath('scan.outcome', 'applied');

        $this->assertSame(5, $this->variantBin($this->large, $this->binA));
        $this->assertSame(0, $this->variantBin($this->large, $this->binB));
        $this->assertSame(0, $this->binQuantity($this->shirt, $this->binA));
        $this->assertSame(0, $this->binQuantity($this->shirt, $this->binB));
        $this->assertSame(
            [$this->large->id, $this->large->id],
            StockTransferItem::orderBy('id')->pluck('product_variant_id')->map(fn ($id) => (int) $id)->all(),
        );
    }

    public function test_a_variant_with_no_bins_yet_is_seeded_at_its_products_location_before_it_moves(): void
    {
        $medium = $this->variantOf($this->shirt, 'SHIRT-1-M', 4, []);

        $user = $this->workerFor('move');
        $session = $this->sessionId($user, 'move');

        $this->scan($user, $session, $this->variantMove($this->binA, $this->binB, 1, ['variant_id' => $medium->id]))
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'applied');

        $this->assertSame(3, $this->variantBin($medium, $this->binA));
        $this->assertSame(1, $this->variantBin($medium, $this->binB));
        $this->assertSame(4, (int) $medium->fresh()->stock);
    }

    public function test_approving_a_held_variant_move_books_the_variant_and_undo_moves_the_variant_back(): void
    {
        $this->approvals(['stock_transfers_enabled' => true]);
        $approver = $this->worker(['view_products', 'transfer_stock', 'approve_stock_transfers']);

        $user = $this->workerFor('move');
        $session = $this->sessionId($user, 'move');

        $scanId = $this->scan($user, $session, $this->variantMove($this->binA, $this->binB, 2))
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'held')
            ->json('scan.id');
        $this->assertSame(5, $this->variantBin($this->large, $this->binA));

        $this->actingAs($approver);
        app(ApprovalService::class)->approve($approver, ApprovalService::STOCK_TRANSFER, StockTransfer::sole()->id);
        $this->app['auth']->forgetGuards();

        $this->assertSame(3, $this->variantBin($this->large, $this->binA));
        $this->assertSame(2, $this->variantBin($this->large, $this->binB));

        // Approved since the scan: undo moves it back (held again for approval).
        $this->undo($user, $scanId)->assertOk()->assertJsonPath('scan.outcome', 'held');
        $back = StockTransfer::latest('id')->first();
        $this->assertSame($this->binB->id, (int) $back->from_location_id);
        $this->assertSame($this->large->id, (int) $back->items()->sole()->product_variant_id);
    }

    public function test_a_product_sold_by_variant_is_not_moved_without_its_variant(): void
    {
        $user = $this->workerFor('move');
        $session = $this->sessionId($user, 'move');

        $this->scan($user, $session, $this->variantMove($this->binA, $this->binB, 1, ['variant_id' => null]))
            ->assertStatus(422)
            ->assertJsonPath('scan.outcome', 'refused')
            ->assertJsonPath('scan.message', 'SHIRT-1 is sold by variant. Scan the variant to move it.');

        $this->assertSame(0, StockTransfer::count());
        $this->assertSame(5, $this->variantBin($this->large, $this->binA));
    }

    public function test_a_restricted_user_moves_a_variant_out_of_their_own_warehouse_only(): void
    {
        VariantLocationStock::create([
            'organization_id' => $this->organization->id,
            'product_variant_id' => $this->large->id,
            'location_id' => $this->annexBin->id,
            'quantity' => 3,
        ]);
        $this->large->forceFill(['stock' => 8])->save();

        $user = $this->restrictTo($this->workerFor('move'), $this->main);
        $session = $this->sessionId($user, 'move');

        $this->scan($user, $session, $this->variantMove($this->annexBin, $this->binA, 1))->assertForbidden();
        $this->assertSame(0, StockTransfer::count());
        $this->assertSame(3, $this->variantBin($this->large, $this->annexBin));

        // Any location may be the destination, as on the stock transfer screen.
        $this->scan($user, $session, $this->variantMove($this->binA, $this->annexBin, 2))
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'applied');
        $this->assertSame(3, $this->variantBin($this->large, $this->binA));
        $this->assertSame(5, $this->variantBin($this->large, $this->annexBin));
    }

    // ---------- adjust ----------

    public function test_a_variant_is_adjusted_in_the_bin_scanned_and_undo_reverses_that_bin(): void
    {
        $user = $this->workerFor('adjust');
        $session = $this->sessionId($user, 'adjust');

        $scanId = $this->scan($user, $session, [
            'product_id' => $this->shirt->id, 'variant_id' => $this->large->id, 'location_id' => $this->binB->id, 'quantity' => 3, 'type' => 'manual',
        ])->assertOk()->assertJsonPath('scan.outcome', 'applied')->json('scan.id');

        $this->assertSame(8, (int) $this->large->fresh()->stock);
        $this->assertSame(5, $this->variantBin($this->large, $this->binA));
        $this->assertSame(3, $this->variantBin($this->large, $this->binB));
        $adjustment = StockAdjustment::sole();
        $this->assertSame($this->binB->id, (int) $adjustment->location_id);
        $this->assertSame($this->large->id, (int) $adjustment->product_variant_id);
        $this->assertSame($this->binB->id, (int) Scan::findOrFail($scanId)->location_id);

        $this->undo($user, $scanId)->assertOk()->assertJsonPath('scan.outcome', 'applied');

        $this->assertSame(5, (int) $this->large->fresh()->stock);
        $this->assertSame(5, $this->variantBin($this->large, $this->binA));
        $this->assertSame(0, $this->variantBin($this->large, $this->binB));
        $this->assertSame($this->binB->id, (int) StockAdjustment::latest('id')->first()->location_id);
    }

    public function test_a_restricted_user_adjusts_a_variant_in_a_bin_of_their_warehouse_only(): void
    {
        $user = $this->restrictTo($this->workerFor('adjust'), $this->main);
        $session = $this->sessionId($user, 'adjust');
        $adjust = fn (?ProductLocation $location) => $this->scan($user, $session, [
            'product_id' => $this->shirt->id, 'variant_id' => $this->large->id, 'location_id' => $location?->id, 'quantity' => -1, 'type' => 'damage',
        ]);

        $adjust($this->binA)->assertOk()->assertJsonPath('scan.outcome', 'applied');
        $this->assertSame(4, $this->variantBin($this->large, $this->binA));

        // As on the adjustment screen: another warehouse's bin, or no bin at
        // all (the organization-wide total), is refused.
        $adjust($this->annexBin)->assertForbidden();
        $adjust(null)->assertForbidden();

        $this->assertSame(4, (int) $this->large->fresh()->stock);
        $this->assertSame(1, StockAdjustment::count());
    }

    // ---------- blind receipt ----------

    public function test_a_blind_receipt_of_a_binned_variant_needs_a_location_and_books_into_it(): void
    {
        $user = $this->worker(['view_products', 'manage_stock']);
        $session = $this->sessionId($user, 'receive');

        $this->scan($user, $session, ['product_id' => $this->shirt->id, 'variant_id' => $this->large->id, 'quantity' => 3])
            ->assertStatus(422)
            ->assertJsonPath('scan.outcome', 'refused')
            ->assertJsonPath('scan.message', 'Scan a location.');
        $this->assertSame(0, StockAdjustment::count());

        $this->scan($user, $session, ['product_id' => $this->shirt->id, 'variant_id' => $this->large->id, 'location_id' => $this->binB->id, 'quantity' => 3])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'applied')
            ->assertJsonPath('scan.message', 'Received 3 x SHIRT-1-L Large into A-02.');

        $this->assertSame(8, (int) $this->large->fresh()->stock);
        $this->assertSame(5, $this->variantBin($this->large, $this->binA));
        $this->assertSame(3, $this->variantBin($this->large, $this->binB));
        $this->assertSame($this->binB->id, (int) StockAdjustment::sole()->location_id);
    }

    public function test_a_restricted_user_blind_receives_a_variant_into_their_own_warehouse_only(): void
    {
        $user = $this->restrictTo($this->worker(['view_products', 'manage_stock']), $this->main);
        $session = $this->sessionId($user, 'receive');

        $this->scan($user, $session, ['product_id' => $this->shirt->id, 'variant_id' => $this->large->id, 'location_id' => $this->binA->id, 'quantity' => 2])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'applied');
        $this->assertSame(7, $this->variantBin($this->large, $this->binA));

        $this->scan($user, $session, ['product_id' => $this->shirt->id, 'variant_id' => $this->large->id, 'location_id' => $this->annexBin->id, 'quantity' => 2])
            ->assertForbidden();
        $this->assertSame(7, (int) $this->large->fresh()->stock);
    }

    public function test_a_variant_with_no_bins_and_no_product_location_is_received_without_one(): void
    {
        $cap = $this->product('CAP-1', 'Cap', 0);
        $red = $this->variantOf($cap, 'CAP-1-R', 2, []);

        $user = $this->worker(['view_products', 'manage_stock']);
        $session = $this->sessionId($user, 'receive');

        $this->scan($user, $session, ['product_id' => $cap->id, 'variant_id' => $red->id, 'quantity' => 3])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'applied');

        $this->assertSame(5, (int) $red->fresh()->stock);
        $this->assertSame(0, VariantLocationStock::where('product_variant_id', $red->id)->count());
    }

    public function test_a_resolved_variant_says_whether_it_keeps_stock_in_bins(): void
    {
        $medium = $this->variantOf($this->shirt, 'SHIRT-1-M', 4, []);
        $cap = $this->product('CAP-3', 'Cap', 0);
        $red = $this->variantOf($cap, 'CAP-3-R', 2, []);
        $user = $this->worker(['view_products', 'manage_stock']);

        // The station asks for a location before a binned variant only: one
        // with a bin, or whose product has a location to start one at.
        $this->resolveCode($user, 'SHIRT-1-L')->assertOk()->assertJsonPath('variant.id', $this->large->id)->assertJsonPath('variant.binned', true);
        $this->resolveCode($user, 'SHIRT-1-M')->assertOk()->assertJsonPath('variant.id', $medium->id)->assertJsonPath('variant.binned', true);
        $this->resolveCode($user, 'CAP-3-R')->assertOk()->assertJsonPath('variant.id', $red->id)->assertJsonPath('variant.binned', false);

        VariantLocationStock::create([
            'organization_id' => $this->organization->id,
            'product_variant_id' => $red->id,
            'location_id' => $this->binB->id,
            'quantity' => 2,
        ]);
        $this->resolveCode($user, 'CAP-3-R')->assertOk()->assertJsonPath('variant.binned', true);
    }

    public function test_locate_lists_the_variant_stock_a_bin_holds(): void
    {
        $user = $this->workerFor('locate');
        $session = $this->sessionId($user, 'locate');

        $contents = $this->resolveCode($user, 'A-01', ['session_id' => $session])->assertOk()->json('contents');

        // The bolts (product stock) and the large shirts (variant stock).
        $this->assertSame(15, $contents['total']);
        $shirt = collect($contents['items'])->firstWhere('sku', 'SHIRT-1-L');
        $this->assertNotNull($shirt, 'the variant in the bin is listed');
        $this->assertSame(5, $shirt['quantity']);
        $this->assertSame($this->shirt->id, $shirt['product_id']);
        $this->assertSame($this->large->id, $shirt['variant_id']);
        $this->assertSame(10, collect($contents['items'])->firstWhere('sku', 'BOLT-1')['quantity']);
    }

    public function test_a_restricted_user_cannot_receive_a_variant_with_no_bin_without_a_location(): void
    {
        $cap = $this->product('CAP-2', 'Cap', 0);
        $red = $this->variantOf($cap, 'CAP-2-R', 2, []);

        $user = $this->restrictTo($this->worker(['view_products', 'manage_stock']), $this->main);
        $session = $this->sessionId($user, 'receive');

        // As on the adjustment screen: stock in no bin is only for users not
        // restricted to warehouses.
        $this->scan($user, $session, ['product_id' => $cap->id, 'variant_id' => $red->id, 'quantity' => 3])
            ->assertForbidden();
        $this->assertSame(2, (int) $red->fresh()->stock);

        // Received into a bin of their warehouse, it is booked there.
        $this->scan($user, $session, ['product_id' => $cap->id, 'variant_id' => $red->id, 'location_id' => $this->binA->id, 'quantity' => 3])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'applied');
        $this->assertSame(5, (int) $red->fresh()->stock);
        $this->assertSame(3, $this->variantBin($red, $this->binA));
    }
}
