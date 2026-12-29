<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Catalog\Services\ProductService;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Stock\Models\ProductBatch;
use App\Domains\Stock\Models\ProductSerial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * The tracking type cannot change while the product holds units: stock of
 * its own, stock on a variant, or serial or batch records, all booked under
 * the old type. Every edit surface (web form, REST, GraphQL) refuses it;
 * sending the current value again is not a change.
 */
final class TrackingTypeChangeGuardTest extends TestCase
{
    use RefreshDatabase, WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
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
     * The web edit form, which always sends tracking_type.
     *
     * @param  array<string, mixed>  $data
     */
    private function webUpdate(Product $product, array $data): TestResponse
    {
        return $this->actingAs($this->admin)
            ->from(route('products.edit', $product))
            ->put(route('products.update', $product), $data + [
                'sku' => $product->sku, 'name' => $product->name, 'price' => 10, 'currency' => 'USD', 'min_stock' => 5,
                'location_id' => $product->location_id, 'tracking_type' => $product->tracking_type->value,
            ]);
    }

    private function graphqlUpdate(Product $product, string $arguments): TestResponse
    {
        Sanctum::actingAs($this->admin, ['*']);

        return $this->postJson('/graphql', [
            'query' => sprintf('mutation { updateProduct(id: %d, %s) { id tracking_type } }', $product->id, $arguments),
        ]);
    }

    private function stocked(string $sku, int $stock = 5, string $type = 'none'): Product
    {
        $product = $this->makeProduct($sku, $sku, $this->locationA, $stock);
        $product->forceFill(['tracking_type' => $type])->save();

        return $product->fresh();
    }

    private function assertType(string $expected, Product $product): void
    {
        $this->assertSame($expected, $product->fresh()->tracking_type->value);
    }

    // ---- refused while the product holds units ----------------------------

