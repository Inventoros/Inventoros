<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Models\SystemSetting;
use App\Domains\Stock\Models\ProductBatch;
use App\Domains\Stock\Models\ProductSerial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A new serial- or batch-tracked product may start with stock that has no
 * serial or batch records (as PO receipts do). It is allowed, never refused,
 * but the product form warns after saving and the product page shows how
 * many units have no record.
 */
final class TrackedOpeningStockTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');
        $this->org = Organization::create(['name' => 'Org', 'email' => 'o@org.com', 'currency' => 'USD', 'timezone' => 'UTC']);
        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@org.test', 'password' => bcrypt('password'),
            'organization_id' => $this->org->id, 'role' => 'admin',
        ]);
    }

    public function test_the_web_form_warns_when_a_new_serial_product_starts_with_stock(): void
    {
        $this->actingAs($this->admin)
            ->post(route('products.store'), $this->payload(['sku' => 'SER', 'tracking_type' => 'serial', 'stock' => 5]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success')
            ->assertSessionHas('warning', fn ($warning) => is_string($warning)
                && str_contains($warning, '5') && str_contains($warning, 'serial records'));

        $this->assertSame(5, (int) Product::where('sku', 'SER')->sole()->stock);
    }

    public function test_the_web_form_warns_for_a_new_batch_product_with_stock(): void
    {
        $this->actingAs($this->admin)
            ->post(route('products.store'), $this->payload(['sku' => 'LOT', 'tracking_type' => 'batch', 'stock' => 3]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warning', fn ($warning) => is_string($warning) && str_contains($warning, 'batch records'));
    }

    public function test_no_warning_without_stock_or_without_tracking(): void
    {
        $this->actingAs($this->admin)
            ->post(route('products.store'), $this->payload(['sku' => 'SER-0', 'tracking_type' => 'serial', 'stock' => 0]))
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('warning');

        $this->actingAs($this->admin)
            ->post(route('products.store'), $this->payload(['sku' => 'PLAIN', 'tracking_type' => 'none', 'stock' => 9]))
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('warning');
    }

    public function test_the_product_page_shows_the_units_with_no_serial_record(): void
    {
        $product = $this->product('SER', 'serial', 5);
        $this->serial($product, 'SN-1', ProductSerial::STATUS_AVAILABLE);
        $this->serial($product, 'SN-2', ProductSerial::STATUS_AVAILABLE);
        // A sold serial is not on hand, so it does not cover a unit.
        $this->serial($product, 'SN-3', ProductSerial::STATUS_SOLD);

        $this->actingAs($this->admin)->get(route('products.show', $product))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('untrackedUnits', 3));
    }

    public function test_the_product_page_shows_the_units_with_no_batch_record(): void
    {
        $product = $this->product('LOT', 'batch', 10);
        ProductBatch::create(['organization_id' => $this->org->id, 'product_id' => $product->id, 'batch_number' => 'L1', 'quantity' => 4]);

        $this->actingAs($this->admin)->get(route('products.show', $product))
            ->assertInertia(fn ($page) => $page->where('untrackedUnits', 6));
    }

    public function test_no_figure_when_records_cover_the_stock_or_the_product_is_untracked(): void
    {
        $covered = $this->product('LOT', 'batch', 2);
        // More tracked than recorded is drift the other way, not untracked units.
        ProductBatch::create(['organization_id' => $this->org->id, 'product_id' => $covered->id, 'batch_number' => 'L1', 'quantity' => 5]);
        $plain = $this->product('PLAIN', 'none', 8);

        $this->actingAs($this->admin)->get(route('products.show', $covered))
            ->assertInertia(fn ($page) => $page->where('untrackedUnits', 0));
        $this->actingAs($this->admin)->get(route('products.show', $plain))
            ->assertInertia(fn ($page) => $page->where('untrackedUnits', 0));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'sku' => 'WEB-1', 'name' => 'Web product', 'price' => 10, 'currency' => 'USD',
            'stock' => 0, 'min_stock' => 0, 'is_active' => true, 'tracking_type' => 'none',
        ], $overrides);
    }

    private function product(string $sku, string $tracking, int $stock): Product
    {
        return Product::create([
            'organization_id' => $this->org->id, 'sku' => $sku, 'name' => 'Product '.$sku,
            'price' => 10, 'currency' => 'USD', 'stock' => $stock, 'min_stock' => 0,
            'is_active' => true, 'tracking_type' => $tracking,
        ]);
    }

    private function serial(Product $product, string $number, string $status): void
    {
        ProductSerial::create([
            'organization_id' => $this->org->id, 'product_id' => $product->id,
            'serial_number' => $number, 'status' => $status,
        ]);
    }
}
