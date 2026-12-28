<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderApprovalStatus;
use App\Enums\OrderStatus;
use App\Mail\OrderApprovalEmail;
use App\Mail\OrderStatusEmail;
use App\Models\Auth\Organization;
use App\Models\Order\Order;
use App\Models\Setting;
use App\Models\System\SystemSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Order emails show amounts in the order's own currency.
 */
class OrderEmailCurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_emails_show_the_total_in_the_orders_currency(): void
    {
        SystemSetting::set('installed', true, 'boolean');

        $organization = Organization::create([
            'name' => 'Northwind Supply', 'email' => 'hello@northwind.test', 'currency' => 'USD', 'timezone' => 'UTC',
        ]);
        Setting::create(['organization_id' => $organization->id, 'key' => 'email.provider', 'value' => 'array', 'encrypted' => false]);

        $order = Order::create([
            'organization_id' => $organization->id,
            'order_number' => 'ORD-EUR-1',
            'source' => 'manual',
            'customer_name' => 'Casey Customer',
            'status' => OrderStatus::SHIPPED,
            'approval_status' => OrderApprovalStatus::APPROVED,
            'subtotal' => 1234.5, 'tax' => 0, 'shipping' => 0, 'total' => 1234.5,
            'currency' => 'EUR',
            'order_date' => now(),
        ]);

        $data = ['order' => $order, 'organization_id' => $organization->id, 'notification_url' => 'https://example.test/orders/1'];

        $mailables = [
            'approval' => new OrderApprovalEmail($data),
            'status' => new OrderStatusEmail($data + ['old_status' => 'pending', 'new_status' => 'shipped']),
        ];

        foreach ($mailables as $name => $mailable) {
            $html = $mailable->render();

            $this->assertStringContainsString('1,234.50 EUR', $html, $name);
            $this->assertStringNotContainsString('$', $html, $name);
            $mailable->assertSeeInText('1,234.50 EUR');
            $mailable->assertDontSeeInText('$');
        }
    }
}
