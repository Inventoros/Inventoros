<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\Supplier;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Supplier contact details, terms and notes are behind view_suppliers on
 * every direct supplier surface. The product page and the GraphQL Product
 * type must not hand them to holders of view_products alone.
 */
final class ProductSupplierExposureTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Product $product;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        $this->org = Organization::factory()->create();
        $this->product = Product::create([
            'organization_id' => $this->org->id,
            'sku' => 'SUP-EXP-1', 'name' => 'Exposure widget',
            'price' => 10, 'currency' => 'USD', 'stock' => 5, 'min_stock' => 1,
            'is_active' => true,
        ]);
        $this->supplier = Supplier::create([
            'organization_id' => $this->org->id,
            'name' => 'Acme Supply', 'code' => 'ACME',
            'contact_name' => 'Pat Contact',
            'email' => 'secret-contact@acme.example',
            'phone' => '555-0199-SECRET',
            'address' => '1 Hidden Street',
            'website' => 'https://secret.acme.example',
            'payment_terms' => 'Net 45 secret terms',
            'notes' => 'internal notes secret',
            'rating' => 4,
            'is_active' => true,
        ]);
        $this->product->suppliers()->attach($this->supplier->id, [
            'supplier_sku' => 'AC-77', 'cost_price' => 4.5, 'lead_time_days' => 6,
            'minimum_order_quantity' => 12, 'is_primary' => true,
        ]);
    }

    /** @param array<int, string> $permissions */
    private function userWith(array $permissions, string $slug): User
    {
        $user = User::create([
            'name' => 'U '.$slug,
            'email' => $slug.'@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->org->id,
            'role' => 'member',
        ]);
        $role = Role::create([
            'name' => ucfirst($slug), 'slug' => $slug,
            'is_system' => false, 'permissions' => $permissions,
        ]);
        $user->roles()->syncWithoutDetaching([$role->id]);

        return $user;
    }

    private function assertNoSensitiveSupplierData(string $body): void
    {
        foreach (['secret-contact@acme.example', '555-0199-SECRET', '1 Hidden Street', 'secret.acme.example', 'Net 45 secret terms', 'internal notes secret', 'Pat Contact'] as $needle) {
            $this->assertStringNotContainsString($needle, $body);
        }
    }

    public function test_product_show_page_narrows_suppliers_without_view_suppliers(): void
    {
        $user = $this->userWith(['view_products'], 'picker');

        $response = $this->actingAs($user)->get(route('products.show', $this->product))->assertOk();

        $response->assertInertia(fn (Assert $page) => $page
            ->has('product.suppliers', 1)
            ->where('product.suppliers.0.id', $this->supplier->id)
            ->where('product.suppliers.0.name', 'Acme Supply')
            ->where('product.suppliers.0.pivot.supplier_sku', 'AC-77')
            ->where('product.suppliers.0.pivot.lead_time_days', 6)
            ->where('product.suppliers.0.pivot.is_primary', true)
            ->missing('product.suppliers.0.email')
            ->missing('product.suppliers.0.notes')
            ->missing('product.suppliers.0.payment_terms')
            ->missing('product.suppliers.0.phone'));
        $this->assertNoSensitiveSupplierData($response->getContent());
    }

    public function test_product_show_page_keeps_supplier_details_with_view_suppliers(): void
    {
        $user = $this->userWith(['view_products', 'view_suppliers'], 'buyer');

        $this->actingAs($user)->get(route('products.show', $this->product))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('product.suppliers.0.email', 'secret-contact@acme.example')
                ->where('product.suppliers.0.notes', 'internal notes secret'));
    }

    public function test_product_edit_page_narrows_suppliers_but_still_feeds_the_form(): void
    {
        $user = $this->userWith(['view_products', 'edit_products'], 'editor');

        $response = $this->actingAs($user)->get(route('products.edit', $this->product))->assertOk();

        $response->assertInertia(fn (Assert $page) => $page
            ->where('product.suppliers.0.id', $this->supplier->id)
            ->where('product.suppliers.0.pivot.supplier_sku', 'AC-77')
            ->where('product.suppliers.0.pivot.is_primary', true)
            ->has('product.suppliers.0.currency')
            ->missing('product.suppliers.0.email')
            ->missing('product.suppliers.0.notes'));
        $this->assertNoSensitiveSupplierData($response->getContent());
    }

    public function test_product_edit_page_keeps_supplier_details_with_view_suppliers(): void
    {
        $user = $this->userWith(['view_products', 'edit_products', 'view_suppliers'], 'editor-buyer');

        $this->actingAs($user)->get(route('products.edit', $this->product))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('product.suppliers.0.email', 'secret-contact@acme.example'));
    }

    private function gql(User $user): TestResponse
    {
        Sanctum::actingAs($user, ['*']);

        return $this->postJson('/graphql', ['query' => '{ products(limit: 10) { id suppliers { id name code email contact_name phone address full_address website payment_terms notes rating supplier_sku cost_price lead_time_days is_primary } } }']);
    }

    public function test_graphql_product_suppliers_hide_sensitive_fields_without_view_suppliers(): void
    {
        $response = $this->gql($this->userWith(['view_products'], 'gql-picker'));

        $response->assertJsonMissingPath('errors');
        $this->assertNoSensitiveSupplierData($response->getContent());
        $row = $response->json('data.products.0.suppliers.0');
        $this->assertSame('Acme Supply', $row['name']);
        $this->assertSame('AC-77', $row['supplier_sku']);
        $this->assertNull($row['email']);
        $this->assertNull($row['notes']);
        $this->assertNull($row['payment_terms']);
        $this->assertNull($row['rating']);
    }

    public function test_graphql_product_suppliers_keep_details_with_view_suppliers(): void
    {
        $response = $this->gql($this->userWith(['view_products', 'view_suppliers'], 'gql-buyer'));

        $row = $response->json('data.products.0.suppliers.0');
        $this->assertSame('secret-contact@acme.example', $row['email']);
        $this->assertSame('internal notes secret', $row['notes']);
        $this->assertSame(4, $row['rating']);
    }

    private function gqlWithToken(string $token): TestResponse
    {
        return $this->withToken($token)->postJson('/graphql', ['query' => '{ products(search: "SUP-EXP-1", limit: 10) { id suppliers { id name email contact_name phone address full_address website payment_terms notes rating supplier_sku } } }']);
    }

    public function test_graphql_product_suppliers_hide_sensitive_fields_from_a_token_without_view_suppliers(): void
    {
        // The owner may see suppliers, but this token was only given products.
        $user = $this->userWith(['view_products', 'view_suppliers'], 'scoped-token');
        $token = $user->createToken('products-only', ['view_products'])->plainTextToken;

        $response = $this->gqlWithToken($token)->assertJsonMissingPath('errors');

        $this->assertNoSensitiveSupplierData($response->getContent());
        $row = $response->json('data.products.0.suppliers.0');
        $this->assertSame('Acme Supply', $row['name']);
        $this->assertSame('AC-77', $row['supplier_sku']);
        $this->assertNull($row['email']);
        $this->assertNull($row['payment_terms']);
        $this->assertNull($row['notes']);
        $this->assertNull($row['rating']);
    }

    public function test_graphql_product_suppliers_keep_details_for_a_token_with_view_suppliers(): void
    {
        $user = $this->userWith(['view_products', 'view_suppliers'], 'full-token');
        $token = $user->createToken('products-and-suppliers', ['view_products', 'view_suppliers'])->plainTextToken;

        $this->gqlWithToken($token)
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('data.products.0.suppliers.0.email', 'secret-contact@acme.example')
            ->assertJsonPath('data.products.0.suppliers.0.payment_terms', 'Net 45 secret terms');
    }
}
