<?php

declare(strict_types=1);

namespace Tests\Feature\Shipping;

use App\Mcp\Servers\InventorosServer;
use App\Mcp\Tools\ListShipmentsTool;
use App\Models\Order\Order;
use App\Models\Shipping\Shipment;
use App\Services\Shipping\ShipmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Lines and shipments are listed in the same order whatever order the database
 * happens to read rows in. SQLite is told to read unordered selects backwards,
 * so a list that relies on the physical order comes out reversed.
 */
class ShipmentListOrderTest extends TestCase
{
    use RefreshDatabase;
    use ShippingTestHelpers;

    private Order $order;

    private Shipment $first;

    private Shipment $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShipping();

        $this->order = $this->makeOrder();
        $lines = $this->order->items()->orderBy('id')->pluck('id')->all();
        $parcel = fn () => app(ShipmentService::class)->create($this->order, [
            'carrier' => 'manual',
            'items' => [
                ['order_item_id' => $lines[0], 'quantity' => 1],
                ['order_item_id' => $lines[1], 'quantity' => 1],
            ],
        ], $this->admin);
        $this->first = $parcel();
        $this->second = $parcel();

        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('PRAGMA reverse_unordered_selects = ON');
        }

        Sanctum::actingAs($this->admin, ['*']);
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('PRAGMA reverse_unordered_selects = OFF');
        }

        parent::tearDown();
    }

    private function assertLines(array $items, string $key = 'product_name'): void
    {
        $this->assertSame(['Widget', 'Gadget'], array_column($items, $key));
    }

    public function test_graphql_lists_shipments_newest_first_and_lines_by_id(): void
    {
        DB::enableQueryLog();
        $data = $this->postJson('/graphql', ['query' => "{
            order(id: {$this->order->id}) { items { name: product_name } shipments { id items { product_name } } }
            shipments { id items { product_name } }
        }"])->assertJsonMissingPath('errors')->json('data');

        // Nested lists are limited per parent with a window function, whose
        // row order is only defined by the ORDER BY inside it.
        $lineQueries = array_filter(
            array_column(DB::getQueryLog(), 'query'),
            fn (string $sql) => str_contains($sql, 'row_number()') && str_contains($sql, 'shipment_items'),
        );
        $this->assertNotEmpty($lineQueries);
        foreach ($lineQueries as $sql) {
            $this->assertMatchesRegularExpression('/over \(partition by [^)]*order by/i', $sql);
        }

        $this->assertLines($data['order']['items'], 'name');
        foreach ([$data['order']['shipments'], $data['shipments']] as $shipments) {
            $this->assertSame([$this->second->id, $this->first->id], array_column($shipments, 'id'));
            $this->assertLines($shipments[0]['items']);
            $this->assertLines($shipments[1]['items']);
        }
    }

    public function test_rest_lists_shipments_newest_first_and_lines_by_id(): void
    {
        foreach (['/api/v1/shipments', "/api/v1/orders/{$this->order->id}/shipments"] as $url) {
            $shipments = $this->getJson($url)->assertOk()->json('data');

            $this->assertSame([$this->second->id, $this->first->id], array_column($shipments, 'id'), $url);
            $this->assertLines($shipments[0]['items']);
            $this->assertLines($shipments[1]['items']);
        }

        $this->assertLines($this->getJson("/api/v1/shipments/{$this->first->id}")->assertOk()->json('data.items'));
        $this->assertLines($this->getJson("/api/v1/orders/{$this->order->id}")->assertOk()->json('data.items'));
    }

    public function test_mcp_lists_lines_by_id(): void
    {
        $line = $this->order->items()->orderBy('id')->value('id');

        InventorosServer::actingAs($this->admin)
            ->tool(ListShipmentsTool::class, [])
            ->assertOk()
            ->assertSee('"items":[{"order_item_id":'.$line.',')
            ->assertDontSee('"items":[{"order_item_id":'.($line + 1).',');
    }
}
