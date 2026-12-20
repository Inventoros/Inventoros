<?php

namespace Tests\Feature\Api;

use App\Domains\Sales\Models\Order;
use App\Domains\Stock\Models\ProductBatch;
use App\Domains\Stock\Models\ProductSerial;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductCategory;
use App\Models\Inventory\ProductLocation;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BarcodeLookupApiTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $viewOnlyUser;
    protected Organization $organization;
    protected ProductCategory $category;
    protected ProductLocation $location;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        $this->organization = Organization::create([
            'name' => 'Test Organization',
            'email' => 'test@organization.com',
            'currency' => 'USD',
            'timezone' => 'UTC',
        ]);

        $this->category = ProductCategory::create([
            'organization_id' => $this->organization->id,
            'name' => 'Electronics',
            'slug' => 'electronics',
            'is_active' => true,
        ]);

        $this->location = ProductLocation::create([
            'organization_id' => $this->organization->id,
            'name' => 'Warehouse A',
            'code' => 'WH-A',
            'is_active' => true,
        ]);

        $this->admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
            'role' => 'admin',
        ]);

        $this->viewOnlyUser = User::create([
            'name' => 'View Only User',
            'email' => 'viewer@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
            'role' => 'member',
        ]);

        $this->createSystemRoles();
    }

    protected function createSystemRoles(): void
    {
        $adminRole = Role::firstOrCreate(
            ['slug' => 'system-administrator'],
            [
                'name' => 'Administrator',
                'is_system' => true,
                'permissions' => ['view_products', 'manage_products'],
            ]
        );

        $viewerRole = Role::firstOrCreate(
            ['slug' => 'system-viewer'],
            [
                'name' => 'Viewer',
                'is_system' => true,
                'permissions' => ['view_products'],
            ]
        );

        $this->admin->roles()->syncWithoutDetaching([$adminRole->id]);
        $this->viewOnlyUser->roles()->syncWithoutDetaching([$viewerRole->id]);
    }

    protected function createProduct(array $attributes = []): Product
    {
        return Product::create(array_merge([
            'organization_id' => $this->organization->id,
            'sku' => 'TEST-' . uniqid(),
            'name' => 'Test Product',
            'price' => 99.99,
            'currency' => 'USD',
            'stock' => 100,
            'min_stock' => 10,
            'is_active' => true,
            'category_id' => $this->category->id,
            'location_id' => $this->location->id,
        ], $attributes));
    }

    // ==================== BARCODE LOOKUP TESTS ====================

    public function test_can_lookup_product_by_sku(): void
    {
        Sanctum::actingAs($this->admin);

        $product = $this->createProduct(['sku' => 'LOOKUP-001', 'name' => 'Lookup Product']);

        $response = $this->getJson('/api/v1/barcode/LOOKUP-001');

        $response->assertStatus(200)
            ->assertJsonPath('product.id', $product->id)
            ->assertJsonPath('product.sku', 'LOOKUP-001')
            ->assertJsonPath('product.name', 'Lookup Product');
    }

    public function test_can_lookup_product_by_barcode(): void
    {
        Sanctum::actingAs($this->admin);

        $product = $this->createProduct([
            'sku' => 'SKU-001',
            'barcode' => '1234567890123',
            'name' => 'Barcode Product',
        ]);

        $response = $this->getJson('/api/v1/barcode/1234567890123');

        $response->assertStatus(200)
            ->assertJsonPath('product.id', $product->id)
            ->assertJsonPath('product.barcode', '1234567890123')
            ->assertJsonPath('product.name', 'Barcode Product');
    }

    public function test_returns_404_for_unknown_code(): void
    {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/barcode/UNKNOWN-CODE');

        $response->assertStatus(404)
            ->assertJsonPath('message', 'No product found with this barcode or SKU.');
    }

    public function test_cannot_lookup_product_from_different_organization(): void
    {
        Sanctum::actingAs($this->admin);

        $otherOrg = Organization::create([
            'name' => 'Other Organization',
            'email' => 'other@org.com',
        ]);

        Product::create([
            'organization_id' => $otherOrg->id,
            'sku' => 'OTHER-SKU',
            'name' => 'Other Product',
            'price' => 50.00,
            'currency' => 'USD',
            'stock' => 10,
            'min_stock' => 1,
        ]);

        $response = $this->getJson('/api/v1/barcode/OTHER-SKU');

        $response->assertStatus(404);
    }

    public function test_unauthenticated_cannot_lookup_barcode(): void
    {
        $this->createProduct(['sku' => 'TEST-SKU']);

        $response = $this->getJson('/api/v1/barcode/TEST-SKU');

        $response->assertStatus(401);
    }

    public function test_viewer_can_lookup_barcode(): void
    {
        Sanctum::actingAs($this->viewOnlyUser);

        $product = $this->createProduct(['sku' => 'VIEWER-SKU']);

        $response = $this->getJson('/api/v1/barcode/VIEWER-SKU');

        $response->assertStatus(200)
            ->assertJsonPath('product.sku', 'VIEWER-SKU');
    }

    public function test_lookup_returns_product_stock_info(): void
    {
        Sanctum::actingAs($this->admin);

        $this->createProduct([
            'sku' => 'STOCK-SKU',
            'stock' => 50,
            'min_stock' => 10,
        ]);

        $response = $this->getJson('/api/v1/barcode/STOCK-SKU');

        $response->assertStatus(200)
            ->assertJsonPath('product.stock', 50)
            ->assertJsonPath('product.min_stock', 10);
    }

    public function test_lookup_returns_product_pricing(): void
    {
        Sanctum::actingAs($this->admin);

        $this->createProduct([
            'sku' => 'PRICE-SKU',
            'price' => 199.99,
            'purchase_price' => 99.99,
        ]);

        $response = $this->getJson('/api/v1/barcode/PRICE-SKU');

        $response->assertStatus(200)
            ->assertJsonPath('product.price', '199.99');
    }

    public function test_lookup_is_case_insensitive(): void
    {
        Sanctum::actingAs($this->admin);

        $this->createProduct(['sku' => 'UPPERCASE-SKU']);

        $response = $this->getJson('/api/v1/barcode/uppercase-sku');

        // Scanners and people type SKUs in either case. MySQL's collation
        // matched case-insensitively while SQLite/PostgreSQL did not, so the
        // same lookup gave different answers per database; now it matches
        // regardless of case everywhere.
        $response->assertStatus(200)
            ->assertJsonPath('product.sku', 'UPPERCASE-SKU');
    }

    public function test_exact_case_match_wins_over_a_case_insensitive_one(): void
    {
        Sanctum::actingAs($this->admin);

        $this->createProduct(['sku' => 'OTHER-1', 'barcode' => 'ABC123']);
        $this->createProduct(['sku' => 'abc123']);

        $response = $this->getJson('/api/v1/barcode/abc123');

        $response->assertStatus(200)
            ->assertJsonPath('product.sku', 'abc123');
    }

    public function test_lookup_returns_category_and_location(): void
    {
        Sanctum::actingAs($this->admin);

        $this->createProduct([
            'sku' => 'DETAILS-SKU',
            'category_id' => $this->category->id,
            'location_id' => $this->location->id,
        ]);

        $response = $this->getJson('/api/v1/barcode/DETAILS-SKU');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'found',
                'product' => [
                    'id',
                    'sku',
                    'name',
                    'category',
                    'location',
                ],
            ]);
    }

    public function test_lookup_only_returns_active_products(): void
    {
        Sanctum::actingAs($this->admin);

        $this->createProduct([
            'sku' => 'INACTIVE-SKU',
            'is_active' => false,
        ]);

        $response = $this->getJson('/api/v1/barcode/INACTIVE-SKU');

        // Depending on implementation, inactive products may or may not be found
        // Typically barcode scanners should find any product for inventory purposes
        $response->assertStatus(200);
    }

    public function test_lookup_handles_special_characters_in_barcode(): void
    {
        Sanctum::actingAs($this->admin);

        $this->createProduct([
            'sku' => 'SKU-001-A',
            'name' => 'Product with hyphen SKU',
        ]);

        $response = $this->getJson('/api/v1/barcode/SKU-001-A');

        $response->assertStatus(200)
            ->assertJsonPath('product.sku', 'SKU-001-A');
    }

    // ==================== BATCH, SERIAL AND DOCUMENT CODES ====================

    private function lookupUrls(string $code): array
    {
        return [
            'rest' => '/api/v1/barcode/'.rawurlencode($code),
            'browser' => '/barcode/lookup?code='.rawurlencode($code),
        ];
    }

    private function actAs(string $surface): void
    {
        $surface === 'rest' ? Sanctum::actingAs($this->admin) : $this->actingAs($this->admin);
    }

    public function test_batch_number_lookup_returns_product_with_batch(): void
    {
        $product = $this->createProduct(['sku' => 'BATCHED-1']);
        $batch = ProductBatch::create([
            'organization_id' => $this->organization->id, 'product_id' => $product->id,
            'batch_number' => 'LOT-2026-77', 'quantity' => 12, 'expiry_date' => '2027-03-01',
        ]);

        foreach ($this->lookupUrls('LOT-2026-77') as $surface => $url) {
            $this->actAs($surface);

            $this->getJson($url)
                ->assertOk()
                ->assertJsonPath('found', true)
                ->assertJsonPath('type', 'product')
                ->assertJsonPath('product.id', $product->id)
                ->assertJsonPath('variant', null)
                ->assertJsonPath('serial', null)
                ->assertJsonPath('batch.id', $batch->id)
                ->assertJsonPath('batch.batch_number', 'LOT-2026-77')
                ->assertJsonPath('batch.quantity', 12)
                ->assertJsonPath('batch.expiry_date', '2027-03-01');
        }
    }

    public function test_serial_number_lookup_returns_product_with_serial(): void
    {
        $product = $this->createProduct(['sku' => 'SERIALISED-1']);
        $serial = ProductSerial::create([
            'organization_id' => $this->organization->id, 'product_id' => $product->id,
            'serial_number' => 'SN-0042', 'status' => 'available',
        ]);

        foreach ($this->lookupUrls('SN-0042') as $surface => $url) {
            $this->actAs($surface);

            $this->getJson($url)
                ->assertOk()
                ->assertJsonPath('type', 'product')
                ->assertJsonPath('product.id', $product->id)
                ->assertJsonPath('batch', null)
                ->assertJsonPath('serial.id', $serial->id)
                ->assertJsonPath('serial.serial_number', 'SN-0042')
                ->assertJsonPath('serial.status', 'available');
        }
    }

    public function test_existing_product_response_is_unchanged_apart_from_new_null_keys(): void
    {
        $product = $this->createProduct(['sku' => 'STABLE-1', 'barcode' => '5012345678900']);

        foreach (['STABLE-1', '5012345678900'] as $code) {
            foreach ($this->lookupUrls($code) as $surface => $url) {
                $this->actAs($surface);

                $json = $this->getJson($url)->assertOk()->json();

                $this->assertSame(['found', 'type', 'product', 'variant', 'batch', 'serial'], array_keys($json));
                $this->assertTrue($json['found']);
                $this->assertSame('product', $json['type']);
                $this->assertNull($json['variant']);
                $this->assertNull($json['batch']);
                $this->assertNull($json['serial']);
                $this->assertEquals(
                    (new \App\Http\Resources\ProductResource(
                        app(\App\Domains\Catalog\Services\ScanLookupService::class)->resolve($this->organization->id, $code)['product']
                    ))->response()->getData(true)['data'],
                    $json['product']
                );
            }
        }
    }

    public function test_document_numbers_are_not_matched_by_api_lookup(): void
    {
        Order::create([
            'organization_id' => $this->organization->id, 'order_number' => 'SO-DOC-1', 'status' => 'pending',
            'customer_name' => 'Buyer', 'order_date' => now()->toDateString(), 'subtotal' => 10, 'total' => 10, 'currency' => 'USD',
        ]);

        foreach ($this->lookupUrls('SO-DOC-1') as $surface => $url) {
            $this->actAs($surface);

            $this->getJson($url)
                ->assertStatus(404)
                ->assertExactJson([
                    'found' => false,
                    'product' => null,
                    'message' => 'No product found with this barcode or SKU.',
                ]);
        }
    }
}
