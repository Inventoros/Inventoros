<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Mcp\Servers\InventorosServer;
use App\Mcp\Tools\CreateProductTool;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * A SKU is unique in the organization (unique index on organization_id +
 * sku). The web form refuses a taken SKU; REST, GraphQL and MCP used to
 * pass it on to the database, which failed with a 500 / internal error.
 */
class ProductSkuUniquenessApiTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private User $admin;

    private Product $taken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        $this->org = $this->makeOrganization('Acme');
        $this->admin = $this->makeAdmin($this->org);
        $this->taken = $this->makeProduct($this->org, ['sku' => 'TAKEN-1']);
    }

    public function test_rest_create_refuses_a_taken_sku(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $this->postJson('/api/v1/products', ['sku' => 'TAKEN-1', 'name' => 'Copy'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('sku');

        $this->assertSame(1, Product::where('sku', 'TAKEN-1')->count());
    }

    public function test_rest_update_refuses_a_taken_sku_but_keeps_its_own(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $other = $this->makeProduct($this->org, ['sku' => 'OTHER-1']);

        $this->putJson("/api/v1/products/{$other->id}", ['sku' => 'TAKEN-1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('sku');

        $this->putJson("/api/v1/products/{$other->id}", ['sku' => 'OTHER-1', 'name' => 'Renamed'])
            ->assertOk();

        $this->assertSame('OTHER-1', $other->fresh()->sku);
    }

    public function test_another_organizations_sku_is_free_to_use(): void
    {
        $this->makeProduct($this->makeOrganization('Other'), ['sku' => 'SHARED-1']);
        Sanctum::actingAs($this->admin, ['*']);

        $this->postJson('/api/v1/products', ['sku' => 'SHARED-1', 'name' => 'Mine'])
            ->assertCreated();
    }

    public function test_graphql_create_and_update_refuse_a_taken_sku(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $other = $this->makeProduct($this->org, ['sku' => 'OTHER-1']);

        $create = $this->postJson('/graphql', ['query' => 'mutation { createProduct(sku: "TAKEN-1", name: "Copy") { id } }']);
        $this->assertSame('validation', $create->json('errors.0.message'));
        $this->assertArrayHasKey('sku', $create->json('errors.0.extensions.validation'));

        $update = $this->postJson('/graphql', ['query' => "mutation { updateProduct(id: {$other->id}, sku: \"TAKEN-1\") { id } }"]);
        $this->assertSame('validation', $update->json('errors.0.message'));
        $this->assertArrayHasKey('sku', $update->json('errors.0.extensions.validation'));

        $keep = $this->postJson('/graphql', ['query' => "mutation { updateProduct(id: {$other->id}, sku: \"OTHER-1\", name: \"Renamed\") { name } }"]);
        $this->assertSame('Renamed', $keep->json('data.updateProduct.name'));

        $this->assertSame(1, Product::where('sku', 'TAKEN-1')->count());
        $this->assertSame('OTHER-1', $other->fresh()->sku);
    }

    public function test_mcp_create_product_refuses_a_taken_sku(): void
    {
        InventorosServer::actingAs($this->makeMember($this->org, ['create_products']))
            ->tool(CreateProductTool::class, ['sku' => 'TAKEN-1', 'name' => 'Copy'])
            ->assertHasErrors(['has already been taken']);

        $this->assertSame(1, Product::where('sku', 'TAKEN-1')->count());
    }
}
