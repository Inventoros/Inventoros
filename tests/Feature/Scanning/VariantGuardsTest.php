<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Stock\Models\StockAdjustment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

final class VariantGuardsTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    private function variantOf(Product $product, int $stock = 5): ProductVariant
    {
        $product->forceFill(['has_variants' => true])->save();

        return ProductVariant::create([
            'organization_id' => $this->organization->id,
            'product_id' => $product->id,
            'sku' => 'VAR-'.bin2hex(random_bytes(3)),
            'title' => 'Large',
            'option_values' => ['size' => 'L'],
            'price' => 10,
            'stock' => $stock,
            'is_active' => true,
        ]);
    }

    public function test_a_restricted_user_cannot_blind_receive_a_variant_of_a_product_in_another_warehouse(): void
    {
        $product = $this->product('SHIRT-1', 'Shirt', 0, $this->annexBin);
        $variant = $this->variantOf($product);

        $binStockBefore = (int) DB::table('variant_location_stocks')->where('product_variant_id', $variant->id)->sum('quantity');

        $user = $this->restrictTo($this->worker(['view_products', 'manage_stock']), $this->main);
        $session = $this->sessionId($user, 'receive');

        $this->scan($user, $session, ['product_id' => $product->id, 'variant_id' => $variant->id, 'location_id' => $this->annexBin->id, 'quantity' => 99])
            ->assertForbidden();

        $this->assertSame(5, (int) $variant->fresh()->stock);
        $this->assertSame($binStockBefore, (int) DB::table('variant_location_stocks')->where('product_variant_id', $variant->id)->sum('quantity'));
        $this->assertSame(0, StockAdjustment::count());
        $this->assertSame(0, Scan::where('outcome', '!=', 'refused')->count());
    }

    public function test_an_unrestricted_user_can_still_blind_receive_a_variant(): void
    {
        $product = $this->product('SHIRT-2', 'Shirt', 0, $this->binA);
        $variant = $this->variantOf($product);

        $user = $this->worker(['view_products', 'manage_stock']);
        $session = $this->sessionId($user, 'receive');

        $this->scan($user, $session, ['product_id' => $product->id, 'variant_id' => $variant->id, 'location_id' => $this->binA->id, 'quantity' => 3])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'applied');

        $this->assertSame(8, (int) $variant->fresh()->stock);
    }

    public function test_a_product_sold_by_variant_cannot_be_adjusted_without_its_variant(): void
    {
        $product = $this->product('SHIRT-4', 'Shirt', 0, $this->binA);
        $variant = $this->variantOf($product);

        $user = $this->workerFor('adjust');
        $session = $this->sessionId($user, 'adjust');

        $this->scan($user, $session, [
            'product_id' => $product->id, 'quantity' => 4, 'type' => 'manual', 'location_id' => $this->binA->id,
        ])->assertStatus(422)->assertJsonPath('scan.outcome', 'refused');

        $this->assertSame(0, (int) $product->fresh()->stock);
        $this->assertSame(5, (int) $variant->fresh()->stock);
        $this->assertSame(0, StockAdjustment::count());
    }

    public function test_a_deleted_variant_cannot_be_adjusted_at_the_station(): void
    {
        $product = $this->product('SHIRT-3', 'Shirt', 0, $this->binA);
        $variant = $this->variantOf($product);
        $variant->delete();

        $user = $this->workerFor('adjust');
        $session = $this->sessionId($user, 'adjust');

        $this->scan($user, $session, [
            'product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 4, 'type' => 'manual',
        ])->assertStatus(422);

        $this->assertSame(5, (int) ProductVariant::withTrashed()->find($variant->id)->stock);
        $this->assertSame(0, StockAdjustment::count());
    }
}
