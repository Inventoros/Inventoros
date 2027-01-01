<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Order\Order;
use App\Models\Order\ReturnOrder;
use App\Models\System\SystemSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Order and return numbers carry the organization's day, the one the order
 * is dated on, not the server's.
 */
final class OrderNumberDayTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_and_return_numbers_carry_the_organizations_day(): void
    {
        SystemSetting::set('installed', true, 'boolean');
        // Auckland is 13 hours ahead of UTC on 31 December.
        $org = Organization::create(['name' => 'Kiwi', 'email' => 'k@kiwi.test', 'currency' => 'NZD', 'timezone' => 'Pacific/Auckland']);
        $this->travelTo(Carbon::parse('2026-12-31 20:00:00', 'UTC'));

        $this->assertStringStartsWith('ORD-20270101-', Order::generateOrderNumber($org->id));
        $this->assertStringStartsWith('RMA-20270101-', ReturnOrder::generateReturnNumber($org->id));
    }
}
