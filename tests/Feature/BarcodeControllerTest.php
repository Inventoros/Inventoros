<?php

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductCategory;
use App\Models\Inventory\ProductLocation;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BarcodeControllerTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected Organization $organization;
    protected Product $product;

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

        $this->admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
            'role' => 'admin',
        ]);

        $category = ProductCategory::create([
            'organization_id' => $this->organization->id,
            'name' => 'Test Category',
            'slug' => 'test-category',
        ]);

        $this->product = Product::create([
            'organization_id' => $this->organization->id,
            'sku' => 'TEST-001',
            'name' => 'Test Product',
            'price' => 99.99,
            'currency' => 'USD',
            'stock' => 100,
            'min_stock' => 10,
            'category_id' => $category->id,
            'barcode' => '1234567890128',
        ]);

        $adminRole = Role::firstOrCreate(
            ['slug' => 'system-administrator'],
            [
                'name' => 'Administrator',
                'is_system' => true,
                'permissions' => ['view_products', 'edit_products'],
            ]
        );

        $this->admin->roles()->syncWithoutDetaching([$adminRole->id]);
    }

    public function test_admin_can_generate_barcode(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('products.barcode.generate', $this->product));

        $response->assertStatus(200);
    }

    public function test_admin_can_print_barcode(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('products.barcode.print', $this->product));

        $response->assertStatus(200);
    }

    public function test_admin_can_generate_random_barcode(): void
    {
        $response = $this->actingAs($this->admin)
            ->post(route('products.barcode.generate-random', $this->product));

        $response->assertStatus(200)
            ->assertJson(['message' => 'Barcode generated successfully']);
    }

    public function test_admin_can_bulk_print_barcodes(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('products.barcode.bulk-print', ['ids' => $this->product->id]));

        $response->assertStatus(200);
    }

    public function test_bulk_print_answers_ids_sent_as_a_list_with_400_not_500(): void
    {
        // ?ids[]=1 is a list, not the comma-separated text the page sends.
        $this->actingAs($this->admin)
            ->get(route('products.barcode.bulk-print').'?ids[]='.$this->product->id)
            ->assertStatus(400);
    }

    public function test_generate_from_sku_refuses_a_barcode_another_product_already_has(): void
    {
        // Only the digits of a SKU are used, so TEE-7 and MUG-7 give the same
        // EAN-13. A scan would then always find the first product.
        $tee = Product::create([
            'organization_id' => $this->organization->id,
            'sku' => 'TEE-7',
            'name' => 'Tee',
            'price' => 10,
            'stock' => 0,
            'min_stock' => 0,
        ]);
        $mug = Product::create([
            'organization_id' => $this->organization->id,
            'sku' => 'MUG-7',
            'name' => 'Mug',
            'price' => 10,
            'stock' => 0,
            'min_stock' => 0,
            'barcode' => 'MUG-OLD',
        ]);

        $barcode = $this->actingAs($this->admin)
            ->postJson(route('products.barcode.generate-from-sku', $tee))
            ->assertOk()
            ->json('barcode');

        $this->actingAs($this->admin)
            ->postJson(route('products.barcode.generate-from-sku', $mug))
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Tee'));

        $this->assertSame($barcode, $tee->fresh()->barcode);
        $this->assertSame('MUG-OLD', $mug->fresh()->barcode);

        // Generating it again for the product that has it is fine.
        $this->actingAs($this->admin)
            ->postJson(route('products.barcode.generate-from-sku', $tee))
            ->assertOk();
    }

    public function test_guest_cannot_access_barcode_routes(): void
    {
        $response = $this->get(route('products.barcode.generate', $this->product));

        $response->assertRedirect(route('login'));
    }
}
