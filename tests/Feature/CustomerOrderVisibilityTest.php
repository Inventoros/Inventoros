<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\OrderInvoiceEmail;
use App\Models\Auth\Organization;
use App\Models\Customer;
use App\Models\Order\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * A customer's orders need view_orders on the customer page, and the
 * customer record's email (where an invoice went when the order has no
 * email of its own) needs view_customers wherever invoice_sent_to shows.
 */
final class CustomerOrderVisibilityTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private const RECORD_EMAIL = 'ar-secret@cust.test';

    private Organization $org;

    private Customer $customer;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->markInstalled();
        $this->withoutVite();

        $this->org = $this->makeOrganization('Acme');
        $this->customer = Customer::create(['organization_id' => $this->org->id, 'name' => 'Casey Co', 'email' => self::RECORD_EMAIL]);
        $this->order = Order::withoutGlobalScopes()->create([
            'organization_id' => $this->org->id, 'order_number' => 'ORD-CV-1', 'source' => 'manual',
            'customer_id' => $this->customer->id, 'customer_name' => 'Casey Co', 'customer_email' => null,
            'customer_address' => '1 Hidden St', 'notes' => 'ORDER-NOTES-SECRET',
            'status' => 'pending', 'subtotal' => 20, 'tax' => 0, 'shipping' => 0, 'total' => 20,
            'currency' => 'USD', 'order_date' => now(),
        ]);
    }

    private function sendToRecordEmail(): void
    {
        $this->order->forceFill(['invoice_number' => 'INV-1', 'invoice_sent_to' => self::RECORD_EMAIL, 'invoice_sent_at' => now()])->save();
    }

    // ---- Customer page ----------------------------------------------------

    public function test_the_customer_page_leaves_out_orders_without_view_orders(): void
    {
        $response = $this->actingAs($this->makeMember($this->org, ['view_customers']))
            ->get(route('customers.show', $this->customer))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('customer.orders')
                ->where('orders', null));

        $response->assertDontSee('ORDER-NOTES-SECRET', false);
        $response->assertDontSee('1 Hidden St', false);
    }

    public function test_the_customer_page_lists_order_summaries_with_view_orders(): void
    {
        $response = $this->actingAs($this->makeMember($this->org, ['view_customers', 'view_orders']))
            ->get(route('customers.show', $this->customer))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('customer.orders')
                ->where('orders.0.id', $this->order->id)
                ->where('orders.0.order_number', 'ORD-CV-1')
                ->where('orders.0.status', 'pending')
                ->has('orders.0.total')
                ->missing('orders.0.notes'));

        $response->assertDontSee('ORDER-NOTES-SECRET', false);
    }

    // ---- invoice_sent_to --------------------------------------------------

    public function test_graphql_invoice_sent_to_hides_the_customer_record_email_without_view_customers(): void
    {
        $this->sendToRecordEmail();
        Sanctum::actingAs($this->makeMember($this->org, ['view_orders']));

        $this->postJson('/graphql', ['query' => "{ order(id: {$this->order->id}) { invoice_number invoice_sent_to } }"])
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('data.order.invoice_number', 'INV-1')
            ->assertJsonPath('data.order.invoice_sent_to', null);
    }

    public function test_graphql_invoice_sent_to_needs_view_customers_on_the_token(): void
    {
        $this->sendToRecordEmail();
        $user = $this->makeMember($this->org, ['view_orders', 'view_customers']);

        $this->withToken($user->createToken('orders', ['view_orders'])->plainTextToken)
            ->postJson('/graphql', ['query' => "{ order(id: {$this->order->id}) { invoice_sent_to } }"])
            ->assertJsonPath('data.order.invoice_sent_to', null);
    }

    public function test_graphql_invoice_sent_to_is_shown_with_view_customers(): void
    {
        $this->sendToRecordEmail();
        Sanctum::actingAs($this->makeMember($this->org, ['view_orders', 'view_customers']));

        $this->postJson('/graphql', ['query' => "{ order(id: {$this->order->id}) { invoice_sent_to } }"])
            ->assertJsonPath('data.order.invoice_sent_to', self::RECORD_EMAIL);
    }

    public function test_invoice_sent_to_is_shown_when_it_is_the_orders_own_email(): void
    {
        $this->order->forceFill(['customer_email' => 'buyer@order.test', 'invoice_number' => 'INV-1', 'invoice_sent_to' => 'buyer@order.test', 'invoice_sent_at' => now()])->save();
        Sanctum::actingAs($this->makeMember($this->org, ['view_orders']));

        $this->postJson('/graphql', ['query' => "{ order(id: {$this->order->id}) { invoice_sent_to } }"])
            ->assertJsonPath('data.order.invoice_sent_to', 'buyer@order.test');
    }

    public function test_rest_hides_the_customer_record_email_without_view_customers(): void
    {
        $this->sendToRecordEmail();
        $viewer = $this->makeMember($this->org, ['view_orders']);

        $this->withToken($viewer->createToken('orders', ['view_orders'])->plainTextToken)
            ->getJson("/api/v1/orders/{$this->order->id}")
            ->assertOk()
            ->assertJsonPath('data.invoice_sent_to', null)
            ->assertDontSee(self::RECORD_EMAIL, false);
    }

    public function test_the_order_page_hides_the_customer_record_email_without_view_customers(): void
    {
        $this->sendToRecordEmail();

        $this->actingAs($this->makeMember($this->org, ['view_orders']))
            ->get(route('orders.show', $this->order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('order.invoice_sent_to', null))
            ->assertDontSee(self::RECORD_EMAIL, false);
    }

    public function test_the_invoice_email_flash_does_not_name_the_customer_record_email_without_view_customers(): void
    {
        $this->actingAs($this->makeMember($this->org, ['view_orders', 'edit_orders']))
            ->post(route('orders.invoice.email', $this->order))
            ->assertRedirect()
            ->assertSessionHas('success', fn (string $message) => ! str_contains($message, self::RECORD_EMAIL));

        Mail::assertQueued(OrderInvoiceEmail::class, fn ($mail) => $mail->hasTo(self::RECORD_EMAIL));
    }
}
