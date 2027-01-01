<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Domains\Fulfillment\Models\Shipment;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Order\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * A list filter sent as an array (?search[]=a) or left empty is ignored
 * like a missing filter. It used to reach string-typed queries and answer
 * 500 on most REST lists.
 */
class MalformedListFiltersApiTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private User $admin;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        $this->org = $this->makeOrganization('Acme');
        $this->admin = $this->makeAdmin($this->org);
        $this->product = $this->makeProduct($this->org, ['tracking_type' => 'serial']);
        $this->withoutMiddleware(ThrottleRequests::class);
        Sanctum::actingAs($this->admin, ['*']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function malformedFilters(): array
    {
        return [
            'products search' => ['products', 'search[]=a'],
            'products sort_dir' => ['products', 'sort_dir[]=asc'],
            'customers search' => ['customers', 'search[]=a'],
            'categories search' => ['categories', 'search[]=a'],
            'locations search' => ['locations', 'search[]=a'],
            'purchase orders search' => ['purchase-orders', 'search[]=a'],
            'purchase orders sort_dir' => ['purchase-orders', 'sort_dir[]=asc'],
            'returns search' => ['returns', 'search[]=a'],
            'stock adjustments sort_dir' => ['stock-adjustments', 'sort_dir[]=asc'],
            'stock transfers search' => ['stock-transfers', 'search[]=a'],
            'suppliers search' => ['suppliers', 'search[]=a'],
            'suppliers sort_dir' => ['suppliers', 'sort_dir[]=asc'],
            'users search' => ['users', 'search[]=a'],
            'warehouses search' => ['warehouses', 'search[]=a'],
            'work orders search' => ['work-orders', 'search[]=a'],
            'permission sets category' => ['permission-sets', 'category[]=inventory'],
            'orders sort_dir' => ['orders', 'sort_dir[]=asc'],
            'serials status empty' => ['products/{product}/serials', 'status='],
        ];
    }

    private function order(string $status): Order
    {
        return Order::create([
            'organization_id' => $this->org->id, 'order_number' => 'ORD-'.uniqid(), 'customer_name' => 'C',
            'status' => $status, 'subtotal' => 1, 'total' => 1, 'currency' => 'USD', 'created_by' => $this->admin->id,
        ]);
    }

    public function test_a_status_sent_as_an_array_filters_by_each_of_its_values(): void
    {
        $this->order('pending');
        $this->order('shipped');
        $this->order('cancelled');

        // Clients that encode parameters as arrays (status[]=pending) used to
        // get a filtered list; an ignored filter would return every order.
        $this->getJson('/api/v1/orders?status[]=pending')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/orders?status[]=pending&status[]=shipped')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/orders?status=pending')->assertOk()->assertJsonPath('meta.total', 1);

        // Shipments bound only the first value of status[].
        $order = $this->order('shipped');
        foreach (['shipped', 'delivered', 'cancelled'] as $status) {
            Shipment::create(['organization_id' => $this->org->id, 'order_id' => $order->id, 'status' => $status, 'carrier' => 'manual']);
        }
        $this->getJson('/api/v1/shipments?status[]=shipped&status[]=delivered')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/shipments?status=cancelled')->assertOk()->assertJsonPath('meta.total', 1);

        // Work orders and serials answered 500 to an array; they filter too.
        $this->getJson('/api/v1/work-orders?status[]=draft')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/products/{$this->product->id}/serials?status[]=sold")->assertOk()->assertJsonCount(0, 'data');
    }

    #[DataProvider('malformedFilters')]
    public function test_a_malformed_filter_is_ignored(string $path, string $query): void
    {
        $path = str_replace('{product}', (string) $this->product->id, $path);

        $this->getJson("/api/v1/{$path}?{$query}")->assertOk();
    }

    public function test_a_well_formed_filter_still_applies(): void
    {
        $this->makeProduct($this->org, ['name' => 'Blue Widget']);
        $this->makeProduct($this->org, ['name' => 'Red Gadget']);

        $this->getJson('/api/v1/products?search=widget')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Blue Widget');

        $this->getJson("/api/v1/products/{$this->product->id}/serials?status=sold")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }
}
