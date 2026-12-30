<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Http\Resources\StockAuditItemResource;
use App\Http\Resources\StockTransferItemResource;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductVariant;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockAuditItem;
use App\Models\Inventory\StockTransferItem;
use App\Models\Inventory\Supplier;
use App\Models\Order\Order;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * A product embedded in an order, purchase order, stock adjustment, stock
 * audit or transfer line, or in a supplier, is named (id, name, sku) unless
 * the user and the token hold view_products.
 */
final class NestedProductVisibilityTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private User $admin;

    private Product $product;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        $this->markInstalled();

        $this->org = $this->makeOrganization('Acme');
        $this->admin = $this->makeAdmin($this->org);
        $this->product = $this->makeProduct($this->org, ['stock' => 40, 'purchase_price' => 7.25, 'price' => 20, 'notes' => 'PRODUCT-NOTES-SECRET']);

        $this->actingAs($this->admin);
        $this->order = app(OrderService::class)->create([
            'customer_name' => 'Buyer', 'status' => 'delivered', 'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->product->id, 'quantity' => 4, 'unit_price' => 10]],
        ], $this->admin);
        auth()->forgetGuards();
    }

    /** @param array<int, string> $abilities */
    private function token(array $abilities): string
    {
        return $this->admin->createToken('scoped', $abilities)->plainTextToken;
    }

    private function assertSummary(TestResponse $response, string $path): void
    {
        $response->assertOk()
            ->assertJsonPath("{$path}.id", $this->product->id)
            ->assertJsonPath("{$path}.name", $this->product->name)
            ->assertJsonPath("{$path}.sku", $this->product->sku);
        $this->assertSame(['id', 'name', 'sku'], array_keys($response->json($path)));
        $response->assertDontSee('PRODUCT-NOTES-SECRET', false);
    }

    private function purchaseOrder(): PurchaseOrder
    {
        $supplier = Supplier::create(['organization_id' => $this->org->id, 'name' => 'Acme Supply', 'is_active' => true]);
        $supplier->products()->attach($this->product->id, ['cost_price' => 7.25]);
        $po = PurchaseOrder::create([
            'organization_id' => $this->org->id, 'supplier_id' => $supplier->id, 'po_number' => 'PO-NP-1',
            'status' => 'sent', 'order_date' => now()->toDateString(), 'subtotal' => 10, 'tax' => 0, 'total' => 10, 'currency' => 'USD',
        ]);
        $po->items()->create([
            'product_id' => $this->product->id, 'product_name' => $this->product->name, 'quantity_ordered' => 1,
            'quantity_received' => 0, 'unit_cost' => 10, 'subtotal' => 10, 'tax' => 0, 'total' => 10,
        ]);

        return $po;
    }

    public function test_supplier_products_are_named_only_for_a_token_without_view_products(): void
    {
        $supplierId = $this->purchaseOrder()->supplier_id;

        $this->assertSummary(
            $this->withToken($this->token(['view_suppliers']))->getJson("/api/v1/suppliers/{$supplierId}"),
            'data.products.0',
        );
    }

    public function test_purchase_order_lines_name_the_product_only_without_view_products(): void
    {
        $po = $this->purchaseOrder();

        $this->assertSummary(
            $this->withToken($this->token(['view_purchase_orders']))->getJson("/api/v1/purchase-orders/{$po->id}"),
            'data.items.0.product',
        );
    }

    public function test_order_lines_name_the_product_only_without_view_products(): void
    {
        $this->assertSummary(
            $this->withToken($this->token(['view_orders']))->getJson("/api/v1/orders/{$this->order->id}"),
            'data.items.0.product',
        );
    }

    public function test_stock_adjustments_name_the_product_only_for_a_role_without_view_products(): void
    {
        $adjustment = StockAdjustment::where('product_id', $this->product->id)->firstOrFail();
        $clerk = $this->makeMember($this->org, ['manage_stock']);

        $this->assertSummary(
            $this->withToken($clerk->createToken('stock')->plainTextToken)->getJson("/api/v1/stock-adjustments/{$adjustment->id}"),
            'data.product',
        );
    }

    public function test_nested_products_stay_whole_with_view_products(): void
    {
        $po = $this->purchaseOrder();

        $response = $this->withToken($this->token(['view_purchase_orders', 'view_products']))->getJson("/api/v1/purchase-orders/{$po->id}")
            ->assertOk()
            ->assertJsonPath('data.items.0.product.notes', 'PRODUCT-NOTES-SECRET');
        $this->assertEquals(7.25, $response->json('data.items.0.product.purchase_price'));
    }

    public function test_transfer_and_audit_lines_name_the_variant_only_without_view_products(): void
    {
        $variant = ProductVariant::create([
            'organization_id' => $this->org->id, 'product_id' => $this->product->id, 'sku' => 'VAR-1', 'title' => 'Large',
            'option_values' => ['Size' => 'Large'], 'price' => 20, 'purchase_price' => 7.25, 'stock' => 3, 'is_active' => true,
        ]);
        $request = Request::create('/api/v1/x');
        $request->setUserResolver(fn () => $this->makeMember($this->org, ['transfer_stock', 'view_stock_audits']));

        $transferLine = new StockTransferItem(['product_id' => $this->product->id, 'product_variant_id' => $variant->id, 'quantity' => 1]);
        $transferLine->setRelation('variant', $variant);
        $auditLine = new StockAuditItem(['product_id' => $this->product->id, 'product_variant_id' => $variant->id]);
        $auditLine->setRelation('variant', $variant)->setRelation('product', $this->product);

        $transfer = json_decode((new StockTransferItemResource($transferLine))->toResponse($request)->getContent(), true)['data'];
        $audit = json_decode((new StockAuditItemResource($auditLine))->toResponse($request)->getContent(), true)['data'];

        $this->assertSame(['id' => $variant->id, 'title' => 'Large', 'sku' => 'VAR-1'], $transfer['variant']);
        $this->assertSame(['id' => $variant->id, 'title' => 'Large', 'sku' => 'VAR-1'], $audit['variant']);
        $this->assertSame(['id', 'name', 'sku'], array_keys($audit['product']));
    }
}
