<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\StockAdjustment;
use App\Models\Order\Order;
use App\Models\Shipping\Shipment;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Organizations\OrganizationOverviewService;
use App\Support\Tenancy\OrganizationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

final class OrganizationsOverviewTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
    }

    public function test_the_page_defers_figures_and_checks_permissions_in_each_visible_organization(): void
    {
        $home = $this->organization('Home');
        $client = $this->organization('Client', 'EUR');
        $disabled = $this->organization('Disabled');
        $this->organization('Unrelated');
        $viewer = $this->homeUser($home);
        $this->addMember($client, $viewer);
        $this->addMember($disabled, $viewer);
        $disabled->update(['is_active' => false]);
        $this->grantInOrganization($viewer, $client, ['view_products', 'view_users']);
        $this->product($home, 'HOME');
        $this->product($client, 'LOW', ['stock' => 0]);
        $this->product($client, 'ARCHIVED', ['is_active' => false]);
        $seen = [];
        add_filter('organization_overview_metrics', function (array $metrics, Organization $org, User $member) use (&$seen) {
            $seen[] = [$org->id, $member->organization_id, app(OrganizationContext::class)->id(), $member->role];

            return $metrics + ['catalog_size' => Product::count(), 'currency' => $org->currency];
        });
        add_page_component('organizations.index', 'organization-actions', ['plugin' => 'billing', 'component' => 'AccountLink']);

        $response = $this->actingAs($viewer)->get(route('organizations.index'))->assertOk();
        $this->assertSame([], $seen);
        $response->assertInertia(fn ($page) => $page->component('Organizations/Index')->missing('metrics')
            ->has('organizations.data', 2)
            ->where('organizations.data.0', [
                'id' => $home->id, 'name' => 'Home', 'home' => true, 'role' => 'admin', 'canManageMembers' => true, 'canViewSettings' => true,
            ])
            ->where('organizations.data.1', [
                'id' => $client->id, 'name' => 'Client', 'home' => false, 'role' => 'member', 'canManageMembers' => false, 'canViewSettings' => false,
            ])
            ->where('pluginComponents.organizationActions.0.component', 'AccountLink')
            ->loadDeferredProps(fn ($deferred) => $deferred
                ->where("metrics.{$home->id}", [
                    'members' => 1, 'warehouses' => 0, 'active_products' => 1, 'low_stock' => 0,
                    'open_orders' => 0, 'orders_30d' => 0, 'shipments_30d' => 0, 'receipts_30d' => 0,
                    'catalog_size' => 1, 'currency' => 'USD',
                ])
                ->where("metrics.{$client->id}", ['members' => 1, 'active_products' => 1, 'low_stock' => 1, 'catalog_size' => 2, 'currency' => 'EUR'])));
        $this->assertSame([
            [$home->id, $home->id, $home->id, 'admin'],
            [$client->id, $client->id, $client->id, 'member'],
        ], $seen);
        $this->assertSame(['HOME'], Product::pluck('sku')->all());
    }

    public function test_a_failed_row_preserves_scope_and_other_rows_still_load(): void
    {
        $home = $this->organization('Home');
        $client = $this->organization('Client');
        $viewer = $this->homeUser($home);
        $this->addMember($client, $viewer, 'admin');
        $this->product($home, 'HOME');
        $this->actingAs($viewer);
        // A plugin returning an invalid metric payload fails inside the client context.
        add_filter('organization_overview_metrics', fn ($metrics, $org) => $org->is($client) ? null : $metrics);
        $result = app(OrganizationOverviewService::class)->metrics($viewer, collect([$client, $home]));
        $this->assertSame([], $result[$client->id]);
        $this->assertSame(1, $result[$home->id]['active_products']);
        $this->assertSame(['HOME'], Product::pluck('sku')->all());
    }

    public function test_operational_figures_use_target_permissions_and_the_activity_timestamp(): void
    {
        $this->freezeSecond();
        $home = $this->organization('Home');
        $client = $this->organization('Client');
        $viewer = $this->homeUser($home, 'member');
        $this->addMember($client, $viewer);
        $this->grantInOrganization($viewer, $client, ['manage_members', 'view_warehouses', 'view_orders', 'view_shipments', 'view_purchase_orders']);
        foreach ([$client, $home] as $org) {
            $product = $this->product($org, 'SKU-'.$org->id);
            Warehouse::factory()->create(['organization_id' => $org->id]);
            foreach (['processing', 'shipped', 'delivered'] as $status) {
                $order = Order::create([
                    'organization_id' => $org->id, 'order_number' => $status.$org->id, 'status' => $status,
                    'customer_name' => 'Buyer', 'order_date' => now(), 'subtotal' => 10, 'total' => 10, 'currency' => 'USD',
                ]);
                if ($status !== 'delivered') {
                    $order->forceFill(['created_at' => now()->subDays(31)])->saveQuietly();
                }
            }
            Shipment::create(['organization_id' => $org->id, 'order_id' => $order->id, 'status' => 'delivered', 'shipped_at' => now()->subWeek(), 'carrier' => 'manual']);
            Shipment::create(['organization_id' => $org->id, 'order_id' => $order->id, 'status' => 'pending', 'carrier' => 'manual']);
            foreach (['purchase', 'correction'] as $type) {
                StockAdjustment::create([
                    'organization_id' => $org->id, 'product_id' => $product->id, 'user_id' => $viewer->id, 'type' => $type,
                    'quantity_before' => 0, 'quantity_after' => 5, 'adjustment_quantity' => 5,
                ]);
            }
        }
        $this->actingAs($viewer);
        $metrics = app(OrganizationOverviewService::class)->metrics($viewer, collect([$client]));
        $this->assertSame([
            'members' => 1, 'warehouses' => 1, 'open_orders' => 2, 'orders_30d' => 1, 'shipments_30d' => 1, 'receipts_30d' => 1,
        ], $metrics[$client->id]);
        $this->assertSame(['SKU-'.$home->id], Product::pluck('sku')->all());
    }

    public function test_search_paginates_and_only_loads_figures_for_the_requested_page(): void
    {
        $viewer = $this->homeUser($this->organization('Home'));
        for ($i = 1; $i <= 26; $i++) {
            $client = $this->organization(sprintf('Client %02d', $i));
            $this->addMember($client, $viewer);
        }
        $this->organization('Client 27');
        $seen = [];
        add_filter('organization_overview_metrics', function ($metrics, $org) use (&$seen) {
            $seen[] = $org->name;

            return $metrics;
        });
        $this->actingAs($viewer)->get(route('organizations.index', ['search' => 'client', 'page' => 2]))
            ->assertInertia(fn ($page) => $page->where('organizations.total', 26)
                ->where('organizations.per_page', 25)->has('organizations.data', 1)
                ->where('organizations.data.0.name', 'Client 26')
                ->loadDeferredProps(fn ($deferred) => $deferred->has('metrics', 1)));
        $this->assertSame(['Client 26'], $seen);
    }

    public function test_search_matches_underscores_and_percent_signs_literally(): void
    {
        $viewer = $this->homeUser($this->organization('Home'));
        foreach (['Acme_West', 'AcmeXWest', '100% Cotton', '1000 Cotton'] as $name) {
            $this->addMember($this->organization($name), $viewer);
        }

        $this->actingAs($viewer)->get(route('organizations.index', ['search' => 'Acme_West']))
            ->assertInertia(fn ($page) => $page->where('organizations.total', 1)->where('organizations.data.0.name', 'Acme_West'));
        $this->actingAs($viewer)->get(route('organizations.index', ['search' => '100%']))
            ->assertInertia(fn ($page) => $page->where('organizations.total', 1)->where('organizations.data.0.name', '100% Cotton'));
    }

    public function test_single_organization_viewers_need_the_creation_right(): void
    {
        $home = $this->organization('Home');
        config(['plugins.admin_organization_id' => $home->id]);
        $this->actingAs($this->homeUser($home, 'member'))->get(route('organizations.index'))->assertForbidden();
        $this->actingAs($this->homeUser($home))->get(route('organizations.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->has('organizations.data', 1)->where('auth.canCreateOrganizations', true));
    }

    #[TestWith(['organization.members.index'])]
    #[TestWith(['settings.organization.index'])]
    public function test_quick_links_switch_before_opening_the_target_page(string $destination): void
    {
        $viewer = $this->homeUser($this->organization('Home'));
        $client = $this->organization('Client');
        $this->addMember($client, $viewer, 'admin');
        $this->actingAs($viewer)->post(route('organizations.switch'), ['organization_id' => $client->id, 'destination' => $destination])
            ->assertRedirectToRoute($destination);
        $this->withCookie(config('session.cookie'), session()->getId())->get(route($destination))
            ->assertOk()->assertInertia(fn ($page) => $page->where('auth.organization.id', $client->id));
    }

    public function test_figures_count_only_the_viewers_warehouses(): void
    {
        $home = $this->organization('Home');
        $viewer = $this->homeUser($home, 'member', 'Lim');
        $this->grantInOrganization($viewer, $home, ['view_warehouses', 'view_purchase_orders']);
        $warehouses = Warehouse::factory()->count(3)->create(['organization_id' => $home->id]);
        $warehouses[0]->users()->attach($viewer);
        $product = $this->product($home, 'P');
        foreach ($warehouses as $i => $warehouse) {
            $location = ProductLocation::withoutGlobalScopes()->create([
                'organization_id' => $home->id, 'warehouse_id' => $warehouse->id, 'name' => "Bin {$i}", 'code' => "B{$i}", 'is_active' => true,
            ]);
            StockAdjustment::withoutGlobalScopes()->create([
                'organization_id' => $home->id, 'product_id' => $product->id, 'user_id' => $viewer->id, 'type' => 'purchase',
                'quantity_before' => 0, 'quantity_after' => 1, 'adjustment_quantity' => 1, 'location_id' => $location->id,
            ]);
        }

        $metrics = app(OrganizationOverviewService::class)->metrics($viewer->fresh(), collect([$home]))[$home->id];

        $this->assertSame(1, $metrics['warehouses']);
        $this->assertSame(1, $metrics['receipts_30d']);
    }

    public function test_order_and_shipment_figures_count_only_the_viewers_warehouses(): void
    {
        $home = $this->organization('Home');
        $viewer = $this->homeUser($home, 'member', 'Lim');
        $unrestricted = $this->homeUser($home, 'member', 'Sam');
        foreach ([$viewer, $unrestricted] as $user) {
            $this->grantInOrganization($user, $home, ['view_orders', 'view_shipments']);
        }
        $warehouses = Warehouse::factory()->count(2)->create(['organization_id' => $home->id]);
        $warehouses[0]->users()->attach($viewer);
        // One open order in each warehouse and one in none, each shipped.
        foreach ([$warehouses[0]->id, $warehouses[1]->id, null] as $i => $warehouseId) {
            $order = Order::create([
                'organization_id' => $home->id, 'order_number' => "WH-{$i}", 'status' => 'processing', 'warehouse_id' => $warehouseId,
                'customer_name' => 'Buyer', 'order_date' => now(), 'subtotal' => 10, 'total' => 10, 'currency' => 'USD',
            ]);
            Shipment::create([
                'organization_id' => $home->id, 'order_id' => $order->id, 'warehouse_id' => $warehouseId,
                'status' => 'shipped', 'shipped_at' => now()->subDay(), 'carrier' => 'manual',
            ]);
        }

        $restricted = app(OrganizationOverviewService::class)->metrics($viewer->fresh(), collect([$home]))[$home->id];
        $everyone = app(OrganizationOverviewService::class)->metrics($unrestricted->fresh(), collect([$home]))[$home->id];

        // The orders they may open (their warehouse's and the one with none),
        // and the shipments from their warehouse, as the lists show them.
        $this->assertSame([2, 2, 1], [$restricted['open_orders'], $restricted['orders_30d'], $restricted['shipments_30d']]);
        $this->assertSame([3, 3, 3], [$everyone['open_orders'], $everyone['orders_30d'], $everyone['shipments_30d']]);
    }
}