    public function test_rest_refuses_a_change_while_the_product_holds_stock(): void
    {
        $product = $this->stocked('TT-REST');

        $this->restUpdate($product, ['tracking_type' => 'serial'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tracking_type' => 'cannot change while the product has stock']);

        $this->assertType('none', $product);
    }

    public function test_the_web_edit_refuses_a_change_while_the_product_holds_stock(): void
    {
        $product = $this->stocked('TT-WEB');

        $this->webUpdate($product, ['tracking_type' => 'serial'])
            ->assertRedirect(route('products.edit', $product))
            ->assertSessionHasErrors(['tracking_type' => __(ProductService::TRACKING_LOCKED_MESSAGE)])
            ->assertSessionHas('error', __(ProductService::TRACKING_LOCKED_MESSAGE));

        $this->assertType('none', $product);
    }

    public function test_graphql_refuses_a_change_while_the_product_holds_stock(): void
    {
        $product = $this->stocked('TT-GQL');

        $response = $this->graphqlUpdate($product, 'tracking_type: "serial"');

        $this->assertSame(__(ProductService::TRACKING_LOCKED_MESSAGE), $response->json('errors.0.message'));
        $this->assertType('none', $product);
    }

    public function test_the_service_refuses_it_with_the_tracking_locked_code(): void
    {
        $product = $this->stocked('TT-SVC', 5, 'serial');

        try {
            app(ProductService::class)->update($product, ['tracking_type' => 'none']);
            $this->fail('The tracking type change was not refused.');
        } catch (InvalidStateException $e) {
            $this->assertSame(ProductService::TRACKING_LOCKED, $e->errorCode);
        }

        $this->assertType('serial', $product);
    }

    public function test_the_check_reads_the_locked_row_not_the_callers_copy(): void
    {
        // The caller loaded the product empty; a receipt landed since.
        $product = $this->stocked('TT-STALE', 0);
        DB::table('products')->where('id', $product->id)->update(['stock' => 4]);

        $this->expectException(InvalidStateException::class);

        try {
            app(ProductService::class)->update($product, ['tracking_type' => 'batch']);
        } finally {
            $this->assertType('none', $product);
        }
    }

    public function test_variant_stock_counts(): void
    {
        $product = $this->stocked('TT-VAR', 0);
        $product->forceFill(['has_variants' => true])->save();
        ProductVariant::create([
            'organization_id' => $this->organization->id, 'product_id' => $product->id,
            'sku' => 'TT-VAR-RED', 'title' => 'Red', 'option_values' => ['Color' => 'Red'],
            'price' => 10, 'stock' => 3, 'is_active' => true,
        ]);

        $this->restUpdate($product, ['tracking_type' => 'serial'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('tracking_type');

        $this->assertType('none', $product);
    }

    public function test_serial_records_count_with_no_stock(): void
    {
        $product = $this->stocked('TT-SER', 0, 'serial');
        ProductSerial::create([
            'organization_id' => $this->organization->id, 'product_id' => $product->id,
            'serial_number' => 'SN-1', 'status' => ProductSerial::STATUS_SOLD,
        ]);

        $this->restUpdate($product, ['tracking_type' => 'none'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('tracking_type');

        $this->assertType('serial', $product);
    }

    public function test_batch_records_count_with_no_stock(): void
    {
        $product = $this->stocked('TT-BAT', 0, 'batch');
        ProductBatch::create([
            'organization_id' => $this->organization->id, 'product_id' => $product->id,
            'batch_number' => 'B-1', 'quantity' => 0,
        ]);

        $this->restUpdate($product, ['tracking_type' => 'serial'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('tracking_type');

        $this->assertType('batch', $product);
    }

    // ---- allowed --------------------------------------------------------

    public function test_a_product_holding_nothing_can_change_on_every_surface(): void
    {
        $product = $this->stocked('TT-EMPTY', 0);

        $this->restUpdate($product, ['tracking_type' => 'serial'])
            ->assertOk()
            ->assertJsonPath('data.tracking_type', 'serial');
        $this->assertType('serial', $product);

        $this->webUpdate($product->fresh(), ['tracking_type' => 'batch'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('products.index'));
        $this->assertType('batch', $product);

        $this->graphqlUpdate($product, 'tracking_type: "none"')
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('data.updateProduct.tracking_type', 'none');
        $this->assertType('none', $product);
    }

    public function test_sending_the_current_type_again_saves_the_edit(): void
    {
        $product = $this->stocked('TT-SAME', 5, 'batch');
        ProductBatch::create([
            'organization_id' => $this->organization->id, 'product_id' => $product->id,
            'batch_number' => 'B-SAME', 'quantity' => 5,
        ]);

        // The web form resubmits the type on every save.
        $this->webUpdate($product, ['name' => 'Renamed on the web'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('products.index'));
        $this->assertSame('Renamed on the web', $product->fresh()->name);

        $this->restUpdate($product, ['tracking_type' => 'batch', 'name' => 'Renamed by API'])
            ->assertOk();
        $this->assertSame('Renamed by API', $product->fresh()->name);

        $this->graphqlUpdate($product, 'tracking_type: "batch", name: "Renamed by GraphQL"')
            ->assertJsonMissingPath('errors');
        $this->assertSame('Renamed by GraphQL', $product->fresh()->name);
        $this->assertType('batch', $product);
    }

    public function test_an_edit_without_the_type_is_not_checked(): void
    {
        $product = $this->stocked('TT-OMIT', 5, 'serial');

        $this->restUpdate($product, ['name' => 'Only the name'])->assertOk();

        $this->assertSame('Only the name', $product->fresh()->name);
        $this->assertType('serial', $product);
    }

    public function test_the_edit_page_says_whether_the_type_is_locked(): void
    {
        $this->actingAs($this->admin)
            ->get(route('products.edit', $this->stocked('TT-PAGE-LOCKED')))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('trackingLocked', true));

        $this->actingAs($this->admin)
            ->get(route('products.edit', $this->stocked('TT-PAGE-OPEN', 0)))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('trackingLocked', false));
    }

    // ---- an explicit null -------------------------------------------------

    public function test_rest_rejects_a_null_type_with_a_validation_error(): void
    {
        $product = $this->stocked('TT-NULL', 0);

        $this->restUpdate($product, ['tracking_type' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('tracking_type');

        $this->assertType('none', $product);
    }

    public function test_the_web_edit_rejects_a_null_type(): void
    {
        $product = $this->stocked('TT-NULL-WEB', 0);

        $this->webUpdate($product, ['tracking_type' => null])
            ->assertSessionHasErrors('tracking_type');

        $this->assertType('none', $product);
    }

    public function test_graphql_rejects_a_null_type_with_a_validation_error(): void
    {
        $product = $this->stocked('TT-NULL-GQL', 0);

        $response = $this->graphqlUpdate($product, 'tracking_type: null');

        $this->assertArrayHasKey('tracking_type', $response->json('errors.0.extensions.validation') ?? []);
        $this->assertType('none', $product);
    }
}
