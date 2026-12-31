<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Mcp\Servers\InventorosServer;
use App\Mcp\Tools\CreateProductTool;
use App\Mcp\Tools\UpdateProductTool;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * Product and variant prices are decimal(10, 2) columns and stock counts
 * 32-bit integers. A larger value used to pass validation on REST, GraphQL
 * and MCP and fail as a database error on MySQL and PostgreSQL.
 */
class ProductColumnBoundsApiTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        $this->org = $this->makeOrganization('Acme');
        $this->admin = $this->makeAdmin($this->org);
    }

    public function test_rest_product_writes_refuse_values_past_the_columns(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $this->postJson('/api/v1/products', ['sku' => 'B-1', 'name' => 'Big', 'price' => 100000000, 'min_stock' => 2147483648])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['price', 'min_stock']);

        $product = $this->makeProduct($this->org);
        $this->putJson("/api/v1/products/{$product->id}", ['purchase_price' => 100000000])
            ->assertStatus(422)
            ->assertJsonValidationErrors('purchase_price');

        $this->postJson('/api/v1/products', ['sku' => 'B-2', 'name' => 'Edge', 'price' => 99999999.99, 'min_stock' => 2147483647])
            ->assertCreated();
    }

    public function test_rest_variant_writes_refuse_values_past_the_columns(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $product = $this->makeProduct($this->org, ['stock' => 0]);

        $this->postJson("/api/v1/products/{$product->id}/variants", ['option_values' => ['Size' => 'L'], 'price' => 100000000, 'weight' => 10000000])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['price', 'weight']);

        $this->postJson("/api/v1/products/{$product->id}/variants/bulk", ['variants' => [['option_values' => ['Size' => 'L'], 'stock' => 2147483648]]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('variants.0.stock');

        $this->assertSame(0, $product->variants()->count());
    }

    public function test_graphql_product_writes_refuse_a_price_past_the_column(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $response = $this->postJson('/graphql', ['query' => 'mutation { createProduct(sku: "G-1", name: "Big", price: 100000000) { id } }']);

        $this->assertSame('validation', $response->json('errors.0.message'));
        $this->assertArrayHasKey('price', $response->json('errors.0.extensions.validation'));
        $this->assertDatabaseMissing('products', ['sku' => 'G-1']);
    }

    public function test_mcp_product_writes_refuse_values_past_the_columns(): void
    {
        $member = $this->makeMember($this->org, ['create_products', 'edit_products']);

        InventorosServer::actingAs($member)
            ->tool(CreateProductTool::class, ['sku' => 'M-1', 'name' => 'Big', 'selling_price' => 100000000])
            ->assertHasErrors(['selling price']);

        $product = $this->makeProduct($this->org, ['reorder_point' => 5]);
        InventorosServer::actingAs($member)
            ->tool(UpdateProductTool::class, ['id' => $product->id, 'reorder_point' => 2147483648])
            ->assertHasErrors(['reorder point']);

        $this->assertDatabaseMissing('products', ['sku' => 'M-1']);
        $this->assertSame(5, (int) Product::find($product->id)->reorder_point);
    }
}
