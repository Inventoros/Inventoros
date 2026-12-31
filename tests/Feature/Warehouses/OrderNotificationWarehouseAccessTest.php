<?php

declare(strict_types=1);

namespace Tests\Feature\Warehouses;

use App\Models\Notification;
use App\Models\Order\Order;
use App\Models\Role;
use App\Models\Scopes\OrganizationScope;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A new order alert names the order, its customer and its total, so it goes
 * only to the people who may see that order on the orders list.
 */
final class OrderNotificationWarehouseAccessTest extends TestCase
{
    use RefreshDatabase, WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWarehouseAccess();

        $role = Role::create([
            'organization_id' => $this->organization->id,
            'name' => 'Order Desk', 'slug' => 'order-desk-'.uniqid(), 'permissions' => ['view_orders'],
        ]);
        $this->restricted->roles()->attach($role->id);
        $this->unassigned->roles()->attach($role->id);
    }

    private function order(?int $warehouseId): Order
    {
        return (new Order)->forceFill([
            'id' => 1, 'organization_id' => $this->organization->id, 'created_by' => $this->admin->id,
            'order_number' => 'ORD-1', 'customer_name' => 'Customer', 'total' => 10, 'warehouse_id' => $warehouseId,
        ]);
    }

    private function notified(User $user): bool
    {
        return Notification::withoutGlobalScope(OrganizationScope::class)
            ->where('user_id', $user->id)->where('type', 'order_created')->exists();
    }

    public function test_an_order_in_another_warehouse_is_not_announced_to_a_restricted_user(): void
    {
        NotificationService::createOrderCreatedNotification($this->order($this->warehouseB->id));

        $this->assertFalse($this->notified($this->restricted));
        $this->assertTrue($this->notified($this->unassigned));
    }

    public function test_orders_in_the_users_warehouse_or_in_none_are_announced(): void
    {
        NotificationService::createOrderCreatedNotification($this->order($this->warehouseA->id));
        $this->assertTrue($this->notified($this->restricted));

        Notification::withoutGlobalScope(OrganizationScope::class)->delete();
        NotificationService::createOrderCreatedNotification($this->order(null));
        $this->assertTrue($this->notified($this->restricted));
    }
}
