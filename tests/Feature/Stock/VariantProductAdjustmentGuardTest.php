<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Domains\Approvals\Exceptions\ApprovalException;
use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Models\StockAdjustmentRequest;
use App\Mcp\Servers\InventorosServer;
use App\Mcp\Tools\AdjustStockTool;
use App\Models\Auth\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * A product sold by variant keeps its stock on the variants; products.stock
 * is ignored for it. Every manual adjustment surface (web, REST, MCP,
 * GraphQL, approvals) must refuse a product-level adjustment on such a
 * product, and MCP and GraphQL can name the variant instead.
 */
final class VariantProductAdjustmentGuardTest extends TestCase
{
    use RefreshDatabase, WarehouseAccessFixture;

    private Product $shirt;

    private ProductVariant $red;

    private ProductVariant $blue;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutVite();
        $this->setUpWarehouseAccess();

        $this->shirt = $this->makeProduct('Shirt', 'SHIRT', $this->locationA, 0);
        $this->shirt->forceFill(['has_variants' => true])->save();
        $this->red = $this->variant($this->shirt, 'SHIRT-RED', 'Red', 10);
        $this->blue = $this->variant($this->shirt, 'SHIRT-BLUE', 'Blue', 5);
    }

    private function variant(Product $product, string $sku, string $title, int $stock): ProductVariant
    {
        return ProductVariant::create([
            'organization_id' => $this->organization->id,
            'product_id' => $product->id,
            'sku' => $sku,
            'title' => $title,
            'option_values' => ['Color' => $title],
            'price' => 10,
            'stock' => $stock,
            'is_active' => true,
        ]);
    }

    private function assertShirtUntouched(): void
    {
        $this->assertSame(0, (int) $this->shirt->fresh()->stock);
        $this->assertSame(10, (int) $this->red->fresh()->stock);
        $this->assertSame(5, (int) $this->blue->fresh()->stock);
        $this->assertSame(0, StockAdjustment::where('product_id', $this->shirt->id)->count());
        $this->assertSame(0, StockAdjustmentRequest::where('product_id', $this->shirt->id)->count());
    }

    // ---- domain ---------------------------------------------------------

    public function test_the_approval_service_refuses_a_product_level_adjustment_on_a_variant_product(): void
    {
        try {
            app(ApprovalService::class)->submitStockAdjustment($this->admin, $this->shirt, null, 25, 'manual', 'Found');
            $this->fail('A product-level adjustment on a product sold by variant was accepted.');
        } catch (InvalidStateException $e) {
            $this->assertSame('variant_required', $e->errorCode);
            $this->assertStringContainsString('sold by variant', $e->getMessage());
        }

        $this->assertShirtUntouched();
    }

    public function test_a_product_level_request_is_refused_before_it_is_held(): void
    {
        $this->organization->update(['settings' => ['approvals' => ['stock_adjustments_enabled' => true]]]);

        $this->expectException(InvalidStateException::class);

        try {
            app(ApprovalService::class)->submitStockAdjustment($this->unassigned, $this->shirt, null, 25, 'manual', 'Found');
        } finally {
            $this->assertShirtUntouched();
        }
    }

    public function test_a_held_product_level_request_cannot_be_approved_once_the_product_sells_by_variant(): void
    {
        $this->organization->update(['settings' => ['approvals' => ['stock_adjustments_enabled' => true]]]);
        $plain = $this->makeProduct('Cap', 'CAP', $this->locationA, 0);

        $request = app(ApprovalService::class)->submitStockAdjustment($this->unassigned, $plain, null, 25, 'manual', 'Found');
        $this->assertInstanceOf(StockAdjustmentRequest::class, $request);

        // Variants arrive while the request waits.
        $plain->forceFill(['has_variants' => true])->save();
        $this->variant($plain, 'CAP-RED', 'Red', 0);

        try {
            app(ApprovalService::class)->approve($this->admin, ApprovalService::STOCK_ADJUSTMENT, $request->id);
            $this->fail('A held product-level adjustment was applied to a product sold by variant.');
        } catch (ApprovalException $e) {
            $this->assertStringContainsString('sold by variant', $e->getMessage());
        }

        $this->assertSame(0, (int) $plain->fresh()->stock);
        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_a_product_with_has_variants_but_no_variants_still_adjusts_at_product_level(): void
    {
        $empty = $this->makeProduct('Mug', 'MUG', $this->locationA, 0);
        $empty->forceFill(['has_variants' => true])->save();

        app(ApprovalService::class)->submitStockAdjustment($this->admin, $empty, null, 4, 'manual', 'Found');

        $this->assertSame(4, (int) $empty->fresh()->stock);
    }

    // ---- web --------------------------------------------------------------

    public function test_the_web_form_refuses_a_product_level_adjustment(): void
    {
        $this->actingAs($this->admin)
            ->from(route('stock-adjustments.create'))
            ->post(route('stock-adjustments.store'), [
                'product_id' => $this->shirt->id, 'type' => 'manual', 'adjustment_quantity' => 25, 'reason' => 'Found',
            ])
            ->assertSessionHasErrors(['product_variant_id' => __(StockAdjustment::VARIANT_REQUIRED_MESSAGE)]);

        $this->assertShirtUntouched();
    }

    public function test_web_and_rest_adjust_a_has_variants_product_with_no_variants_at_product_level(): void
    {
        // has_variants is on but no variant exists yet: the product's own
        // stock is its stock, as on every other surface.
        $mug = $this->makeProduct('Mug', 'MUG', $this->locationA, 0);
        $mug->forceFill(['has_variants' => true])->save();
        // A deleted variant does not count either.
        $this->variant($mug, 'MUG-OLD', 'Old', 0)->delete();

        $this->actingAs($this->admin)
            ->post(route('stock-adjustments.store'), [
                'product_id' => $mug->id, 'type' => 'manual', 'adjustment_quantity' => 4, 'reason' => 'Found',
            ])
            ->assertSessionHasNoErrors();

        Sanctum::actingAs($this->admin, ['*']);
        $this->postJson('/api/v1/stock-adjustments', ['product_id' => $mug->id, 'quantity' => 3, 'type' => 'manual'])
            ->assertCreated();

        $this->assertSame(7, (int) $mug->fresh()->stock);
    }

    public function test_the_web_form_lets_a_has_variants_product_with_no_variants_be_adjusted_at_product_level(): void
    {
        $mug = $this->makeProduct('Mug', 'MUG', $this->locationA, 2);
        $mug->forceFill(['has_variants' => true])->save();

        $products = collect($this->actingAs($this->admin)->get(route('stock-adjustments.create'))
            ->assertOk()
            ->viewData('page')['props']['products'])->keyBy('id');

        // The page only asks for a variant when the product is sold by one.
        $this->assertFalse($products[$mug->id]['has_variants']);
        $this->assertTrue($products[$this->shirt->id]['has_variants']);
        $this->assertCount(2, $products[$this->shirt->id]['variants']);
    }

    // ---- REST ---------------------------------------------------------------

    public function test_rest_refuses_a_product_level_adjustment(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $this->postJson('/api/v1/stock-adjustments', [
            'product_id' => $this->shirt->id, 'quantity' => 25, 'type' => 'manual',
        ])->assertUnprocessable()->assertJsonPath('errors.product_variant_id.0', __(StockAdjustment::VARIANT_REQUIRED_MESSAGE));

        $this->postJson('/api/v1/stock-adjustments', [
            'product_id' => $this->shirt->id, 'product_variant_id' => '', 'quantity' => -5, 'type' => 'damage',
        ])->assertUnprocessable()->assertJsonValidationErrors('product_variant_id');

        $this->assertShirtUntouched();
    }

    public function test_rest_still_adjusts_a_named_variant(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $this->postJson('/api/v1/stock-adjustments', [
            'product_id' => $this->shirt->id, 'product_variant_id' => $this->red->id, 'quantity' => -3, 'type' => 'damage',
        ])->assertCreated();

        $this->assertSame(7, (int) $this->red->fresh()->stock);
        $this->assertSame(0, (int) $this->shirt->fresh()->stock);
    }

    // ---- MCP ----------------------------------------------------------------

    public function test_mcp_refuses_a_product_level_adjustment(): void
    {
        InventorosServer::actingAs($this->admin)
            ->tool(AdjustStockTool::class, ['product_id' => $this->shirt->id, 'quantity' => 25, 'type' => 'manual'])
            ->assertHasErrors(['sold by variant']);

        InventorosServer::actingAs($this->admin)
            ->tool(AdjustStockTool::class, ['product_id' => $this->shirt->id, 'quantity' => -5, 'type' => 'damage'])
            ->assertHasErrors(['sold by variant']);

        $this->assertShirtUntouched();
    }

    public function test_mcp_adjusts_a_named_variant(): void
    {
        InventorosServer::actingAs($this->admin)
            ->tool(AdjustStockTool::class, [
                'product_id' => $this->shirt->id, 'product_variant_id' => $this->blue->id, 'quantity' => -2, 'type' => 'damage', 'reason' => 'Torn',
            ])
            ->assertOk()
            ->assertSee('Stock adjusted.')
            ->assertSee('SHIRT-BLUE');

        $this->assertSame(3, (int) $this->blue->fresh()->stock);
        $this->assertSame(10, (int) $this->red->fresh()->stock);
        $this->assertSame(0, (int) $this->shirt->fresh()->stock);
        $this->assertDatabaseHas('stock_adjustments', [
            'product_id' => $this->shirt->id, 'product_variant_id' => $this->blue->id, 'adjustment_quantity' => -2, 'type' => 'damage',
        ]);
    }

    public function test_mcp_refuses_a_variant_removal_beyond_the_variants_stock(): void
    {
        InventorosServer::actingAs($this->admin)
            ->tool(AdjustStockTool::class, [
                'product_id' => $this->shirt->id, 'product_variant_id' => $this->blue->id, 'quantity' => -6, 'type' => 'damage',
            ])
            ->assertHasErrors(['only 5 on hand']);

        $this->assertShirtUntouched();
    }

    public function test_mcp_refuses_a_variant_of_another_product_a_deleted_or_inactive_variant_or_another_organizations_variant(): void
    {
        $cap = $this->makeProduct('Cap', 'CAP', $this->locationA, 0);
        $cap->forceFill(['has_variants' => true])->save();
        $capRed = $this->variant($cap, 'CAP-RED', 'Red', 3);

        $deleted = $this->variant($this->shirt, 'SHIRT-OLD', 'Old', 0);
        $deleted->delete();
        // An inactive variant's stock does not count either.
        $inactive = $this->variant($this->shirt, 'SHIRT-RETIRED', 'Retired', 2);
        $inactive->forceFill(['is_active' => false])->save();

        $other = Organization::create(['name' => 'Other', 'email' => 'other@org.test', 'currency' => 'USD', 'timezone' => 'UTC']);
        $foreignProduct = Product::create([
            'organization_id' => $other->id, 'sku' => 'FOREIGN', 'name' => 'Foreign', 'price' => 10, 'currency' => 'USD',
            'stock' => 0, 'min_stock' => 0, 'is_active' => true, 'has_variants' => true,
        ]);
        $foreign = ProductVariant::create([
            'organization_id' => $other->id, 'product_id' => $foreignProduct->id, 'sku' => 'FOREIGN-RED', 'title' => 'Red',
            'option_values' => ['Color' => 'Red'], 'price' => 10, 'stock' => 9, 'is_active' => true,
        ]);

        foreach ([$capRed->id, $deleted->id, $inactive->id, $foreign->id] as $variantId) {
            InventorosServer::actingAs($this->admin)
                ->tool(AdjustStockTool::class, [
                    'product_id' => $this->shirt->id, 'product_variant_id' => $variantId, 'quantity' => 1, 'type' => 'manual',
                ])
                ->assertHasErrors(['Variant not found']);
        }

        $this->assertShirtUntouched();
        $this->assertSame(3, (int) $capRed->fresh()->stock);
        $this->assertSame(9, (int) $foreign->fresh()->stock);
    }

    public function test_mcp_variant_adjustment_needs_warehouse_access_like_the_product_path(): void
    {
        foreach ([['location_id' => $this->locationB->id], []] as $location) {
            InventorosServer::actingAs($this->restricted)
                ->tool(AdjustStockTool::class, [
                    'product_id' => $this->shirt->id, 'product_variant_id' => $this->red->id, 'quantity' => -1, 'type' => 'damage',
                ] + $location)
                ->assertHasErrors(['access']);
        }

        $this->assertShirtUntouched();

        InventorosServer::actingAs($this->restricted)
            ->tool(AdjustStockTool::class, [
                'product_id' => $this->shirt->id, 'product_variant_id' => $this->red->id, 'quantity' => 2, 'type' => 'manual',
                'location_id' => $this->locationA->id,
            ])
            ->assertOk();

        $this->assertSame(12, (int) $this->red->fresh()->stock);
    }

    // ---- GraphQL ------------------------------------------------------------

    private function graphqlAdjust(string $args): TestResponse
    {
        return $this->postJson('/graphql', ['query' => "mutation { createStockAdjustment({$args}) { id adjustment_quantity } }"]);
    }

    public function test_graphql_refuses_a_product_level_adjustment(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $response = $this->graphqlAdjust(sprintf('product_id: %d, quantity: 25, type: "manual"', $this->shirt->id));
        $this->assertStringContainsString('sold by variant', (string) $response->json('errors.0.message'));

        $this->assertShirtUntouched();
    }

    public function test_graphql_adjusts_a_named_variant(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $this->graphqlAdjust(sprintf('product_id: %d, product_variant_id: %d, quantity: 4, type: "manual"', $this->shirt->id, $this->red->id))
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('data.createStockAdjustment.adjustment_quantity', 4);

        $this->assertSame(14, (int) $this->red->fresh()->stock);
        $this->assertSame(0, (int) $this->shirt->fresh()->stock);
        $this->assertDatabaseHas('stock_adjustments', ['product_id' => $this->shirt->id, 'product_variant_id' => $this->red->id, 'adjustment_quantity' => 4]);
    }

    public function test_graphql_refuses_a_variant_removal_beyond_the_variants_stock(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $response = $this->graphqlAdjust(sprintf('product_id: %d, product_variant_id: %d, quantity: -6, type: "damage"', $this->shirt->id, $this->blue->id));
        $this->assertStringContainsString('only 5 on hand', (string) $response->json('errors.0.message'));

        $this->assertShirtUntouched();
    }

    public function test_graphql_refuses_a_variant_of_another_product_or_a_deleted_or_inactive_variant(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $cap = $this->makeProduct('Cap', 'CAP', $this->locationA, 0);
        $cap->forceFill(['has_variants' => true])->save();
        $capRed = $this->variant($cap, 'CAP-RED', 'Red', 3);
        $deleted = $this->variant($this->shirt, 'SHIRT-OLD', 'Old', 0);
        $deleted->delete();
        // An inactive variant's stock does not count either.
        $inactive = $this->variant($this->shirt, 'SHIRT-RETIRED', 'Retired', 2);
        $inactive->forceFill(['is_active' => false])->save();

        foreach ([$capRed->id, $deleted->id, $inactive->id] as $variantId) {
            $response = $this->graphqlAdjust(sprintf('product_id: %d, product_variant_id: %d, quantity: 1, type: "manual"', $this->shirt->id, $variantId));
            $this->assertNotEmpty($response->json('errors'));
        }

        $this->assertShirtUntouched();
        $this->assertSame(3, (int) $capRed->fresh()->stock);
    }

    public function test_graphql_variant_adjustment_needs_warehouse_access_like_the_product_path(): void
    {
        Sanctum::actingAs($this->restricted, ['*']);

        foreach ([sprintf(', location_id: %d', $this->locationB->id), ''] as $location) {
            $response = $this->graphqlAdjust(sprintf('product_id: %d, product_variant_id: %d, quantity: -1, type: "damage"%s', $this->shirt->id, $this->red->id, $location));
            $this->assertNotEmpty($response->json('errors'));
        }

        $this->assertShirtUntouched();

        $this->graphqlAdjust(sprintf('product_id: %d, product_variant_id: %d, quantity: 2, type: "manual", location_id: %d', $this->shirt->id, $this->red->id, $this->locationA->id))
            ->assertJsonMissingPath('errors');

        $this->assertSame(12, (int) $this->red->fresh()->stock);
    }

    public function test_graphql_approval_request_refuses_a_product_level_adjustment(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $response = $this->postJson('/graphql', ['query' => sprintf(
            'mutation { requestStockAdjustmentApproval(product_id: %d, quantity: 25, type: "manual") { id } }',
            $this->shirt->id,
        )]);

        $this->assertStringContainsString('sold by variant', (string) $response->json('errors.0.message'));
        $this->assertShirtUntouched();
    }
}
