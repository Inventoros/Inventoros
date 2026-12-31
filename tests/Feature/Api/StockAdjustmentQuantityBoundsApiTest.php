<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductVariant;
use App\Models\Inventory\StockAdjustment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * A stock adjustment is a non-zero signed change that fits the 32-bit stock
 * columns. The web form, MCP adjust_stock and the GraphQL approval request
 * refused zero; REST and GraphQL createStockAdjustment booked an empty
 * ledger row, and REST took any size and any length of notes.
 */
class StockAdjustmentQuantityBoundsApiTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private User $admin;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        $this->org = $this->makeOrganization('Acme');
        $this->admin = $this->makeAdmin($this->org);
        $this->product = $this->makeProduct($this->org, ['stock' => 10]);
        Sanctum::actingAs($this->admin, ['*']);
    }

    public function test_rest_refuses_a_zero_or_oversized_quantity_and_long_notes(): void
    {
        foreach ([0, 2147483648, -2147483649] as $quantity) {
            $this->postJson('/api/v1/stock-adjustments', ['product_id' => $this->product->id, 'quantity' => $quantity, 'type' => 'manual'])
                ->assertStatus(422)
                ->assertJsonValidationErrors('quantity');
        }

        $this->postJson('/api/v1/stock-adjustments', ['product_id' => $this->product->id, 'quantity' => 1, 'type' => 'manual', 'notes' => str_repeat('n', 5001)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('notes');

        $this->assertSame(0, StockAdjustment::count());

        $this->postJson('/api/v1/stock-adjustments', ['product_id' => $this->product->id, 'quantity' => -3, 'type' => 'manual'])
            ->assertCreated();
        $this->assertSame(7, $this->product->fresh()->stock);
    }

    public function test_rest_variant_adjustment_refuses_a_zero_quantity(): void
    {
        $product = $this->makeProduct($this->org, ['stock' => 0, 'has_variants' => true]);
        $variant = ProductVariant::create([
            'organization_id' => $this->org->id, 'product_id' => $product->id, 'sku' => 'V-1',
            'title' => 'Large', 'option_values' => ['Size' => 'L'], 'stock' => 4, 'is_active' => true,
        ]);

        $this->postJson("/api/v1/products/{$product->id}/variants/{$variant->id}/adjust-stock", ['quantity' => 0, 'type' => 'recount'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('quantity');

        $this->assertSame(0, StockAdjustment::count());
    }

    public function test_graphql_refuses_a_zero_quantity(): void
    {
        $response = $this->postJson('/graphql', ['query' => "mutation { createStockAdjustment(product_id: {$this->product->id}, quantity: 0, type: \"manual\") { id } }"]);

        $this->assertSame('validation', $response->json('errors.0.message'));
        $this->assertArrayHasKey('quantity', $response->json('errors.0.extensions.validation'));
        $this->assertSame(0, StockAdjustment::count());
    }
}
