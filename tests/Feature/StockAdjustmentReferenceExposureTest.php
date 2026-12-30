<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Inventory\StockAdjustment;
use App\Models\Order\Order;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * The stock adjustment page names the record that caused the adjustment
 * (its number) without sending that record, and links to it only for a
 * viewer who may open it.
 */
final class StockAdjustmentReferenceExposureTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private User $admin;

    private Order $order;

    private StockAdjustment $adjustment;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        $this->markInstalled();
        $this->withoutVite();

        $this->org = $this->makeOrganization('Acme');
        $this->admin = $this->makeAdmin($this->org);
        $product = $this->makeProduct($this->org, ['stock' => 40]);

        $this->actingAs($this->admin);
        $this->order = app(OrderService::class)->create([
            'customer_name' => 'Buyer', 'customer_email' => 'secret@cust.test', 'notes' => 'ORDER-NOTES-SECRET',
            'status' => 'delivered', 'order_date' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 4, 'unit_price' => 10]],
        ], $this->admin);
        auth()->forgetGuards();

        $this->adjustment = StockAdjustment::where('reference_type', $this->order->getMorphClass())
            ->where('reference_id', $this->order->id)->firstOrFail();
    }

    public function test_a_stock_user_sees_the_reference_number_without_the_order(): void
    {
        $response = $this->actingAs($this->makeMember($this->org, ['manage_stock']))
            ->get(route('stock-adjustments.show', $this->adjustment))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('adjustment.reference')
                ->where('reference.id', $this->order->id)
                ->where('reference.number', $this->order->order_number)
                ->where('reference.url', null));

        $response->assertDontSee('secret@cust.test', false);
        $response->assertDontSee('ORDER-NOTES-SECRET', false);
    }

    public function test_the_reference_links_to_the_order_for_a_viewer_who_may_open_it(): void
    {
        $this->actingAs($this->makeMember($this->org, ['manage_stock', 'view_orders']))
            ->get(route('stock-adjustments.show', $this->adjustment))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('adjustment.reference')
                ->where('reference.number', $this->order->order_number)
                ->where('reference.url', route('orders.show', $this->order)));
    }
}
