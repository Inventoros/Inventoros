<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\Supplier;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\Purchasing\PurchaseOrderItem;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\PurchaseOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The lines of a purchase order and the totals stored on it stay in step,
 * whatever a client sends.
 */
final class PurchaseOrderLineIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private Supplier $supplier;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');
        $this->org = Organization::create(['name' => 'Lines', 'email' => 'l@lines.test', 'currency' => 'USD', 'timezone' => 'UTC']);
        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@lines.test', 'password' => bcrypt('password'),
            'organization_id' => $this->org->id, 'role' => 'admin',
        ]);
        $this->supplier = Supplier::create(['organization_id' => $this->org->id, 'name' => 'Acme', 'is_active' => true]);
        $this->product = Product::create([
            'organization_id' => $this->org->id, 'sku' => 'BOLT', 'name' => 'Bolt', 'price' => 1,
            'currency' => 'USD', 'stock' => 0, 'min_stock' => 0, 'is_active' => true,
        ]);
    }

    private function draft(): PurchaseOrder
    {
        return app(PurchaseOrderService::class)->create($this->org->id, $this->admin, [
            'supplier_id' => $this->supplier->id,
            'order_date' => now()->toDateString(),
            'currency' => 'USD',
            'items' => [['product_id' => $this->product->id, 'quantity' => 2, 'unit_cost' => '10.00']],
        ]);
    }

    public function test_an_update_that_names_the_same_line_twice_is_refused(): void
    {
        $po = $this->draft();
        $lineId = $po->items()->value('id');

        try {
            app(PurchaseOrderService::class)->update($po, $this->org->id, [
                'items' => [
                    ['id' => $lineId, 'product_id' => $this->product->id, 'quantity' => 5, 'unit_cost' => '10.00'],
                    ['id' => $lineId, 'product_id' => $this->product->id, 'quantity' => 7, 'unit_cost' => '10.00'],
                ],
            ], $this->admin);
            $this->fail('A line named twice was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items.1.id', $e->errors());
        }

        $po->refresh();
        $this->assertSame(1, $po->items()->count());
        $this->assertSame('20.00', $po->subtotal);
        $this->assertSame('20.00', $po->total);
    }

    public function test_the_web_form_reports_a_line_named_twice_as_a_validation_error(): void
    {
        $po = $this->draft();
        $lineId = $po->items()->value('id');

        $this->actingAs($this->admin)
            ->from(route('purchase-orders.edit', $po))
            ->put(route('purchase-orders.update', $po), [
                'supplier_id' => $this->supplier->id,
                'order_date' => now()->toDateString(),
                'currency' => 'USD',
                'items' => [
                    ['id' => $lineId, 'product_id' => $this->product->id, 'quantity' => 5, 'unit_cost' => '10.00'],
                    ['id' => $lineId, 'product_id' => $this->product->id, 'quantity' => 7, 'unit_cost' => '10.00'],
                ],
            ])
            ->assertRedirect(route('purchase-orders.edit', $po))
            ->assertSessionHasErrors('items.1.id');

        $this->assertSame('20.00', $po->fresh()->subtotal);
    }

    public function test_a_line_quantity_beyond_the_column_range_is_a_validation_error(): void
    {
        $line = ['product_id' => $this->product->id, 'quantity' => 2147483648, 'unit_cost' => '0.00'];
        $header = ['supplier_id' => $this->supplier->id, 'order_date' => now()->toDateString(), 'currency' => 'USD'];

        $this->actingAs($this->admin)
            ->post(route('purchase-orders.store'), $header + ['items' => [$line]])
            ->assertSessionHasErrors('items.0.quantity');
        $this->assertSame(0, PurchaseOrder::count());

        $po = $this->draft();
        $this->actingAs($this->admin)
            ->put(route('purchase-orders.update', $po), $header + ['items' => [$line]])
            ->assertSessionHasErrors('items.0.quantity');
        $this->assertSame(2, (int) $po->items()->value('quantity_ordered'));
    }

    /** A line on another organization's purchase order. */
    private function foreignLineId(): int
    {
        $other = Organization::create(['name' => 'Other', 'email' => 'o@other.test', 'currency' => 'USD', 'timezone' => 'UTC']);
        $otherSupplier = Supplier::create(['organization_id' => $other->id, 'name' => 'Other Supplier', 'is_active' => true]);
        $otherProduct = Product::create([
            'organization_id' => $other->id, 'sku' => 'NUT', 'name' => 'Nut', 'price' => 1,
            'currency' => 'USD', 'stock' => 0, 'min_stock' => 0, 'is_active' => true,
        ]);
        $po = PurchaseOrder::create([
            'organization_id' => $other->id, 'supplier_id' => $otherSupplier->id, 'po_number' => 'PO-OTHER',
            'status' => PurchaseOrder::STATUS_SENT, 'order_date' => now(), 'subtotal' => 5, 'tax' => 0,
            'shipping' => 0, 'total' => 5, 'currency' => 'USD',
        ]);

        return (int) $po->items()->create([
            'product_id' => $otherProduct->id, 'product_name' => 'Nut', 'sku' => 'NUT', 'quantity_ordered' => 5,
            'quantity_received' => 0, 'unit_cost' => 1, 'subtotal' => 5, 'tax' => 0, 'total' => 5,
        ])->id;
    }

    public function test_receiving_refuses_a_line_of_another_purchase_order(): void
    {
        $po = $this->draft();
        $po->forceFill(['status' => PurchaseOrder::STATUS_SENT])->save();
        $foreign = $this->foreignLineId();

        $this->actingAs($this->admin)
            ->post(route('purchase-orders.process-receiving', $po), [
                'items' => [['id' => $foreign, 'quantity_to_receive' => 5]],
            ])
            ->assertSessionHasErrors('items.0.id');

        $this->assertSame(0, (int) PurchaseOrderItem::whereKey($foreign)->value('quantity_received'));
    }

    public function test_an_edit_refuses_a_line_of_another_purchase_order(): void
    {
        $po = $this->draft();

        $this->actingAs($this->admin)
            ->put(route('purchase-orders.update', $po), [
                'supplier_id' => $this->supplier->id,
                'order_date' => now()->toDateString(),
                'currency' => 'USD',
                'items' => [['id' => $this->foreignLineId(), 'product_id' => $this->product->id, 'quantity' => 3, 'unit_cost' => '10.00']],
            ])
            ->assertSessionHasErrors('items.0.id');

        $this->assertSame(2, (int) $po->items()->value('quantity_ordered'));
    }

    public function test_the_currency_is_a_supported_code_stored_in_capitals(): void
    {
        $line = ['product_id' => $this->product->id, 'quantity' => 1, 'unit_cost' => '1.00'];
        $header = ['supplier_id' => $this->supplier->id, 'order_date' => now()->toDateString(), 'items' => [$line]];

        $this->actingAs($this->admin)
            ->post(route('purchase-orders.store'), $header + ['currency' => 'Z1'])
            ->assertSessionHasErrors('currency');
        $this->assertSame(0, PurchaseOrder::count());

        $this->actingAs($this->admin)
            ->post(route('purchase-orders.store'), $header + ['currency' => ' usd '])
            ->assertSessionHasNoErrors();
        $po = PurchaseOrder::firstOrFail();
        $this->assertSame('USD', $po->currency);

        $this->actingAs($this->admin)
            ->put(route('purchase-orders.update', $po), $header + ['currency' => 'Z1'])
            ->assertSessionHasErrors('currency');
        $this->assertSame('USD', $po->fresh()->currency);
    }

    public function test_an_edit_keeps_a_currency_the_purchase_order_already_has(): void
    {
        $po = $this->draft();
        $po->forceFill(['currency' => 'XTS'])->save();

        $this->actingAs($this->admin)
            ->put(route('purchase-orders.update', $po), [
                'supplier_id' => $this->supplier->id, 'order_date' => now()->toDateString(), 'currency' => 'XTS',
                'items' => [['product_id' => $this->product->id, 'quantity' => 4, 'unit_cost' => '1.00']],
            ])
            ->assertSessionHasNoErrors();
        $this->assertSame(4, (int) $po->items()->value('quantity_ordered'));
    }
}
