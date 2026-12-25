<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Catalog\Services\ProductService;
use App\Domains\Stock\Models\ProductLocationStock;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Models\StockReservation;
use App\Domains\Stock\Models\VariantLocationStock;
use App\Domains\Stock\Services\StockReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * Turning variants on or off, or removing a variant, must not make on-hand
 * units appear or disappear with no ledger row. ProductService::update
 * refuses the change while the side that would stop counting holds stock;
 * zero-stock changes go through.
 */
final class VariantModeChangeGuardTest extends TestCase
{
    use RefreshDatabase, WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
    }

    private function variant(Product $product, string $sku, int $stock, bool $active = true): ProductVariant
    {
        $product->forceFill(['has_variants' => true])->save();

        return ProductVariant::create([
            'organization_id' => $this->organization->id,
            'product_id' => $product->id,
            'sku' => $sku,
            'title' => $sku,
            'option_values' => ['Color' => $sku],
            'price' => 10,
            'stock' => $stock,
            'is_active' => $active,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function restUpdate(Product $product, array $data): TestResponse
    {
        Sanctum::actingAs($this->admin, ['*']);

        return $this->putJson("/api/v1/products/{$product->id}", $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function webUpdate(Product $product, array $data): TestResponse
    {
        return $this->actingAs($this->admin)
            ->from(route('products.edit', $product))
            ->put(route('products.update', $product), [
                'sku' => $product->sku, 'name' => $product->name, 'price' => 10, 'currency' => 'USD', 'min_stock' => 5,
                'location_id' => $product->location_id,
            ] + $data);
    }

    /**
     * @return array<string, mixed>
     */
    private function redAndBlue(): array
    {
        return [
            'has_variants' => true,
            'options' => [['name' => 'Color', 'values' => ['Red', 'Blue']]],
            'variants' => [
                ['sku' => 'NEW-RED', 'option_values' => ['Color' => 'Red'], 'price' => 10],
                ['sku' => 'NEW-BLUE', 'option_values' => ['Color' => 'Blue'], 'price' => 10],
            ],
        ];
    }

    private function emptyProduct(string $sku): Product
    {
        return $this->makeProduct($sku, $sku, $this->locationA, 0);
    }

    // ---- turning variants on --------------------------------------------

    public function test_rest_refuses_to_turn_variants_on_while_the_product_holds_stock(): void
    {
        $this->restUpdate($this->productA, $this->redAndBlue())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['has_variants' => 'holds stock of its own']);

        $fresh = $this->productA->fresh();
        $this->assertFalse((bool) $fresh->has_variants);
        $this->assertSame(100, (int) $fresh->stock);
        $this->assertSame(100, $fresh->total_stock);
        $this->assertSame(0, ProductVariant::withTrashed()->count());
        $this->assertSame(0, StockAdjustment::count());
    }

    public function test_the_web_edit_refuses_to_turn_variants_on_while_the_product_holds_stock(): void
    {
        $this->webUpdate($this->productA, $this->redAndBlue())
            ->assertRedirect(route('products.edit', $this->productA))
            ->assertSessionHasErrors(['has_variants' => __(ProductService::PRODUCT_HOLDS_STOCK_MESSAGE)])
            ->assertSessionHas('error', __(ProductService::PRODUCT_HOLDS_STOCK_MESSAGE));

        $this->assertFalse((bool) $this->productA->fresh()->has_variants);
        $this->assertSame(0, ProductVariant::withTrashed()->count());
    }

    public function test_adding_the_first_variants_to_a_has_variants_product_with_stock_is_refused(): void
    {
        // has_variants is already on, but with no variant the product's own
        // stock still counts; the first variant would hide it.
        $this->productA->forceFill(['has_variants' => true])->save();

        // has_variants is not what changed, so the error is on variants:
        // with has_variants sent unchanged, and with only variants sent.
        $this->restUpdate($this->productA, $this->redAndBlue())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['variants' => 'holds stock of its own'])
            ->assertJsonMissingValidationErrors('has_variants');

        $this->restUpdate($this->productA, ['variants' => $this->redAndBlue()['variants']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('variants')
            ->assertJsonMissingValidationErrors('has_variants');

        $this->webUpdate($this->productA, $this->redAndBlue())
            ->assertSessionHasErrors('variants')
            ->assertSessionDoesntHaveErrors('has_variants');

        $this->assertSame(100, $this->productA->fresh()->total_stock);
        $this->assertSame(0, ProductVariant::withTrashed()->count());
    }

    public function test_a_product_with_zero_stock_but_units_in_a_bin_cannot_turn_variants_on(): void
    {
        $product = $this->emptyProduct('BIN-ONLY');
        ProductLocationStock::create(['organization_id' => $this->organization->id, 'product_id' => $product->id, 'location_id' => $this->locationA->id, 'quantity' => 3]);

        $this->restUpdate($product, $this->redAndBlue())->assertUnprocessable()->assertJsonValidationErrors('has_variants');

        $this->assertFalse((bool) $product->fresh()->has_variants);
    }

    public function test_a_product_with_zero_stock_but_an_active_reservation_cannot_turn_variants_on(): void
    {
        $product = $this->makeProduct('HELD', 'HELD', $this->locationA, 5);
        app(StockReservationService::class)->reserve($product, null, 5, StockReservation::CORE_OWNER, 'hold-1');
        // A recount takes the units away; the hold stays active.
        StockAdjustment::adjust($product->fresh(), -5, 'recount', 'Counted 0', actor: $this->admin);
        $this->assertSame(0, (int) $product->fresh()->stock);

        $this->restUpdate($product, $this->redAndBlue())->assertUnprocessable()->assertJsonValidationErrors('has_variants');

        $this->assertFalse((bool) $product->fresh()->has_variants);
        $this->assertSame(0, ProductVariant::withTrashed()->count());
    }

    public function test_a_product_with_no_stock_can_turn_variants_on(): void
    {
        $product = $this->emptyProduct('EMPTY');

        $this->restUpdate($product, $this->redAndBlue())->assertOk();
        $this->webUpdate($this->emptyProduct('EMPTY-WEB'), $this->redAndBlue())->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue((bool) $product->fresh()->has_variants);
        $this->assertSame(2, ProductVariant::where('product_id', $product->id)->count());
    }

    public function test_rest_variant_create_refuses_the_first_variant_while_the_product_holds_stock(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $this->postJson("/api/v1/products/{$this->productA->id}/variants", [
            'sku' => 'ALPHA-RED', 'title' => 'Red', 'option_values' => ['Color' => 'Red'], 'price' => 10,
        ])->assertUnprocessable()->assertJsonPath('error', ProductService::PRODUCT_HOLDS_STOCK);

        $this->postJson("/api/v1/products/{$this->productA->id}/variants/bulk", ['variants' => [
            ['sku' => 'ALPHA-BLUE', 'option_values' => ['Color' => 'Blue'], 'price' => 10],
        ]])->assertUnprocessable()->assertJsonPath('error', ProductService::PRODUCT_HOLDS_STOCK);

        $this->assertFalse((bool) $this->productA->fresh()->has_variants);
        $this->assertSame(0, ProductVariant::withTrashed()->count());

        $empty = $this->emptyProduct('EMPTY');
        $this->postJson("/api/v1/products/{$empty->id}/variants", [
            'sku' => 'EMPTY-RED', 'title' => 'Red', 'option_values' => ['Color' => 'Red'], 'price' => 10,
        ])->assertCreated();
        // The product already keeps its stock on variants: more can be added.
        $this->postJson("/api/v1/products/{$empty->id}/variants/bulk", ['variants' => [
            ['sku' => 'EMPTY-BLUE', 'option_values' => ['Color' => 'Blue'], 'price' => 10],
        ]])->assertCreated();
        $this->assertSame(2, ProductVariant::where('product_id', $empty->id)->count());
    }

    // ---- turning variants off -------------------------------------------

    public function test_rest_refuses_to_turn_variants_off_while_a_variant_holds_stock(): void
    {
        $shirt = $this->emptyProduct('SHIRT');
        $red = $this->variant($shirt, 'SHIRT-RED', 20);
        $blue = $this->variant($shirt, 'SHIRT-BLUE', 0);

        $this->restUpdate($shirt, ['has_variants' => false])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['variants' => 'SHIRT-RED']);

        $this->assertTrue((bool) $shirt->fresh()->has_variants);
        $this->assertTrue((bool) $red->fresh()->is_active);
        $this->assertNotNull(ProductVariant::find($blue->id));
        $this->assertSame(20, $shirt->fresh()->total_stock);
    }

    public function test_the_web_edit_refuses_to_turn_variants_off_while_a_variant_holds_stock(): void
    {
        $shirt = $this->emptyProduct('SHIRT');
        $red = $this->variant($shirt, 'SHIRT-RED', 20);

        $this->webUpdate($shirt, ['has_variants' => false, 'options' => [], 'variants' => []])
            ->assertRedirect(route('products.edit', $shirt))
            ->assertSessionHasErrors('variants')
            ->assertSessionHas('error');

        $this->assertTrue((bool) $shirt->fresh()->has_variants);
        $this->assertTrue((bool) $red->fresh()->is_active);
    }

    public function test_a_variant_with_units_in_a_bin_or_a_reservation_blocks_turning_variants_off(): void
    {
        $binned = $this->emptyProduct('BINNED');
        $binnedRed = $this->variant($binned, 'BINNED-RED', 0);
        // Drift: the variant's total is 0 but a bin still holds 2.
        VariantLocationStock::updateOrCreate(
            ['product_variant_id' => $binnedRed->id, 'location_id' => $this->locationA->id],
            ['organization_id' => $this->organization->id, 'quantity' => 2],
        );

        $this->restUpdate($binned, ['has_variants' => false])->assertUnprocessable()->assertJsonValidationErrors('variants');

        $held = $this->emptyProduct('HELD');
        $heldRed = $this->variant($held, 'HELD-RED', 4);
        app(StockReservationService::class)->reserve($held, $heldRed, 4, StockReservation::CORE_OWNER, 'hold-2');
        StockAdjustment::adjustVariant($heldRed->fresh(), -4, 'recount', 'Counted 0', actor: $this->admin);
        $this->assertSame(0, (int) $heldRed->fresh()->stock);

        $this->restUpdate($held, ['has_variants' => false])->assertUnprocessable()->assertJsonValidationErrors('variants');

        $this->assertTrue((bool) $binned->fresh()->has_variants);
        $this->assertTrue((bool) $held->fresh()->has_variants);
    }

    public function test_variants_with_no_stock_can_be_turned_off(): void
    {
        $shirt = $this->emptyProduct('SHIRT');
        $red = $this->variant($shirt, 'SHIRT-RED', 0);
        // An already inactive variant counts for nothing; it does not block.
        $old = $this->variant($shirt, 'SHIRT-OLD', 7, active: false);

        $this->restUpdate($shirt, ['has_variants' => false])->assertOk();

        $this->assertFalse((bool) $shirt->fresh()->has_variants);
        $this->assertNotNull(ProductVariant::withTrashed()->find($red->id)->deleted_at);
        $this->assertFalse((bool) $old->fresh()->is_active);
        $this->assertSame(7, (int) $old->fresh()->stock);
    }

    // ---- retiring one variant -----------------------------------------------

    public function test_a_stocked_variant_cannot_be_dropped_from_the_variants_sent(): void
    {
        $shirt = $this->emptyProduct('SHIRT');
        $red = $this->variant($shirt, 'SHIRT-RED', 20);
        $blue = $this->variant($shirt, 'SHIRT-BLUE', 10);

        $this->restUpdate($shirt, ['variants' => [['id' => $red->id, 'sku' => 'SHIRT-RED', 'option_values' => ['Color' => 'SHIRT-RED']]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['variants' => 'SHIRT-BLUE']);

        $this->assertTrue((bool) $blue->fresh()->is_active);
        $this->assertSame(30, $shirt->fresh()->total_stock);
    }

    // ---- deactivating a variant in the edit ---------------------------------

    /**
     * @return array<string, mixed>
     */
    private function variantRow(ProductVariant $variant, array $extra = []): array
    {
        return ['id' => $variant->id, 'sku' => $variant->sku, 'option_values' => $variant->option_values] + $extra;
    }

    public function test_a_stocked_variant_cannot_be_deactivated_in_the_edit(): void
    {
        $shirt = $this->emptyProduct('SHIRT');
        $red = $this->variant($shirt, 'SHIRT-RED', 20);
        $blue = $this->variant($shirt, 'SHIRT-BLUE', 10);

        $this->restUpdate($shirt, ['variants' => [$this->variantRow($red), $this->variantRow($blue, ['is_active' => false])]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['variants' => 'SHIRT-BLUE']);

        $this->webUpdate($shirt, [
            'has_variants' => true,
            'options' => [['name' => 'Color', 'values' => ['SHIRT-RED', 'SHIRT-BLUE']]],
            'variants' => [$this->variantRow($red, ['is_active' => false]), $this->variantRow($blue, ['is_active' => true])],
        ])->assertSessionHasErrors(['variants' => __(ProductService::VARIANT_HOLDS_STOCK_MESSAGE, ['variant' => 'SHIRT-RED'])]);

        $this->assertTrue((bool) $red->fresh()->is_active);
        $this->assertTrue((bool) $blue->fresh()->is_active);
        $this->assertSame(30, $shirt->fresh()->total_stock);
    }

    public function test_a_variant_with_no_stock_can_be_deactivated_in_the_edit(): void
    {
        $shirt = $this->emptyProduct('SHIRT');
        $red = $this->variant($shirt, 'SHIRT-RED', 20);
        $blue = $this->variant($shirt, 'SHIRT-BLUE', 0);

        $this->restUpdate($shirt, ['variants' => [$this->variantRow($red), $this->variantRow($blue, ['is_active' => false])]])
            ->assertOk();

        $this->assertFalse((bool) $blue->fresh()->is_active);
        $this->assertTrue((bool) $red->fresh()->is_active);
    }

    public function test_the_single_variant_endpoint_refuses_to_deactivate_a_stocked_variant(): void
    {
        $shirt = $this->emptyProduct('SHIRT');
        $red = $this->variant($shirt, 'SHIRT-RED', 20);
        Sanctum::actingAs($this->admin, ['*']);

        $this->putJson("/api/v1/products/{$shirt->id}/variants/{$red->id}", ['is_active' => false])
            ->assertUnprocessable()
            ->assertJsonPath('message', __(ProductService::VARIANT_HOLDS_STOCK_MESSAGE, ['variant' => 'SHIRT-RED']))
            ->assertJsonPath('error', ProductService::VARIANT_HOLDS_STOCK)
            ->assertJsonValidationErrors('is_active');

        $this->assertTrue((bool) $red->fresh()->is_active);
        $this->assertSame(20, $shirt->fresh()->total_stock);
    }

    public function test_the_single_variant_endpoint_refuses_to_deactivate_a_variant_with_only_bin_stock(): void
    {
        $shirt = $this->emptyProduct('SHIRT');
        $binned = $this->variant($shirt, 'SHIRT-BIN', 0);
        VariantLocationStock::updateOrCreate(
            ['product_variant_id' => $binned->id, 'location_id' => $this->locationA->id],
            ['organization_id' => $this->organization->id, 'quantity' => 3],
        );
        Sanctum::actingAs($this->admin, ['*']);

        $this->putJson("/api/v1/products/{$shirt->id}/variants/{$binned->id}", ['is_active' => false])
            ->assertUnprocessable()
            ->assertJsonPath('error', ProductService::VARIANT_HOLDS_STOCK);

        $this->assertTrue((bool) $binned->fresh()->is_active);
    }

    public function test_the_single_variant_endpoint_still_deactivates_an_empty_variant_and_edits_a_stocked_one(): void
    {
        $shirt = $this->emptyProduct('SHIRT');
        $red = $this->variant($shirt, 'SHIRT-RED', 20);
        $blue = $this->variant($shirt, 'SHIRT-BLUE', 0);
        $old = $this->variant($shirt, 'SHIRT-OLD', 4, active: false);
        Sanctum::actingAs($this->admin, ['*']);

        $this->putJson("/api/v1/products/{$shirt->id}/variants/{$blue->id}", ['is_active' => false])->assertOk();
        $this->putJson("/api/v1/products/{$shirt->id}/variants/{$red->id}", ['title' => 'Crimson', 'is_active' => true])->assertOk();
        // Already inactive: setting it inactive again hides nothing new.
        $this->putJson("/api/v1/products/{$shirt->id}/variants/{$old->id}", ['is_active' => false])->assertOk();

        $this->assertFalse((bool) $blue->fresh()->is_active);
        $this->assertSame('Crimson', $red->fresh()->title);
        $this->assertTrue((bool) $red->fresh()->is_active);
    }

    public function test_a_variant_sent_by_id_without_is_active_keeps_its_state(): void
    {
        $shirt = $this->emptyProduct('SHIRT');
        $red = $this->variant($shirt, 'SHIRT-RED', 20);
        $old = $this->variant($shirt, 'SHIRT-OLD', 7, active: false);

        $this->restUpdate($shirt, ['variants' => [$this->variantRow($red), $this->variantRow($old, ['price' => 12])]])
            ->assertOk();

        // Not silently reactivated: its 7 units stay out of the count.
        $this->assertFalse((bool) $old->fresh()->is_active);
        $this->assertSame('12.00', number_format((float) $old->fresh()->price, 2, '.', ''));
        $this->assertTrue((bool) $red->fresh()->is_active);
        $this->assertSame(20, $shirt->fresh()->total_stock);
    }

    public function test_a_variant_with_no_stock_can_still_be_dropped(): void
    {
        $shirt = $this->emptyProduct('SHIRT');
        $red = $this->variant($shirt, 'SHIRT-RED', 20);
        $blue = $this->variant($shirt, 'SHIRT-BLUE', 0);

        $this->restUpdate($shirt, ['variants' => [['id' => $red->id, 'sku' => 'SHIRT-RED', 'option_values' => ['Color' => 'SHIRT-RED']]]])
            ->assertOk();

        $this->assertNotNull(ProductVariant::withTrashed()->find($blue->id)->deleted_at);
        $this->assertSame(20, $shirt->fresh()->total_stock);
    }
}
