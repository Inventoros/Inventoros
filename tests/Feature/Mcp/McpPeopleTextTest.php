<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\InventorosServer;
use App\Mcp\Support\UntrustedText;
use App\Mcp\Tools\AdjustStockTool;
use App\Mcp\Tools\CreatePurchaseOrderTool;
use App\Mcp\Tools\DecideApprovalTool;
use App\Mcp\Tools\ListPendingApprovalsTool;
use App\Mcp\Tools\ListStockBalancesTool;
use App\Mcp\Tools\LookupBarcodeTool;
use App\Mcp\Tools\SearchProductsTool;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\StockAdjustmentRequest;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ApprovalService;
use Database\Factories\SupplierFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * Names and notes people typed come back labelled from every tool, and a
 * label copied from one tool's answer still finds the record.
 */
final class McpPeopleTextTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private Product $product;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        $this->org = $this->makeOrganization('Acme');
        $this->product = $this->makeProduct($this->org, ['stock' => 50, 'name' => 'Blue Widget']);
        $this->agent = $this->makeMember($this->org, [
            ApprovalService::permissionFor(ApprovalService::STOCK_ADJUSTMENT)->value,
            'view_products', 'manage_stock', 'create_purchase_orders',
        ]);
    }

    private function wrapped(string $text): string
    {
        return (string) UntrustedText::wrap($text);
    }

    private function request(User $by, string $reason = 'recount'): StockAdjustmentRequest
    {
        return StockAdjustmentRequest::create([
            'organization_id' => $this->org->id, 'product_id' => $this->product->id, 'requested_by' => $by->id,
            'type' => 'manual', 'quantity' => 1, 'reason' => $reason, 'status' => 'pending',
        ]);
    }

    public function test_requests_the_caller_cannot_decide_do_not_hide_the_ones_they_can(): void
    {
        foreach (range(1, 100) as $i) {
            $this->request($this->agent);
        }
        $this->request($this->makeMember($this->org, ['manage_stock']), 'from a colleague');

        InventorosServer::actingAs($this->agent)->tool(ListPendingApprovalsTool::class, [])
            ->assertOk()->assertSee('from a colleague');
        $this->assertCount(1, app(ApprovalService::class)->pendingFor($this->agent, 100));
    }

    public function test_the_oldest_requests_are_the_ones_returned_when_there_are_too_many(): void
    {
        $colleague = $this->makeMember($this->org, ['manage_stock']);
        foreach (range(1, 6) as $i) {
            $this->request($colleague, "reason {$i}.")->forceFill(['created_at' => now()->subDays($i)])->save();
        }

        $items = app(ApprovalService::class)->pendingFor($this->agent, 2);

        $this->assertStringContainsString('reason 6.', $items[0]['summary']);
        $this->assertStringContainsString('reason 5.', $items[1]['summary']);
        $this->assertCount(2, $items);
    }

    public function test_a_scanned_location_labels_its_warehouse(): void
    {
        $warehouse = Warehouse::create(['organization_id' => $this->org->id, 'name' => 'Main site', 'code' => 'W1', 'is_active' => true]);
        ProductLocation::create(['organization_id' => $this->org->id, 'warehouse_id' => $warehouse->id, 'name' => 'Loc', 'code' => 'A-1', 'is_active' => true]);

        InventorosServer::actingAs($this->agent)->tool(LookupBarcodeTool::class, ['code' => 'LOC:A-1'])
            ->assertOk()->assertSee($this->wrapped('Main site'));
    }

    public function test_stock_balances_label_names(): void
    {
        InventorosServer::actingAs($this->agent)->tool(ListStockBalancesTool::class, [])
            ->assertOk()->assertSee($this->wrapped('Blue Widget'))->assertSee(UntrustedText::NOTICE_KEY);
    }

    public function test_a_decided_request_labels_its_notes(): void
    {
        $request = $this->request($this->makeMember($this->org, ['manage_stock']));

        InventorosServer::actingAs($this->agent)->tool(DecideApprovalTool::class, [
            'type' => 'stock_adjustment', 'id' => $request->id, 'decision' => 'reject', 'notes' => 'not needed',
        ])->assertOk()->assertSee(UntrustedText::NOTICE_KEY)->assertSee($this->wrapped('not needed'));
    }

    public function test_an_adjustment_labels_the_product(): void
    {
        InventorosServer::actingAs($this->agent)->tool(AdjustStockTool::class, [
            'product_id' => $this->product->id, 'quantity' => 1, 'type' => 'manual',
        ])->assertOk()->assertSee($this->wrapped('Blue Widget'));
    }

    public function test_a_new_purchase_order_labels_the_supplier(): void
    {
        $supplier = SupplierFactory::new()->create(['organization_id' => $this->org->id, 'name' => 'Bolts Ltd']);

        InventorosServer::actingAs($this->agent)->tool(CreatePurchaseOrderTool::class, [
            'supplier_id' => $supplier->id, 'order_date' => now()->toDateString(), 'currency' => $this->org->currency ?? 'USD',
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_cost' => 2]],
        ])->assertOk()->assertSee($this->wrapped('Bolts Ltd'));
    }

    public function test_a_labelled_name_can_be_searched_for(): void
    {
        InventorosServer::actingAs($this->agent)->tool(SearchProductsTool::class, ['query' => UntrustedText::wrap('Blue Widget')])
            ->assertOk()->assertSee($this->product->sku);
        InventorosServer::actingAs($this->agent)->tool(ListStockBalancesTool::class, ['search' => UntrustedText::wrap('Blue Widget')])
            ->assertOk()->assertSee($this->product->sku);
    }
}
