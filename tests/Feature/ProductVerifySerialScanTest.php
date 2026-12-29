<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mcp\Servers\InventorosServer;
use App\Mcp\Tools\CreateProductTool;
use App\Mcp\Tools\GetProductTool;
use App\Mcp\Tools\UpdateProductTool;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Whether Verify at the scan station asks for the serial of a serial-tracked
 * product: null (the default) and "required" ask for it, "optional" accepts
 * the product's plain barcode.
 */
final class ProductVerifySerialScanTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');
        $this->org = Organization::create(['name' => 'Serial Org', 'email' => 'serial@org.com', 'currency' => 'USD', 'timezone' => 'UTC']);
        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@serial.test', 'password' => bcrypt('password'),
            'organization_id' => $this->org->id, 'role' => 'admin',
        ]);
    }

    private function product(array $attributes = []): Product
    {
        return Product::create(array_merge([
            'organization_id' => $this->org->id, 'sku' => 'CAM-1', 'name' => 'Camera',
            'price' => 100, 'currency' => 'USD', 'stock' => 0, 'min_stock' => 0, 'is_active' => true,
            'tracking_type' => 'serial',
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function webPayload(array $overrides = []): array
    {
        return array_merge([
            'sku' => 'WEB-1', 'name' => 'Web product', 'price' => 10, 'currency' => 'USD',
            'stock' => 0, 'min_stock' => 0, 'is_active' => true, 'tracking_type' => 'serial',
        ], $overrides);
    }

    public function test_requires_serial_at_verify(): void
    {
        $this->assertTrue($this->product(['sku' => 'A'])->requiresSerialAtVerify());
        $this->assertTrue($this->product(['sku' => 'B', 'verify_serial_scan' => 'required'])->requiresSerialAtVerify());
        $this->assertFalse($this->product(['sku' => 'C', 'verify_serial_scan' => 'optional'])->requiresSerialAtVerify());
        $this->assertFalse($this->product(['sku' => 'D', 'tracking_type' => 'batch'])->requiresSerialAtVerify());
        $this->assertFalse($this->product(['sku' => 'E', 'tracking_type' => 'none', 'verify_serial_scan' => 'required'])->requiresSerialAtVerify());
        // Kits never ask for the serial at Verify.
        $kit = $this->product(['sku' => 'F', 'type' => 'kit', 'verify_serial_scan' => 'required']);
        $this->assertTrue($kit->isKit());
        $this->assertFalse($kit->requiresSerialAtVerify());
    }

    public function test_the_web_form_saves_and_clears_the_setting(): void
    {
        $this->actingAs($this->admin)
            ->post(route('products.store'), $this->webPayload(['verify_serial_scan' => 'optional']))
            ->assertSessionHasNoErrors();

        $product = Product::where('sku', 'WEB-1')->sole();
        $this->assertSame('optional', $product->verify_serial_scan);

        $this->actingAs($this->admin)
            ->put(route('products.update', $product), $this->webPayload(['verify_serial_scan' => null]))
            ->assertSessionHasNoErrors();

        $this->assertNull($product->fresh()->verify_serial_scan);
    }

    public function test_the_edit_page_receives_the_setting(): void
    {
        $product = $this->product(['verify_serial_scan' => 'optional']);

        $this->actingAs($this->admin)
            ->get(route('products.edit', $product))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('product.verify_serial_scan', 'optional'));
    }

    public function test_validation_accepts_only_required_optional_or_null(): void
    {
        foreach (['yes', 'none', 'REQUIRED', '1'] as $index => $bad) {
            $this->actingAs($this->admin)
                ->post(route('products.store'), $this->webPayload(['sku' => "BAD-{$index}", 'verify_serial_scan' => $bad]))
                ->assertSessionHasErrors('verify_serial_scan');
        }

        foreach (['required', 'optional', null] as $index => $good) {
            $this->actingAs($this->admin)
                ->post(route('products.store'), $this->webPayload(['sku' => "OK-{$index}", 'verify_serial_scan' => $good]))
                ->assertSessionHasNoErrors();
        }

        $this->assertSame('required', Product::where('sku', 'OK-0')->sole()->verify_serial_scan);
    }

    public function test_rest_api_reads_and_writes_the_setting(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $id = $this->postJson('/api/v1/products', ['sku' => 'API-1', 'name' => 'Api', 'price' => 10, 'tracking_type' => 'serial', 'verify_serial_scan' => 'optional'])
            ->assertCreated()
            ->assertJsonPath('data.verify_serial_scan', 'optional')
            ->json('data.id');

        $this->putJson("/api/v1/products/{$id}", ['verify_serial_scan' => 'required'])->assertOk()->assertJsonPath('data.verify_serial_scan', 'required');
        $this->putJson("/api/v1/products/{$id}", ['verify_serial_scan' => 'sometimes'])->assertUnprocessable()->assertJsonValidationErrors('verify_serial_scan');
        $this->putJson("/api/v1/products/{$id}", ['verify_serial_scan' => null])->assertOk()->assertJsonPath('data.verify_serial_scan', null);
        $this->getJson("/api/v1/products/{$id}")->assertJsonPath('data.verify_serial_scan', null);
    }

    public function test_graphql_reads_and_writes_the_setting(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $this->postJson('/graphql', ['query' => 'mutation { createProduct(sku: "GQL-1", name: "Gql", price: 10, tracking_type: "serial", verify_serial_scan: "optional") { id verify_serial_scan } }'])
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('data.createProduct.verify_serial_scan', 'optional');

        $id = Product::where('sku', 'GQL-1')->value('id');
        $this->postJson('/graphql', ['query' => sprintf('mutation { updateProduct(id: %d, verify_serial_scan: "required") { verify_serial_scan } }', $id)])
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('data.updateProduct.verify_serial_scan', 'required');

        $response = $this->postJson('/graphql', ['query' => sprintf('mutation { updateProduct(id: %d, verify_serial_scan: "maybe") { verify_serial_scan } }', $id)]);
        $this->assertArrayHasKey('verify_serial_scan', $response->json('errors.0.extensions.validation') ?? []);
        $this->assertSame('required', Product::find($id)->verify_serial_scan);
    }

    public function test_mcp_tools_read_and_write_the_setting(): void
    {
        InventorosServer::actingAs($this->admin)
            ->tool(CreateProductTool::class, ['sku' => 'MCP-1', 'name' => 'Mcp', 'price' => 10, 'tracking_type' => 'serial', 'verify_serial_scan' => 'optional'])
            ->assertOk()
            ->assertSee('"verify_serial_scan":"optional"');

        $product = Product::where('sku', 'MCP-1')->sole();
        $this->assertSame('optional', $product->verify_serial_scan);

        InventorosServer::actingAs($this->admin)
            ->tool(UpdateProductTool::class, ['id' => $product->id, 'verify_serial_scan' => 'required'])
            ->assertOk();
        $this->assertSame('required', $product->fresh()->verify_serial_scan);

        InventorosServer::actingAs($this->admin)
            ->tool(UpdateProductTool::class, ['id' => $product->id, 'verify_serial_scan' => 'maybe'])
            ->assertHasErrors();

        InventorosServer::actingAs($this->admin)
            ->tool(GetProductTool::class, ['id' => $product->id])
            ->assertOk()
            ->assertSee('"verify_serial_scan":"required"');
    }
}
