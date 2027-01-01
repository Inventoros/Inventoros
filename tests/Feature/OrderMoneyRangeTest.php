<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Imports\OrdersImport;
use App\Mcp\Servers\InventorosServer;
use App\Mcp\Tools\CreateOrderTool;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Order\Order;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * Order amounts are stored as decimal(10,2) and quantities as integers. A
 * figure larger than the column holds, entered or computed (quantity times
 * price, the order total), is refused as a validation error on every
 * surface instead of failing the insert with a database error.
 */
final class OrderMoneyRangeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');
        $org = Organization::create(['name' => 'Big', 'email' => 'big@org.com', 'currency' => 'USD', 'timezone' => 'UTC']);
        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@big.test', 'password' => bcrypt('x'),
            'organization_id' => $org->id, 'role' => 'admin',
        ]);
        $this->product = Product::create([
            'organization_id' => $org->id, 'sku' => 'BIG-1', 'name' => 'Item',
            'price' => 10, 'currency' => 'USD', 'stock' => 100, 'min_stock' => 0, 'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<int, array<string, mixed>>|null  $items
     * @return array<string, mixed>
     */
    private function webOrder(array $overrides = [], ?array $items = null): array
    {
        return $overrides + [
            'customer_name' => 'Web', 'status' => 'pending', 'order_date' => now()->toDateString(),
            'items' => $items ?? [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => '10.00']],
        ];
    }

    /** @return array<string, mixed> */
    private function line(int $quantity, string $unitPrice, array $extra = []): array
    {
        return $extra + ['product_id' => $this->product->id, 'quantity' => $quantity, 'unit_price' => $unitPrice];
    }

    public function test_web_create_refuses_amounts_larger_than_an_order_holds(): void
    {
        $this->actingAs($this->admin);

        $this->post(route('orders.store'), $this->webOrder([], [$this->line(1, '100000000.00')]))->assertSessionHasErrors('items.0.unit_price');
        $this->post(route('orders.store'), $this->webOrder([], [$this->line(1, '10', ['tax' => '100000000'])]))->assertSessionHasErrors('items.0.tax');
        $this->post(route('orders.store'), $this->webOrder([], [$this->line(2147483648, '0')]))->assertSessionHasErrors('items.0.quantity');
        $this->post(route('orders.store'), $this->webOrder(['tax' => '100000000', 'shipping' => '100000000']))->assertSessionHasErrors(['tax', 'shipping']);

        // Each figure fits, but quantity times price does not.
        $this->post(route('orders.store'), $this->webOrder([], [$this->line(20, '9999999.99')]))->assertSessionHasErrors('items.0.quantity');
        // Each line fits, but the order total does not.
        $this->post(route('orders.store'), $this->webOrder([], [$this->line(1, '60000000'), $this->line(1, '60000000')]))->assertSessionHasErrors('items');

        $this->assertSame(0, Order::count());

        $this->post(route('orders.store'), $this->webOrder(['shipping' => '0.01'], [$this->line(1, '99999999.98')]))->assertSessionHasNoErrors();
        $this->assertSame('99999999.99', (string) Order::sole()->total);
    }

    public function test_web_update_refuses_amounts_larger_than_an_order_holds(): void
    {
        $order = app(OrderService::class)->create($this->webOrder(), $this->admin);
        $this->actingAs($this->admin);

        $this->put(route('orders.update', $order), $this->webOrder(['shipping' => '100000000']))->assertSessionHasErrors('shipping');
        $this->put(route('orders.update', $order), $this->webOrder([], [$this->line(20, '9999999.99')]))->assertSessionHasErrors('items.0.quantity');
        $this->put(route('orders.update', $order), $this->webOrder(['shipping' => '99999999'], [$this->line(1, '10')]))->assertSessionHasErrors('items');

        $this->assertSame('10.00', (string) $order->fresh()->total);
        $this->assertSame(99, (int) $this->product->fresh()->stock);
    }

    public function test_web_order_text_longer_than_its_column_is_a_field_error(): void
    {
        // customer_address and notes are TEXT columns (64 KB on MySQL), so a
        // longer value failed the insert instead of coming back to the form.
        $tooLong = ['customer_address' => str_repeat('a', 70000), 'notes' => str_repeat('n', 70000)];
        $this->actingAs($this->admin);

        $this->post(route('orders.store'), $this->webOrder($tooLong))->assertSessionHasErrors(array_keys($tooLong));
        $this->assertSame(0, Order::count());

        $order = app(OrderService::class)->create($this->webOrder(['notes' => 'Kept']), $this->admin);
        $this->put(route('orders.update', $order), $this->webOrder($tooLong))->assertSessionHasErrors(array_keys($tooLong));
        $this->assertSame('Kept', $order->fresh()->notes);
    }

    public function test_a_long_order_address_or_note_saved_elsewhere_can_be_resaved_unchanged(): void
    {
        // PostgreSQL and SQLite hold TEXT past 16,000 characters, so a longer
        // value written by an import or another surface must not make the
        // edit form unsavable while it is left as it is.
        $long = str_repeat('x', 20000);
        $this->actingAs($this->admin);
        $order = app(OrderService::class)->create($this->webOrder(), $this->admin);
        $order->forceFill(['customer_address' => $long, 'notes' => $long])->save();

        $this->put(route('orders.update', $order), $this->webOrder(['customer_name' => 'Renamed', 'customer_address' => $long, 'notes' => $long]))
            ->assertSessionHasNoErrors();
        $this->assertSame('Renamed', $order->fresh()->customer_name);

        $this->put(route('orders.update', $order), $this->webOrder(['notes' => $long.'y']))->assertSessionHasErrors('notes');
    }

    public function test_web_order_date_outside_its_timestamp_column_is_a_field_error(): void
    {
        // order_date is a TIMESTAMP column: MySQL and MariaDB hold 1970 to
        // January 2038 and fail the insert for a typed year such as 2205.
        $this->actingAs($this->admin);

        $this->post(route('orders.store'), $this->webOrder(['order_date' => '2205-03-01']))->assertSessionHasErrors('order_date');
        $this->post(route('orders.store'), $this->webOrder(['order_date' => '1925-03-01']))->assertSessionHasErrors('order_date');
        $this->assertSame(0, Order::count());

        $order = app(OrderService::class)->create($this->webOrder(), $this->admin);
        $this->put(route('orders.update', $order), $this->webOrder(['order_date' => '2205-03-01']))->assertSessionHasErrors('order_date');
        $this->put(route('orders.update', $order), $this->webOrder(['order_date' => '2038-01-18']))->assertSessionHasNoErrors();
    }

    public function test_rest_refuses_amounts_larger_than_an_order_holds(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $this->postJson('/api/v1/orders', ['customer_name' => 'Api', 'items' => [$this->line(1, '100000000', ['tax' => 100000000])]])
            ->assertStatus(422)->assertJsonValidationErrors(['items.0.unit_price', 'items.0.tax']);
        $this->postJson('/api/v1/orders', ['customer_name' => 'Api', 'items' => [$this->line(20, '9999999.99')]])
            ->assertStatus(422)->assertJsonValidationErrors('items.0.quantity');

        $this->assertSame(0, Order::count());
    }

    public function test_graphql_and_mcp_refuse_amounts_larger_than_an_order_holds(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $query = sprintf(
            'mutation { createOrder(customer_name: "Gql", items: [{product_id: %d, quantity: 20, unit_price: 9999999.99}]) { id } }',
            $this->product->id,
        );
        $this->assertNotEmpty($this->postJson('/graphql', ['query' => $query])->json('errors'));

        InventorosServer::actingAs($this->admin)
            ->tool(CreateOrderTool::class, ['customer_name' => 'Mcp', 'items' => [$this->line(1, '100000000')]])
            ->assertHasErrors();
        InventorosServer::actingAs($this->admin)
            ->tool(CreateOrderTool::class, ['customer_name' => 'Mcp', 'items' => [$this->line(20, '9999999.99')]])
            ->assertHasErrors();

        $this->assertSame(0, Order::count());
    }

    public function test_import_reports_amounts_larger_than_an_order_holds_as_row_errors(): void
    {
        $csv = "external_reference,order_date,product_sku,quantity,unit_price,unit_cost,line_tax,order_tax,order_shipping\n"
            ."IMP-1,2026-01-05,BIG-1,1,10,100000000,,,\n"
            ."IMP-2,2026-01-05,BIG-1,1,100000000,,,,\n"
            ."IMP-3,2026-01-05,BIG-1,1,10,,,100000000,100000000\n"
            ."IMP-4,2026-01-05,BIG-1,20,9999999.99,,,,\n"
            ."IMP-5,2026-01-05,BIG-1,1,10,4,1,1,2\n";

        $import = new OrdersImport($this->admin);
        Excel::import($import, UploadedFile::fake()->createWithContent('orders.csv', $csv));

        $stats = $import->getStats();
        $this->assertSame(1, $stats['imported']);
        $this->assertSame(4, $stats['failed']);
        $this->assertSame(['IMP-5'], Order::pluck('external_reference')->all());

        $errors = strtolower(json_encode($stats['errors']));
        $this->assertStringContainsString('unit cost', $errors);
        $this->assertStringNotContainsString('database error', $errors);
    }
}
