<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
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
            'work orders status' => ['work-orders', 'status[]=draft'],
            'permission sets category' => ['permission-sets', 'category[]=inventory'],
            'orders sort_dir' => ['orders', 'sort_dir[]=asc'],
            'serials status array' => ['products/{product}/serials', 'status[]=available'],
            'serials status empty' => ['products/{product}/serials', 'status='],
        ];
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
