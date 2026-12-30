<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockAudit;
use App\Models\Inventory\StockTransfer;
use App\Models\Inventory\Supplier;
use App\Models\Order\Order;
use App\Models\Order\ReturnOrder;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * Pages that name the colleague who made or approved a record (stock
 * adjustments, the stock movement report, audits, transfers, returns,
 * purchase orders) send that colleague's id and name, not their email,
 * base role, two-factor status or preferences.
 */
final class ColleagueDetailsExposureTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private const EMAIL = 'colleague-secret@org.test';

    private Organization $org;

    private User $colleague;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        $this->withoutVite();

        $this->org = $this->makeOrganization('Acme');
        $this->colleague = User::create([
            'name' => 'Colleague Name', 'email' => self::EMAIL, 'password' => bcrypt('x'),
            'organization_id' => $this->org->id, 'role' => 'admin',
        ]);
    }

    private function assertNameOnly(TestResponse $response, string $path): void
    {
        $response->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where("{$path}.id", $this->colleague->id)
                ->where("{$path}.name", 'Colleague Name')
                ->missing("{$path}.email")
                ->missing("{$path}.role")
                ->missing("{$path}.two_factor_enabled")
                ->missing("{$path}.notification_preferences"));
        $response->assertDontSee(self::EMAIL, false);
    }

    public function test_stock_adjustment_pages_and_the_movement_report_name_the_colleague_only(): void
    {
        $product = $this->makeProduct($this->org);
        $adjustment = StockAdjustment::create([
            'organization_id' => $this->org->id, 'product_id' => $product->id, 'user_id' => $this->colleague->id,
            'type' => 'manual', 'quantity_before' => 5, 'quantity_after' => 6, 'adjustment_quantity' => 1, 'reason' => 'Count',
        ]);
        $viewer = $this->makeMember($this->org, ['manage_stock', 'view_reports']);

        $this->assertNameOnly($this->actingAs($viewer)->get(route('stock-adjustments.index')), 'adjustments.data.0.user');
        $this->assertNameOnly($this->actingAs($viewer)->get(route('stock-adjustments.show', $adjustment)), 'adjustment.user');
        $this->assertNameOnly($this->actingAs($viewer)->get(route('reports.stock-movement')), 'adjustments.data.0.user');
    }

    public function test_the_stock_adjustment_page_keeps_the_email_with_view_users(): void
    {
        $product = $this->makeProduct($this->org);
        $adjustment = StockAdjustment::create([
            'organization_id' => $this->org->id, 'product_id' => $product->id, 'user_id' => $this->colleague->id,
            'type' => 'manual', 'quantity_before' => 5, 'quantity_after' => 6, 'adjustment_quantity' => 1, 'reason' => 'Count',
        ]);

        $this->actingAs($this->makeMember($this->org, ['manage_stock', 'view_users']))
            ->get(route('stock-adjustments.show', $adjustment))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('adjustment.user.email', self::EMAIL)
                ->missing('adjustment.user.two_factor_enabled'));
    }

    public function test_purchase_order_pages_name_the_creator_and_approver_only(): void
    {
        $supplier = Supplier::create(['organization_id' => $this->org->id, 'name' => 'Bolt', 'is_active' => true]);
        $po = PurchaseOrder::create([
            'organization_id' => $this->org->id, 'supplier_id' => $supplier->id, 'po_number' => 'PO-CD-1',
            'status' => 'sent', 'order_date' => now()->toDateString(), 'subtotal' => 0, 'tax' => 0, 'total' => 0, 'currency' => 'USD',
            'created_by' => $this->colleague->id, 'approved_by' => $this->colleague->id,
        ]);
        $viewer = $this->makeMember($this->org, ['view_purchase_orders']);

        $this->assertNameOnly($this->actingAs($viewer)->get(route('purchase-orders.index')), 'purchaseOrders.data.0.creator');
        $show = $this->actingAs($viewer)->get(route('purchase-orders.show', $po));
        $this->assertNameOnly($show, 'purchaseOrder.creator');
        $this->assertNameOnly($show, 'purchaseOrder.approver');
    }

    public function test_transfer_audit_and_return_pages_name_the_colleague_only(): void
    {
        $from = $this->makeLocation($this->org, 'From');
        $to = $this->makeLocation($this->org, 'To');
        $transfer = StockTransfer::create([
            'organization_id' => $this->org->id, 'transfer_number' => 'ST-CD-1', 'from_location_id' => $from->id,
            'to_location_id' => $to->id, 'transferred_by' => $this->colleague->id, 'status' => 'pending',
        ]);
        $audit = StockAudit::create([
            'organization_id' => $this->org->id, 'audit_number' => 'SA-CD-1', 'name' => 'Count', 'status' => 'draft',
            'audit_type' => 'cycle', 'created_by' => $this->colleague->id,
        ]);
        $order = Order::withoutGlobalScopes()->create([
            'organization_id' => $this->org->id, 'order_number' => 'ORD-CD-1', 'source' => 'manual', 'customer_name' => 'C',
            'status' => 'delivered', 'subtotal' => 0, 'tax' => 0, 'shipping' => 0, 'total' => 0, 'currency' => 'USD', 'order_date' => now(),
        ]);
        $return = ReturnOrder::create([
            'organization_id' => $this->org->id, 'order_id' => $order->id, 'return_number' => 'RMA-CD-1',
            'type' => 'return', 'status' => 'pending', 'reason' => 'x', 'refund_amount' => 0, 'processed_by' => $this->colleague->id,
        ]);
        $viewer = $this->makeMember($this->org, ['transfer_stock', 'view_stock_audits', 'manage_returns']);

        $this->assertNameOnly($this->actingAs($viewer)->get(route('stock-transfers.index')), 'transfers.data.0.transferred_by');
        $this->assertNameOnly($this->actingAs($viewer)->get(route('stock-transfers.show', $transfer)), 'transfer.transferred_by');
        $this->assertNameOnly($this->actingAs($viewer)->get(route('stock-audits.index')), 'audits.data.0.creator');
        $this->assertNameOnly($this->actingAs($viewer)->get(route('stock-audits.show', $audit)), 'audit.creator');
        $this->assertNameOnly($this->actingAs($viewer)->get(route('returns.index')), 'returns.data.0.processor');
        $this->assertNameOnly($this->actingAs($viewer)->get(route('returns.show', $return)), 'returnOrder.processor');
    }

    // ---- Warehouse pages --------------------------------------------------

    private function warehouseWithColleague(): Warehouse
    {
        $warehouse = Warehouse::create(['organization_id' => $this->org->id, 'name' => 'Main', 'code' => 'MAIN', 'is_active' => true]);
        $warehouse->users()->attach($this->colleague->id);

        return $warehouse;
    }

    public function test_the_warehouse_edit_page_lists_members_only_for_users_who_manage_warehouse_access(): void
    {
        $warehouse = $this->warehouseWithColleague();

        $this->actingAs($this->makeMember($this->org, ['view_warehouses', 'edit_warehouses']))
            ->get(route('warehouses.edit', $warehouse))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('users', []))
            ->assertDontSee(self::EMAIL, false);

        $this->actingAs($this->makeMember($this->org, ['view_warehouses', 'manage_warehouse_users']))
            ->get(route('warehouses.edit', $warehouse))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('users', 3)->where('users.0.email', self::EMAIL));
    }

    public function test_the_warehouse_page_names_assigned_users_without_their_email_without_view_users(): void
    {
        $warehouse = $this->warehouseWithColleague();

        $this->actingAs($this->makeMember($this->org, ['view_warehouses']))
            ->get(route('warehouses.show', $warehouse))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('assignedUsers.0.name', 'Colleague Name')
                ->missing('assignedUsers.0.email'))
            ->assertDontSee(self::EMAIL, false);

        $this->actingAs($this->makeMember($this->org, ['view_warehouses', 'view_users']))
            ->get(route('warehouses.show', $warehouse))
            ->assertInertia(fn (Assert $page) => $page->where('assignedUsers.0.email', self::EMAIL));
    }

    public function test_rest_warehouse_names_assigned_users_without_their_email_without_view_users(): void
    {
        $warehouse = $this->warehouseWithColleague();
        $user = $this->makeMember($this->org, ['view_warehouses', 'view_users']);

        $this->withToken($user->createToken('wh', ['view_warehouses'])->plainTextToken)
            ->getJson("/api/v1/warehouses/{$warehouse->id}")
            ->assertOk()
            ->assertJsonPath('data.users.0.name', 'Colleague Name')
            ->assertJsonMissingPath('data.users.0.email')
            ->assertDontSee(self::EMAIL, false);
    }
}
