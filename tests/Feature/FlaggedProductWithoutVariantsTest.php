<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductComponent;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Catalog\Services\KitSaleService;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Purchasing\Models\Supplier;
use App\Domains\Sales\Imports\OrdersImport;
use App\Domains\Sales\Models\Order;
use App\Domains\Stock\Services\StockReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * A product flagged has_variants that holds no variant (created with the
 * flag and no variants, or every variant deleted) keeps its stock on itself
 * (Product::stocksOnVariants()), so it is sold, bought and reserved by the
 * product. Once it has a variant, even an inactive one, it is sold by
 * variant and a product-level line is refused.
 */
final class FlaggedProductWithoutVariantsTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private User $admin;

    private Product $flagged;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        $this->markInstalled();
        $this->org = $this->makeOrganization('Shop');
        $this->admin = $this->makeAdmin($this->org);
        $this->flagged = $this->makeProduct($this->org, [
            'sku' => 'FLAG', 'name' => 'Flagged', 'stock' => 10, 'has_variants' => true,
        ]);
    }

    /** Give the flagged product one inactive variant: it is now sold by variant. */
    private function addInactiveVariant(): ProductVariant
    {
        return ProductVariant::create([
            'product_id' => $this->flagged->id, 'organization_id' => $this->org->id,
            'sku' => 'FLAG-OLD', 'title' => 'Old', 'option_values' => ['Size' => 'Old'],
            'price' => 10, 'stock' => 0, 'min_stock' => 0, 'is_active' => false, 'position' => 0,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function orderPayload(int $quantity = 2): array
    {
        return [
            'customer_name' => 'Walk-in',
            'status' => 'pending',
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->flagged->id, 'quantity' => $quantity, 'unit_price' => 10]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function poPayload(): array
    {
        $supplier = Supplier::create([
            'organization_id' => $this->org->id, 'name' => 'Mill', 'email' => 'mill@test.com', 'is_active' => true,
        ]);

        return [
            'supplier_id' => $supplier->id,
            'order_date' => now()->toDateString(),
            'currency' => 'USD',
            'items' => [['product_id' => $this->flagged->id, 'quantity' => 4, 'unit_cost' => 3]],
        ];
    }

    private function importOrders(): OrdersImport
    {
        $csv = "external_reference,order_date,product_sku,quantity,unit_price\n"
            ."IMP-FLAG,2026-01-05,FLAG,3,10\n";

        $import = new OrdersImport($this->admin);
        Excel::import($import, UploadedFile::fake()->createWithContent('orders.csv', $csv));

        return $import;
    }

    // ==================== ORDERS ====================

    public function test_web_order_store_sells_the_product_itself(): void
    {
        $this->actingAs($this->admin)
            ->post(route('orders.store'), $this->orderPayload())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('orders.index'));

        $this->assertSame(8, (int) $this->flagged->fresh()->stock);
        $this->assertDatabaseHas('order_items', [
            'product_id' => $this->flagged->id, 'product_variant_id' => null, 'quantity' => 2,
        ]);
    }

    public function test_web_order_update_sells_the_product_itself(): void
    {
        $order = Order::create([
            'organization_id' => $this->org->id, 'order_number' => 'ORD-FLAG', 'source' => 'manual',
            'customer_name' => 'C', 'status' => 'pending', 'subtotal' => 0, 'tax' => 0,
            'shipping' => 0, 'total' => 0, 'currency' => 'USD', 'order_date' => now(),
        ]);

        $this->actingAs($this->admin)
            ->put(route('orders.update', $order), $this->orderPayload())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('orders.index'));

        $this->assertSame(8, (int) $this->flagged->fresh()->stock);

        $this->addInactiveVariant();

        $this->actingAs($this->admin)
            ->put(route('orders.update', $order), $this->orderPayload(3))
            ->assertSessionHasErrors('items.0.product_variant_id');

        $this->assertSame(8, (int) $this->flagged->fresh()->stock);
    }

    public function test_web_order_store_refuses_a_product_line_once_a_variant_exists_even_inactive(): void
    {
        $this->addInactiveVariant();

        $this->actingAs($this->admin)
            ->post(route('orders.store'), $this->orderPayload())
            ->assertSessionHasErrors('items.0.product_variant_id');

        $this->assertSame(0, Order::count());
        $this->assertSame(10, (int) $this->flagged->fresh()->stock);
    }

    public function test_rest_order_store_sells_the_product_itself(): void
    {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/orders', $this->orderPayload())->assertStatus(201);

        $this->assertSame(8, (int) $this->flagged->fresh()->stock);
    }

    public function test_rest_order_store_refuses_a_product_line_once_a_variant_exists(): void
    {
        $this->addInactiveVariant();
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/orders', $this->orderPayload())->assertStatus(422);

        $this->assertSame(0, Order::count());
        $this->assertSame(10, (int) $this->flagged->fresh()->stock);
    }

    public function test_order_import_row_imports_the_product_itself(): void
    {
        $stats = $this->importOrders()->getStats();

        $this->assertSame(1, $stats['imported'], json_encode($stats['errors']));
        $this->assertSame(7, (int) $this->flagged->fresh()->stock);
    }

    public function test_order_import_row_needs_a_variant_once_a_variant_exists(): void
    {
        $this->addInactiveVariant();

        $stats = $this->importOrders()->getStats();

        $this->assertSame(0, $stats['imported']);
        $this->assertStringContainsString('sold by variant', $stats['errors'][0]['errors'][0]);
    }

    public function test_order_form_offers_the_product_as_sold_by_the_product(): void
    {
        $this->actingAs($this->admin)
            ->get(route('orders.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('products', function ($products) {
                $row = collect($products)->firstWhere('sku', 'FLAG');

                return $row['has_variants'] === false && $row['variants'] === [];
            }));
    }

    public function test_order_form_keeps_a_product_with_an_inactive_variant_sold_by_variant(): void
    {
        $this->addInactiveVariant();

        $this->actingAs($this->admin)
            ->get(route('orders.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('products', function ($products) {
                return collect($products)->firstWhere('sku', 'FLAG')['has_variants'] === true;
            }));
    }

    // ==================== PURCHASE ORDERS ====================

    public function test_web_po_store_saves_a_product_line(): void
    {
        $this->actingAs($this->admin)
            ->post(route('purchase-orders.store'), $this->poPayload())
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertDatabaseHas('purchase_order_items', [
            'product_id' => $this->flagged->id, 'product_variant_id' => null, 'quantity_ordered' => 4,
        ]);
    }

    public function test_web_po_update_saves_a_product_line(): void
    {
        $payload = $this->poPayload();
        $po = PurchaseOrder::create([
            'organization_id' => $this->org->id, 'supplier_id' => $payload['supplier_id'],
            'created_by' => $this->admin->id, 'po_number' => 'PO-FLAG', 'status' => PurchaseOrder::STATUS_DRAFT,
            'order_date' => now()->toDateString(), 'subtotal' => 0, 'tax' => 0, 'total' => 0, 'currency' => 'USD',
        ]);

        $this->actingAs($this->admin)
            ->put(route('purchase-orders.update', $po), $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertDatabaseHas('purchase_order_items', [
            'purchase_order_id' => $po->id, 'product_id' => $this->flagged->id, 'product_variant_id' => null, 'quantity_ordered' => 4,
        ]);

        $this->addInactiveVariant();

        $this->actingAs($this->admin)
            ->put(route('purchase-orders.update', $po), $payload)
            ->assertSessionHasErrors('items.0.product_variant_id');
    }

    public function test_web_po_store_refuses_a_product_line_once_a_variant_exists(): void
    {
        $this->addInactiveVariant();

        $this->actingAs($this->admin)
            ->post(route('purchase-orders.store'), $this->poPayload())
            ->assertSessionHasErrors('items.0.product_variant_id');

        $this->assertSame(0, PurchaseOrder::count());
    }

    public function test_po_form_offers_the_product_as_sold_by_the_product(): void
    {
        $this->actingAs($this->admin)
            ->get(route('purchase-orders.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('products', function ($products) {
                $row = collect($products)->firstWhere('sku', 'FLAG');

                return $row['has_variants'] === false && $row['variants'] === [];
            }));

        $this->addInactiveVariant();

        $this->actingAs($this->admin)
            ->get(route('purchase-orders.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('products', function ($products) {
                return collect($products)->firstWhere('sku', 'FLAG')['has_variants'] === true;
            }));
    }

    // ==================== RESERVATIONS ====================

    public function test_a_product_level_hold_is_taken_and_counted(): void
    {
        $reservations = app(StockReservationService::class);

        $reservations->reserve($this->flagged, null, 3, 'shop', 'CART-1');

        $this->assertSame(3, $reservations->reserved($this->flagged));
        $this->assertSame(7, $reservations->available($this->flagged));

        $listed = Product::whereKey($this->flagged->id)->get();
        $reservations->preloadReserved($listed);
        $this->assertSame(3, $listed->first()->reserved_stock);
        $this->assertSame(7, $listed->first()->available_stock);
    }

    public function test_a_product_level_hold_is_refused_once_a_variant_exists(): void
    {
        $this->addInactiveVariant();

        $this->expectException(InvalidArgumentException::class);

        app(StockReservationService::class)->reserve($this->flagged, null, 3, 'shop', 'CART-1');
    }

    // ==================== KITS ====================

    public function test_a_flagged_kit_and_a_flagged_component_without_variants_can_be_sold(): void
    {
        $component = $this->makeProduct($this->org, ['sku' => 'PART', 'name' => 'Part', 'stock' => 6, 'has_variants' => true]);
        $kit = $this->makeProduct($this->org, ['sku' => 'KIT', 'name' => 'Kit', 'type' => 'kit', 'stock' => 0, 'has_variants' => true]);
        ProductComponent::create(['parent_product_id' => $kit->id, 'component_product_id' => $component->id, 'quantity' => 2, 'sort_order' => 0]);

        $kits = app(KitSaleService::class);

        $this->assertNull($kits->problem($kit));
        $this->assertSame(3, $kits->available($kit));

        ProductVariant::create([
            'product_id' => $component->id, 'organization_id' => $this->org->id,
            'sku' => 'PART-OLD', 'title' => 'Old', 'option_values' => ['Size' => 'Old'],
            'price' => 10, 'stock' => 0, 'min_stock' => 0, 'is_active' => false, 'position' => 0,
        ]);

        $this->assertStringContainsString('which has variants', (string) $kits->problem($kit));
        $this->assertSame(0, $kits->available($kit));
    }

    public function test_a_kit_with_a_variant_is_still_refused(): void
    {
        $component = $this->makeProduct($this->org, ['sku' => 'PART', 'name' => 'Part', 'stock' => 6]);
        $kit = $this->makeProduct($this->org, ['sku' => 'KIT', 'name' => 'Kit', 'type' => 'kit', 'stock' => 0, 'has_variants' => true]);
        ProductComponent::create(['parent_product_id' => $kit->id, 'component_product_id' => $component->id, 'quantity' => 1, 'sort_order' => 0]);
        ProductVariant::create([
            'product_id' => $kit->id, 'organization_id' => $this->org->id,
            'sku' => 'KIT-OLD', 'title' => 'Old', 'option_values' => ['Size' => 'Old'],
            'price' => 10, 'stock' => 0, 'min_stock' => 0, 'is_active' => false, 'position' => 0,
        ]);

        $this->assertStringContainsString('has variants', (string) app(KitSaleService::class)->problem($kit));
    }
}
