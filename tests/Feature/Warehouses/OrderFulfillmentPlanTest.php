<?php

declare(strict_types=1);

namespace Tests\Feature\Warehouses;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductComponent;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Organizations\Models\Role;
use App\Domains\Organizations\Models\User;
use App\Domains\Sales\Services\OrderFulfillmentPlanner;
use App\Domains\Stock\Services\ProductLocationStockService;
use App\Domains\Stock\Services\StockBalanceService;
use App\Domains\Stock\Services\StockReservationService;
use App\Domains\Stock\Services\StockTransferService;
use App\Mcp\Servers\InventorosServer;
use App\Mcp\Support\UntrustedText;
use App\Mcp\Tools\PlanOrderFulfillmentTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class OrderFulfillmentPlanTest extends TestCase
{
    use RefreshDatabase, WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWarehouseAccess();
    }

    private function items(int $quantity = 10): array
    {
        return [['product_id' => $this->productA->id, 'quantity' => $quantity]];
    }

    /** A user restricted to warehouse A holding exactly these permissions. */
    private function alphaUser(array $permissions): User
    {
        $role = Role::create([
            'name' => 'Role '.implode(' ', $permissions), 'slug' => 'role-'.uniqid(), 'organization_id' => $this->organization->id,
            'is_system' => false, 'permissions' => $permissions,
        ]);
        $user = User::factory()->forOrganization($this->organization->id)->create();
        $user->roles()->attach($role->id);
        $this->warehouseA->users()->attach($user->id);

        return $user;
    }

    private function plan(User $viewer, array $items): array
    {
        return app(OrderFulfillmentPlanner::class)->plan($viewer, $items);
    }

    private function candidate(array $plan, int $warehouseId): array
    {
        return collect($plan['candidates'])->firstWhere('warehouse_id', $warehouseId);
    }

    public function test_whole_order_coverage_ranks_before_priority_and_combines_duplicate_lines(): void
    {
        $this->warehouseA->update(['priority' => 100]);
        $plan = $this->plan($this->admin, [
            ...$this->items(10), ...$this->items(20), ['product_id' => $this->productB->id, 'quantity' => 30],
        ]);
        $this->assertSame($this->warehouseB->id, $plan['recommended_warehouse_id']);
        $this->assertTrue($plan['candidates'][0]['can_fulfill']);
        $this->assertCount(2, $plan['candidates'][0]['lines']);
        $this->assertSame(30, $plan['candidates'][0]['lines'][0]['quantity']);
        $this->assertSame(100, $this->productA->fresh()->stock);
        $this->assertDatabaseCount('stock_reservations', 0);
    }

    public function test_scoped_warehouses_do_not_leak_sources_and_stock_filters_only_requested_products(): void
    {
        $plan = $this->plan($this->restricted, $this->items(70));
        $this->assertCount(1, $plan['candidates']);
        $candidate = $plan['candidates'][0];
        $this->assertSame(60, $candidate['lines'][0]['available']);
        $this->assertSame(10, $candidate['uncovered_units']);
        $this->assertSame([], $candidate['transfers']);
        $this->assertStringNotContainsString('Bravo', json_encode($plan));
        $this->assertCount(1, $candidate['lines']);
    }

    public function test_stock_balances_can_be_narrowed_to_some_products(): void
    {
        $service = app(StockBalanceService::class);
        $all = $service->query($this->admin, ['include_zero' => true])->get();
        $this->assertContains($this->productB->id, $all->pluck('product_id')->map(fn ($id) => (int) $id)->all());

        $rows = $service->query($this->admin, ['product_ids' => [$this->productA->id], 'include_zero' => true])->get();

        $this->assertCount(2, $rows, 'productA in both warehouses');
        $this->assertSame([$this->productA->id], $rows->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
        $this->assertSame([60, 40], $rows->sortBy('location_id')->pluck('on_hand')->map(fn ($q) => (int) $q)->values()->all());
    }

    public function test_global_holds_cap_suggestions_across_multiple_source_bins(): void
    {
        app(StockReservationService::class)->reserve($this->productA, null, 80, 'core', 'global');
        $candidate = $this->candidate($this->plan($this->admin, $this->items(70)), $this->warehouseA->id);
        $this->assertSame(20, $candidate['lines'][0]['available']);
        $this->assertSame(50, $candidate['uncovered_units']);
        $this->assertSame([], $candidate['transfers']);
    }

    public function test_incoming_stock_is_not_ready_and_does_not_generate_duplicate_transfers(): void
    {
        $service = app(StockTransferService::class);
        $transfer = $service->create($this->organization->id, $this->admin, [
            'from_location_id' => $this->locationA->id, 'to_location_id' => $this->locationB->id, 'items' => $this->items(10),
        ]);
        $service->ship($transfer, $this->admin);
        $candidate = $this->candidate($this->plan($this->admin, $this->items(50)), $this->warehouseB->id);
        $this->assertFalse($candidate['can_fulfill']);
        $this->assertSame(40, $candidate['lines'][0]['available']);
        $this->assertSame(10, $candidate['lines'][0]['in_transit']);
        $this->assertSame(0, $candidate['uncovered_units']);
        $this->assertSame([], $candidate['transfers']);
    }

    public function test_variant_bins_and_holds_produce_prefillable_transfer_suggestions(): void
    {
        $this->productA->update(['has_variants' => true]);
        $variant = ProductVariant::create([
            'organization_id' => $this->organization->id, 'product_id' => $this->productA->id,
            'sku' => 'PLAN-RED', 'title' => 'Red', 'stock' => 20, 'is_active' => true, 'option_values' => ['Colour' => 'Red'],
        ]);
        DB::transaction(fn () => app(ProductLocationStockService::class)->move($variant, $this->locationA->id, $this->locationB->id, 5));
        app(StockReservationService::class)->reserve($this->productA, $variant, 3, 'core', 'held', locationId: $this->locationA->id);
        $plan = $this->plan($this->admin, [['product_id' => $this->productA->id, 'product_variant_id' => $variant->id, 'quantity' => 10]]);
        $candidate = $this->candidate($plan, $this->warehouseB->id);
        $this->assertSame(5, $candidate['lines'][0]['available']);
        $suggestion = $candidate['transfers'][0];
        $this->assertSame(5, $suggestion['quantity']);
        $this->assertSame($variant->id, $suggestion['product_variant_id']);
        $this->actingAs($this->admin)->get(route('stock-transfers.create', array_intersect_key($suggestion, array_flip(['from_location_id', 'to_location_id', 'product_id', 'product_variant_id', 'quantity']))))
            ->assertOk()->assertInertia(fn ($page) => $page->where('prefill.product_variant_id', $variant->id)->where('prefill.quantity', 5));
        $this->assertDatabaseCount('stock_transfers', 0);
    }

    public function test_a_flagged_product_without_variants_is_planned_and_moved_by_the_product(): void
    {
        $this->productA->update(['has_variants' => true]);

        $plan = $this->plan($this->admin, $this->items(70));
        $candidate = $this->candidate($plan, $this->warehouseA->id);
        $this->assertSame([$this->productA->id, null, 70], [$candidate['lines'][0]['product_id'], $candidate['lines'][0]['product_variant_id'], $candidate['lines'][0]['quantity']]);
        $suggestion = $candidate['transfers'][0];
        $this->assertNull($suggestion['product_variant_id']);

        $query = array_intersect_key($suggestion, array_flip(['from_location_id', 'to_location_id', 'product_id', 'quantity']));
        $this->actingAs($this->admin)->get(route('stock-transfers.create', $query))
            ->assertOk()->assertInertia(fn ($page) => $page->where('prefill.product_id', $this->productA->id)->where('prefill.product_variant_id', null));

        // Once it has a variant, even an inactive one, it is sold by variant.
        ProductVariant::create([
            'organization_id' => $this->organization->id, 'product_id' => $this->productA->id,
            'sku' => 'PLAN-OLD', 'title' => 'Old', 'stock' => 0, 'is_active' => false, 'option_values' => ['Colour' => 'Old'],
        ]);
        try {
            $this->plan($this->admin, $this->items(70));
            $this->fail('A product-level line on a product sold by variant was planned.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items.0.product_variant_id', $e->errors());
        }
        $this->actingAs($this->admin)->get(route('stock-transfers.create', $query))->assertStatus(422);
    }

    public function test_mismatched_variants_and_foreign_products_are_rejected(): void
    {
        $foreign = Product::factory()->create();
        foreach ([['product_id' => $foreign->id, 'quantity' => 1], ['product_id' => $this->productA->id, 'product_variant_id' => 9999999, 'quantity' => 1]] as $item) {
            try {
                $this->plan($this->admin, [$item]);
                $this->fail('Invalid product selection was accepted.');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }

    public function test_rest_web_and_mcp_have_scoped_read_only_plans(): void
    {
        $clerk = $this->alphaUser(['create_orders', 'view_products']);
        $this->actingAs($clerk)->postJson(route('orders.fulfillment-plan'), ['items' => $this->items()])->assertOk()->assertJsonCount(1, 'candidates');
        Sanctum::actingAs($clerk);
        $this->postJson('/api/v1/orders/fulfillment-plan', ['items' => $this->items()])->assertOk()->assertJsonCount(1, 'candidates');
        InventorosServer::actingAs($clerk)->tool(PlanOrderFulfillmentTool::class, ['items' => $this->items()])->assertOk()->assertSee('Alpha Warehouse')->assertDontSee('Bravo Warehouse')->assertSee(UntrustedText::NOTICE_KEY);
        $this->actingAs($this->admin)->postJson(route('orders.fulfillment-plan'), ['items' => $this->items()])->assertOk()->assertJsonCount(2, 'candidates');
        $this->assertDatabaseCount('stock_reservations', 0);
    }

    public function test_planning_needs_both_create_orders_and_view_products(): void
    {
        foreach ([['create_orders'], ['view_products']] as $permissions) {
            $user = $this->alphaUser($permissions);
            $this->actingAs($user)->postJson(route('orders.fulfillment-plan'), ['items' => $this->items()])->assertForbidden();
            Sanctum::actingAs($user);
            $this->postJson('/api/v1/orders/fulfillment-plan', ['items' => $this->items()])->assertForbidden();
            InventorosServer::actingAs($user)->tool(PlanOrderFulfillmentTool::class, ['items' => $this->items()])->assertHasErrors();
        }
    }

    public function test_kit_lines_are_planned_through_their_components(): void
    {
        $kit = $this->makeProduct('Starter Kit', 'KIT-1', null, 0);
        $kit->update(['type' => 'kit']);
        ProductComponent::create(['parent_product_id' => $kit->id, 'component_product_id' => $this->productA->id, 'quantity' => 2, 'sort_order' => 0]);
        ProductComponent::create(['parent_product_id' => $kit->id, 'component_product_id' => $this->productB->id, 'quantity' => 1, 'sort_order' => 1]);

        // 10 kits draw 20 of A and 10 of B; 5 more A on a plain line joins A's balance.
        $plan = $this->plan($this->admin, [
            ['product_id' => $kit->id, 'quantity' => 10],
            ['product_id' => $this->productA->id, 'quantity' => 5],
        ]);

        $this->assertSame($this->warehouseB->id, $plan['recommended_warehouse_id']);
        $bravo = $this->candidate($plan, $this->warehouseB->id);
        $this->assertTrue($bravo['can_fulfill']);
        $lines = collect($bravo['lines'])->keyBy('sku');
        $this->assertSame(['ALPHA-1', 'BRAVO-1'], $lines->keys()->sort()->values()->all());
        $this->assertSame(25, $lines['ALPHA-1']['quantity']);
        $this->assertSame(['KIT-1'], $lines['ALPHA-1']['kit_skus']);
        $this->assertSame(10, $lines['BRAVO-1']['quantity']);

        // Alpha holds no B: the plan suggests moving B's 10 from Bravo.
        $alpha = $this->candidate($plan, $this->warehouseA->id);
        $this->assertFalse($alpha['can_fulfill']);
        $this->assertSame(10, $alpha['missing_units']);
        $this->assertSame([[$this->productB->id, $this->locationB->id, 10]], array_map(
            fn ($transfer) => [$transfer['product_id'], $transfer['from_location_id'], $transfer['quantity']],
            $alpha['transfers'],
        ));
        $this->assertSame(0, (int) $kit->fresh()->stock);
        $this->assertDatabaseCount('stock_reservations', 0);
    }

    public function test_a_kit_line_with_a_variant_is_rejected(): void
    {
        $kit = $this->makeProduct('Starter Kit', 'KIT-1', null, 0);
        $kit->update(['type' => 'kit']);
        ProductComponent::create(['parent_product_id' => $kit->id, 'component_product_id' => $this->productA->id, 'quantity' => 1, 'sort_order' => 0]);

        $this->expectException(ValidationException::class);
        $this->plan($this->admin, [['product_id' => $kit->id, 'product_variant_id' => 1, 'quantity' => 1]]);
    }

    public function test_prefill_rejects_inaccessible_sources_and_invalid_quantities(): void
    {
        $query = ['from_location_id' => $this->locationB->id, 'to_location_id' => $this->locationA->id, 'product_id' => $this->productA->id, 'quantity' => 1];
        $this->actingAs($this->restricted)->get(route('stock-transfers.create', $query))->assertForbidden();
        $this->actingAs($this->admin)->getJson(route('stock-transfers.create', $query + ['product_variant_id' => 9999999]))->assertUnprocessable();
        $this->actingAs($this->admin)->getJson(route('stock-transfers.create', ['quantity' => 0] + $query))->assertUnprocessable();
    }
}
