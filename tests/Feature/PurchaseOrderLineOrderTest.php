<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\Supplier;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Purchase order lines are listed by id whatever order the database happens to
 * read rows in.
 */
class PurchaseOrderLineOrderTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('PRAGMA reverse_unordered_selects = OFF');
        }

        parent::tearDown();
    }

    public function test_rest_and_graphql_list_lines_by_id(): void
    {
        SystemSetting::set('installed', true, 'boolean');
        $org = Organization::create(['name' => 'Lines', 'email' => 'l@lines.test', 'currency' => 'USD', 'timezone' => 'UTC']);
        $admin = User::create([
            'name' => 'Admin', 'email' => 'admin@lines.test', 'password' => bcrypt('password'),
            'organization_id' => $org->id, 'role' => 'admin',
        ]);
        $supplier = Supplier::create(['organization_id' => $org->id, 'name' => 'Acme', 'is_active' => true]);
        $po = PurchaseOrder::create([
            'organization_id' => $org->id, 'supplier_id' => $supplier->id, 'created_by' => $admin->id,
            'po_number' => 'PO-LINES', 'status' => PurchaseOrder::STATUS_DRAFT, 'order_date' => now(),
            'subtotal' => 0, 'tax' => 0, 'shipping' => 0, 'total' => 0, 'currency' => 'USD',
        ]);
        foreach (['First', 'Second', 'Third'] as $name) {
            $product = Product::create([
                'organization_id' => $org->id, 'sku' => $name, 'name' => $name, 'price' => 1,
                'currency' => 'USD', 'stock' => 0, 'min_stock' => 0, 'is_active' => true,
            ]);
            $po->items()->create([
                'product_id' => $product->id, 'product_name' => $name, 'sku' => $name, 'quantity_ordered' => 1, 'quantity_received' => 0,
                'unit_cost' => 1, 'subtotal' => 1, 'tax' => 0, 'total' => 1,
            ]);
        }

        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('PRAGMA reverse_unordered_selects = ON');
        }
        Sanctum::actingAs($admin, ['*']);
        $expected = ['First', 'Second', 'Third'];

        $rest = $this->getJson("/api/v1/purchase-orders/{$po->id}")->assertOk()->json('data.items');
        $this->assertSame($expected, array_column($rest, 'product_name'));

        $graphql = $this->postJson('/graphql', ['query' => "{ purchaseOrder(id: {$po->id}) { items { product_name } } }"])
            ->assertJsonMissingPath('errors')->json('data.purchaseOrder.items');
        $this->assertSame($expected, array_column($graphql, 'product_name'));
    }
}
