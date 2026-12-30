<?php

declare(strict_types=1);

namespace Tests\Feature\Shipping;

use App\Enums\ShipmentStatus;
use App\Mcp\Servers\InventorosServer;
use App\Mcp\Tools\ListShipmentsTool;
use App\Models\Order\Order;
use App\Models\Shipping\Shipment;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Shipping\ShipmentService;
use App\Services\WarehouseAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Warehouse assignments apply to existing shipments as well as creation:
 * carrier purchases, shipping, cancellations and labels use the ship-from
 * warehouse even when someone else created the shipment.
 */
class ShipmentWarehouseAccessTest extends TestCase
{
    use RefreshDatabase, ShippingTestHelpers;

    private Warehouse $annex;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShipping();

        $this->annex = Warehouse::create([
            'organization_id' => $this->organization->id, 'name' => 'Annex', 'code' => 'ANX',
            'is_default' => false, 'is_active' => true,
        ]);
    }

    private function annexClerk(): User
    {
        $clerk = $this->memberWith(['view_orders', 'view_shipments', 'create_shipments']);
        $clerk->warehouses()->attach($this->annex->id);

        return $clerk;
    }

    public function test_a_restricted_user_cannot_ship_from_a_warehouse_they_were_not_given(): void
    {
        $order = $this->makeOrder();
        $clerk = $this->annexClerk();

        $this->actingAs($clerk)
            ->post(route('orders.shipments.store', $order), ['carrier' => 'manual'])
            ->assertForbidden();

        $this->actingAs($clerk)
            ->post(route('orders.shipments.store', $order), ['carrier' => 'manual', 'warehouse_id' => $this->warehouse->id])
            ->assertForbidden();

        $this->assertSame(0, Shipment::count());
    }

    public function test_the_api_refuses_it_too(): void
    {
        $order = $this->makeOrder();

        Sanctum::actingAs($this->annexClerk(), ['*']);
        $this->postJson("/api/v1/orders/{$order->id}/shipments", ['warehouse_id' => $this->warehouse->id])
            ->assertForbidden();

        $this->assertSame(0, Shipment::count());
    }

    public function test_a_restricted_user_can_ship_from_their_own_warehouse(): void
    {
        $order = $this->makeOrder();

        $this->actingAs($this->annexClerk())
            ->post(route('orders.shipments.store', $order), ['carrier' => 'manual', 'warehouse_id' => $this->annex->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($this->annex->id, Shipment::sole()->warehouse_id);
    }

    public static function inaccessibleShipments(): array
    {
        return [
            'another warehouse' => ['another'],
            'no warehouse on shipment' => ['none'],
            'unassigned user in restricted organization' => ['unassigned'],
        ];
    }

    #[DataProvider('inaccessibleShipments')]
    public function test_existing_shipment_actions_require_warehouse_access(string $case): void
    {
        $this->configureEasyPost();
        $shipment = app(ShipmentService::class)->create($this->makeRateableOrder(), ['carrier' => 'easypost'], $this->admin);
        $clerk = $this->memberWith(['view_orders', 'view_shipments', 'create_shipments']);

        if ($case === 'unassigned') {
            app(WarehouseAccessService::class)->setOrganizationRestrictsToAssigned($this->organization->id, true);
        } else {
            $clerk->warehouses()->attach($this->annex->id);
        }

        if ($case === 'none') {
            $shipment->forceFill(['warehouse_id' => null])->save();
        }

        Http::fake();
        Storage::fake('local');
        $original = $shipment->fresh()->getAttributes();

        $this->actingAs($clerk);
        foreach (['rates', 'buy', 'ship', 'cancel'] as $action) {
            $this->postJson(route('shipments.'.$action, $shipment), ['rate_id' => 'rate_example'])
                ->assertForbidden();
        }
        $this->getJson(route('shipments.label', $shipment))->assertForbidden();

        Sanctum::actingAs($clerk, ['*']);
        foreach (['rates', 'buy-label', 'ship', 'void-label'] as $action) {
            $this->postJson("/api/v1/shipments/{$shipment->id}/{$action}", ['rate_id' => 'rate_example'])
                ->assertForbidden();
        }
        $this->assertSame($original, $shipment->fresh()->getAttributes());
        Http::assertNothingSent();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public static function unrestrictedUsers(): array
    {
        return [
            'administrator with different assignment' => ['admin'],
            'user with access_all_warehouses' => ['all'],
            'unassigned user with default organization setting' => ['unassigned'],
        ];
    }

    #[DataProvider('unrestrictedUsers')]
    public function test_unrestricted_users_can_act_on_existing_shipments(string $case): void
    {
        $shipment = app(ShipmentService::class)->create($this->makeOrder(), ['carrier' => 'manual'], $this->admin);

        if ($case === 'admin') {
            $actor = $this->admin;
            $actor->warehouses()->attach($this->annex->id);
            app(WarehouseAccessService::class)->setOrganizationRestrictsToAssigned($this->organization->id, true);
        } else {
            $permissions = ['view_orders', 'view_shipments', 'create_shipments'];
            if ($case === 'all') {
                $permissions[] = 'access_all_warehouses';
            }
            $actor = $this->memberWith($permissions);
            if ($case === 'all') {
                $actor->warehouses()->attach($this->annex->id);
                app(WarehouseAccessService::class)->setOrganizationRestrictsToAssigned($this->organization->id, true);
            }
        }

        // An unbound legacy shipment remains accessible to unrestricted users.
        $shipment->forceFill(['warehouse_id' => null])->save();
        Sanctum::actingAs($actor, ['*']);
        $this->getJson("/api/v1/shipments/{$shipment->id}")->assertOk();
        $this->postJson("/api/v1/shipments/{$shipment->id}/ship")
            ->assertOk()
            ->assertJsonPath('data.status', 'shipped');

        $this->assertSame(ShipmentStatus::SHIPPED, $shipment->fresh()->status);
    }

    public function test_assigned_user_can_quote_buy_download_and_void_own_warehouse_label(): void
    {
        $this->configureEasyPost();
        Storage::fake('local');
        Http::fake([
            'api.easypost.com/v2/shipments' => Http::response($this->easyPostFixture('shipment_with_rates'), 201),
            'api.easypost.com/v2/shipments/*/buy' => Http::response($this->easyPostFixture('shipment_bought')),
            'api.easypost.com/v2/shipments/*/refund' => Http::response($this->easyPostFixture('shipment_refund_submitted')),
            'easypost-files.s3.us-west-2.amazonaws.com/*' => Http::response('%PDF-1.4 label', 200, ['Content-Type' => 'application/pdf']),
        ]);
        $shipment = app(ShipmentService::class)->create($this->makeRateableOrder(), ['carrier' => 'easypost'], $this->admin);
        $clerk = $this->memberWith(['view_orders', 'view_shipments', 'create_shipments']);
        $clerk->warehouses()->attach($this->warehouse->id);

        $this->actingAs($clerk);
        $rateId = $this->postJson(route('shipments.rates', $shipment))->assertOk()->json('rates.0.id');
        $this->postJson(route('shipments.buy', $shipment), ['rate_id' => $rateId])
            ->assertOk()
            ->assertJsonPath('shipment.status', 'label_created');
        $this->get(route('shipments.label', $shipment))->assertOk()->assertContent('%PDF-1.4 label');
        $this->post(route('shipments.cancel', $shipment))->assertSessionHasNoErrors();

        $this->assertSame(ShipmentStatus::CANCELLED, $shipment->fresh()->status);
    }

    public function test_assigned_user_can_ship_and_cancel_own_existing_shipments_over_api(): void
    {
        $service = app(ShipmentService::class);
        $toShip = $service->create($this->makeOrder(), ['carrier' => 'manual'], $this->admin);
        $toCancel = $service->create($this->makeOrder(), ['carrier' => 'manual'], $this->admin);
        $clerk = $this->memberWith(['view_orders', 'view_shipments', 'create_shipments']);
        $clerk->warehouses()->attach($this->warehouse->id);

        Sanctum::actingAs($clerk, ['*']);
        $this->postJson("/api/v1/shipments/{$toShip->id}/ship")
            ->assertOk()
            ->assertJsonPath('data.status', 'shipped');
        $this->postJson("/api/v1/shipments/{$toCancel->id}/void-label")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
    }

    /**
     * One order with a shipment from Main and one from Annex, and a clerk
     * who can read shipments but is given only the warehouse named by $case.
     *
     * @return array{0: Order, 1: Shipment, 2: Shipment, 3: User}
     */
    private function shipmentsInTwoWarehouses(string $case = 'another'): array
    {
        $service = app(ShipmentService::class);
        $order = $this->makeOrder();
        $main = $service->create($order, ['carrier' => 'manual', 'tracking_number' => 'TRACK-LEAK-MAIN', 'items' => [
            ['order_item_id' => $order->items[0]->id, 'quantity' => 1],
        ]], $this->admin);
        $annex = $service->create($order, ['carrier' => 'manual', 'tracking_number' => 'TRACK-OWN-ANNEX', 'items' => [
            ['order_item_id' => $order->items[1]->id, 'quantity' => 1],
        ]], $this->admin);
        $annex->forceFill(['warehouse_id' => $this->annex->id])->save();

        $clerk = $this->memberWith(['view_orders', 'view_shipments']);
        if ($case === 'unassigned') {
            app(WarehouseAccessService::class)->setOrganizationRestrictsToAssigned($this->organization->id, true);
        } else {
            $clerk->warehouses()->attach($this->annex->id);
        }
        if ($case === 'none') {
            $main->forceFill(['warehouse_id' => null])->save();
        }

        return [$order, $main, $annex, $clerk];
    }

    #[DataProvider('inaccessibleShipments')]
    public function test_restricted_users_cannot_read_shipments_outside_their_warehouses_over_rest(string $case): void
    {
        [$order, $main, , $clerk] = $this->shipmentsInTwoWarehouses($case);

        Sanctum::actingAs($clerk, ['*']);
        $expected = $case === 'unassigned' ? [] : ['TRACK-OWN-ANNEX'];

        $this->assertSame($expected, $this->getJson('/api/v1/shipments')->assertOk()->json('data.*.tracking_number'));
        $this->assertSame($expected, $this->getJson("/api/v1/orders/{$order->id}/shipments")->assertOk()->json('data.*.tracking_number'));
        $this->getJson("/api/v1/shipments/{$main->id}")
            ->assertForbidden()
            ->assertDontSee('TRACK-LEAK-MAIN');
    }

    public function test_restricted_users_can_read_their_own_warehouse_shipment_over_rest(): void
    {
        [, , $annex, $clerk] = $this->shipmentsInTwoWarehouses();

        Sanctum::actingAs($clerk, ['*']);
        $this->getJson("/api/v1/shipments/{$annex->id}")
            ->assertOk()
            ->assertJsonPath('data.tracking_number', 'TRACK-OWN-ANNEX');
    }

    #[DataProvider('inaccessibleShipments')]
    public function test_restricted_users_cannot_read_shipments_outside_their_warehouses_over_graphql(string $case): void
    {
        [$order, , , $clerk] = $this->shipmentsInTwoWarehouses($case);

        Sanctum::actingAs($clerk, ['*']);
        $expected = $case === 'unassigned' ? [] : ['TRACK-OWN-ANNEX'];

        $list = $this->postJson('/graphql', ['query' => '{ shipments { id tracking_number } }'])->assertJsonMissingPath('errors');
        $this->assertSame($expected, array_column($list->json('data.shipments'), 'tracking_number'));

        // The order is bound to Main, which the clerk cannot access: the
        // order itself is refused (the #534 order rule).
        $refused = $this->postJson('/graphql', ['query' => "{ order(id: {$order->id}) { shipments { id tracking_number } } }"]);
        $this->assertNotEmpty($refused->json('errors'));
        $this->assertNull($refused->json('data.order'));
        $refused->assertDontSee('TRACK-LEAK-MAIN');

        // An order with no warehouse is open to the clerk; its nested
        // shipments are still limited to the clerk's warehouses.
        $order->forceFill(['warehouse_id' => null])->save();
        $nested = $this->postJson('/graphql', ['query' => "{ order(id: {$order->id}) { shipments { id tracking_number } } }"])
            ->assertJsonMissingPath('errors');
        $this->assertSame($expected, array_column($nested->json('data.order.shipments'), 'tracking_number'));
    }

    #[DataProvider('inaccessibleShipments')]
    public function test_restricted_users_cannot_read_shipments_outside_their_warehouses_over_mcp(string $case): void
    {
        [$order, , , $clerk] = $this->shipmentsInTwoWarehouses($case);

        $response = InventorosServer::actingAs($clerk)->tool(ListShipmentsTool::class, ['order_id' => $order->id])->assertOk();
        $response->assertDontSee('TRACK-LEAK-MAIN');
        if ($case !== 'unassigned') {
            $response->assertSee('TRACK-OWN-ANNEX');
        }
    }

    public function test_unrestricted_users_still_read_every_shipment(): void
    {
        [$order, $main] = $this->shipmentsInTwoWarehouses();
        $main->forceFill(['warehouse_id' => null])->save();
        $reader = $this->memberWith(['view_orders', 'view_shipments'], 'reader@ship.test');

        Sanctum::actingAs($reader, ['*']);
        $this->assertCount(2, $this->getJson('/api/v1/shipments')->assertOk()->json('data'));
        $this->assertCount(2, $this->getJson("/api/v1/orders/{$order->id}/shipments")->assertOk()->json('data'));
        $this->getJson("/api/v1/shipments/{$main->id}")->assertOk();
        $this->assertCount(2, $this->postJson('/graphql', ['query' => '{ shipments { id } }'])->json('data.shipments'));
        $this->assertCount(2, $this->postJson('/graphql', ['query' => "{ order(id: {$order->id}) { shipments { id } } }"])->json('data.order.shipments'));

        InventorosServer::actingAs($reader)->tool(ListShipmentsTool::class, [])
            ->assertOk()
            ->assertSee(['TRACK-LEAK-MAIN', 'TRACK-OWN-ANNEX']);
    }
}
