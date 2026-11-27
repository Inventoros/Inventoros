<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mcp\Servers\InventorosServer;
use App\Mcp\Tools\ReceivePurchaseOrderTool;
use App\Models\Inventory\StockAdjustment;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\User;
use App\Services\PurchaseOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

final class PurchaseOrderReceiptHookTest extends TestCase
{
    use RefreshDatabase, WarehouseAccessFixture;

    private array $receipts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWarehouseAccess();
        add_action('purchase_order_receipt_recorded', function (PurchaseOrder $po, array $lines, User $actor) {
            $this->receipts[] = [$po->id, $po->organization_id, $po->status, $actor->id, $lines];
        });
    }

    public static function surfaces(): array
    {
        return [['web'], ['rest'], ['graphql'], ['mcp']];
    }

    #[DataProvider('surfaces')]
    public function test_each_partial_receipt_reports_only_the_stock_booked_by_that_call(string $surface): void
    {
        [$po, $first] = $this->makeSentPurchaseOrder($this->productA);
        $second = $first->replicate();
        $second->save();
        DB::beginTransaction();
        $this->receive($surface, $po, [
            ['id' => $first->id, 'quantity_to_receive' => 15], // Capped at the ten ordered.
            ['id' => $second->id, 'quantity_to_receive' => 2, 'receiving_location_id' => $this->locationB->id],
        ]);
        $this->receive($surface, $po, [
            ['id' => $first->id, 'quantity_to_receive' => 0],
            ['id' => $second->id, 'quantity_to_receive' => 1],
        ]);
        $this->assertSame([], $this->receipts);
        DB::commit();

        $adjustments = StockAdjustment::orderBy('id')->get();
        $this->assertCount(3, $adjustments);
        $this->assertSame([
            [$po->id, $this->organization->id, 'partial', $this->admin->id, [
                ['item_id' => $first->id, 'quantity' => 10, 'location_id' => $this->locationA->id, 'stock_adjustment_id' => $adjustments[0]->id],
                ['item_id' => $second->id, 'quantity' => 2, 'location_id' => $this->locationB->id, 'stock_adjustment_id' => $adjustments[1]->id],
            ]],
            [$po->id, $this->organization->id, 'partial', $this->admin->id, [
                ['item_id' => $second->id, 'quantity' => 1, 'location_id' => $this->locationA->id, 'stock_adjustment_id' => $adjustments[2]->id],
            ]],
        ], $this->receipts);
    }

    public function test_refused_empty_and_rolled_back_receipts_publish_nothing(): void
    {
        [$po, $line] = $this->makeSentPurchaseOrder($this->productA);
        $second = $line->replicate();
        $second->save();
        Sanctum::actingAs($this->restricted);
        $this->postJson("/api/v1/purchase-orders/{$po->id}/receive", ['items' => [
            ['id' => $line->id, 'quantity_to_receive' => 1],
            ['id' => $second->id, 'quantity_to_receive' => 1, 'receiving_location_id' => $this->locationB->id],
        ]])->assertForbidden();

        $service = app(PurchaseOrderService::class);
        $this->assertSame(0, $service->receive($po, $this->restricted, [['id' => $line->id, 'quantity_to_receive' => 0]]));
        DB::beginTransaction();
        $this->assertSame(1, $service->receive($po, $this->restricted, [['id' => $line->id, 'quantity_to_receive' => 1]]));
        DB::rollBack();
        $this->assertDatabaseCount('stock_adjustments', 0);
        $this->assertSame([], $this->receipts);
    }

    private function receive(string $surface, PurchaseOrder $po, array $items): void
    {
        switch ($surface) {
            case 'web':
                $this->actingAs($this->admin)->post(route('purchase-orders.process-receiving', $po), ['items' => $items])
                    ->assertRedirect(route('purchase-orders.show', $po))->assertSessionHas('success');
                break;
            case 'rest':
                Sanctum::actingAs($this->admin);
                $this->postJson("/api/v1/purchase-orders/{$po->id}/receive", ['items' => $items])->assertOk();
                break;
            case 'graphql':
                $this->actingAs($this->admin)->postJson('/graphql', [
                    'query' => 'mutation ($id: Int!, $items: [PurchaseOrderReceiveItemInput!]!) { receivePurchaseOrder(id: $id, items: $items) { status } }',
                    'variables' => ['id' => $po->id, 'items' => $items],
                ])->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.receivePurchaseOrder.status', 'partial');
                break;
            case 'mcp':
                InventorosServer::actingAs($this->admin)->tool(ReceivePurchaseOrderTool::class, ['id' => $po->id, 'items' => $items])->assertOk();
                break;
        }
    }
}
