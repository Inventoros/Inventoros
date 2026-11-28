<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Models\Inventory\StockAdjustment;
use App\Models\Order\Order;
use App\Models\Shipping\Shipment;
use App\Models\Warehouse;
use App\Services\Organizations\OrganizationActivitySummary;
use App\Support\Tenancy\OrganizationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Organizations\Concerns\BuildsOrganizations;
use Tests\TestCase;

final class OrganizationActivitySummaryTest extends TestCase
{
    use BuildsOrganizations, RefreshDatabase;

    public function test_a_job_counts_activity_in_the_inclusive_period_and_current_inventory_for_one_organization(): void
    {
        $from = Carbon::parse('2026-10-01 00:00:00');
        $to = Carbon::parse('2026-10-31 23:59:59');
        $target = $this->organization('Client');
        $other = $this->organization('Other');
        $this->addMember($target, $this->homeUser($other));
        foreach ([$target, $other] as $org) {
            $owner = $this->homeUser($org);
            Warehouse::factory()->create(['organization_id' => $org->id]);
            $product = $this->product($org, 'ACTIVE-'.$org->id);
            $this->product($org, 'INACTIVE-'.$org->id, ['is_active' => false]);
            foreach ([$from->copy()->subSecond(), $from, $to, $to->copy()->addSecond()] as $index => $at) {
                $order = Order::create([
                    'organization_id' => $org->id, 'order_number' => "ORD-{$org->id}-{$index}", 'status' => 'pending',
                    'customer_name' => 'Buyer', 'order_date' => $from, 'subtotal' => 10, 'total' => 10, 'currency' => 'USD',
                ]);
                $order->forceFill(['created_at' => $at])->saveQuietly();
                Shipment::create([
                    'organization_id' => $org->id, 'order_id' => $order->id, 'carrier' => 'manual',
                    'status' => 'shipped', 'shipped_at' => $at,
                ]);
                $quantity = $index + 1;
                StockAdjustment::create([
                    'organization_id' => $org->id, 'product_id' => $product->id, 'user_id' => $owner->id,
                    'type' => $index === 2 ? 'correction' : 'purchase',
                    'quantity_before' => 0, 'quantity_after' => $quantity, 'adjustment_quantity' => $quantity,
                ])->forceFill(['created_at' => $at])->saveQuietly();
            }
        }

        $this->assertGuest();
        $summary = app(OrganizationActivitySummary::class);
        $this->assertSame([
            'orders_created' => 2, 'shipments_shipped' => 2, 'purchase_receipts' => 1, 'units_received' => 2,
            'stock_adjustments' => 2, 'members' => 2, 'warehouses' => 1, 'active_products' => 1,
        ], $summary->for($target->id, $from->copy()->tz('America/Toronto'), $to->copy()->tz('America/Toronto')));
        $this->assertSame([
            'orders_created' => 0, 'shipments_shipped' => 0, 'purchase_receipts' => 0, 'units_received' => 0,
            'stock_adjustments' => 0, 'members' => 2, 'warehouses' => 1, 'active_products' => 1,
        ], $summary->for($target->id, $from->copy()->subYears(2), $from->copy()->subYear()));
        $this->assertFalse(app(OrganizationContext::class)->isScoped());
    }
}
