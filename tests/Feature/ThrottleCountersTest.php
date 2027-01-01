<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A plain throttle:N,M counts every such route of a user together, so heavy
 * use of one (a handheld scanner sends hundreds of requests a minute) would
 * answer 429 on another. Each limited route keeps a counter of its own.
 */
final class ThrottleCountersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Mail::fake();
        $organization = Organization::factory()->create();
        $this->admin = User::factory()->create(['organization_id' => $organization->id]);
        $this->admin->forceFill(['role' => 'admin'])->save();
        $this->actingAs($this->admin);
    }

    private function hit(string $method, string $route, int $times, array $data = []): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->json($method, route($route), $data);
        }
    }

    private function assertNotLimited(TestResponse $response): void
    {
        $this->assertNotSame(429, $response->getStatusCode(), 'The route answered 429 Too Many Requests.');
    }

    public function test_scanning_does_not_use_up_the_test_email_and_rate_sync_limits(): void
    {
        $this->hit('POST', 'scan.resolve', 7);

        $this->assertNotLimited($this->postJson(route('settings.email.test'), ['email' => 'admin@example.com']));
        $this->assertNotLimited($this->postJson(route('settings.exchange-rates.sync')));
    }

    public function test_the_test_email_keeps_its_own_limit_of_six_a_minute(): void
    {
        $this->hit('POST', 'settings.email.test', 6, ['email' => 'admin@example.com']);

        $this->postJson(route('settings.email.test'), ['email' => 'admin@example.com'])->assertTooManyRequests();
        $this->assertNotLimited($this->postJson(route('settings.exchange-rates.sync')));
    }

    public function test_scanning_does_not_use_up_the_organization_switch_limit(): void
    {
        // A minute of steady scanning, well within the station's 600.
        $this->hit('POST', 'scan.resolve', 31);

        $this->assertNotLimited($this->postJson(route('organizations.switch'), ['organization_id' => 0]));
    }

    public function test_the_station_keeps_its_own_limit(): void
    {
        $this->hit('POST', 'scan.resolve', 600);

        $this->postJson(route('scan.resolve'))->assertTooManyRequests();
    }

    public function test_rate_quotes_do_not_use_up_the_account_route_limits(): void
    {
        // The purchase order form asks for a rate as the supplier changes.
        $this->hit('GET', 'purchase-orders.exchange-rate', 31);

        $this->assertNotLimited($this->postJson(route('organizations.switch'), ['organization_id' => 0]));
        $this->assertNotLimited($this->postJson(route('organizations.store')));
        $this->assertNotLimited($this->postJson(route('account.invitations.accept', ['invitation' => 0])));
        $this->assertNotLimited($this->postJson(route('two-factor.challenge.verify')));
    }

    public function test_the_organization_switch_keeps_its_own_limit(): void
    {
        $this->hit('POST', 'organizations.switch', 30, ['organization_id' => 0]);

        $this->postJson(route('organizations.switch'), ['organization_id' => 0])->assertTooManyRequests();
        $this->assertNotLimited($this->postJson(route('organizations.store')));
    }

    public function test_rate_quotes_do_not_use_up_the_customer_contact_limit(): void
    {
        $customer = Customer::factory()->create(['organization_id' => $this->admin->organization_id]);
        $this->hit('GET', 'purchase-orders.exchange-rate', 31);

        $this->assertNotLimited($this->postJson(route('customers.contacts.store', $customer)));
    }

    public function test_rate_quotes_keep_their_own_limit(): void
    {
        $this->hit('GET', 'purchase-orders.exchange-rate', 60);

        $this->getJson(route('purchase-orders.exchange-rate'))->assertTooManyRequests();
    }

    public function test_no_web_route_uses_a_throttle_shared_with_other_routes(): void
    {
        $shared = [];

        foreach (Route::getRoutes() as $route) {
            // routes/api.php has its own limiters, reviewed with the API.
            if (str_starts_with($route->uri(), 'api/')) {
                continue;
            }

            foreach ($route->gatherMiddleware() as $middleware) {
                if (! is_string($middleware) || ! str_starts_with($middleware, 'throttle:')) {
                    continue;
                }

                // A named limiter (throttle:member-lookup) or a third argument
                // (throttle:6,1,email-test) keeps a counter of its own.
                $arguments = explode(',', substr($middleware, strlen('throttle:')));
                if (is_numeric($arguments[0]) && count($arguments) < 3) {
                    $shared[] = $route->getName().' ('.$middleware.')';
                }
            }
        }

        $this->assertSame([], $shared, 'Give each throttle a key prefix: throttle:N,M,<name>.');
    }
}
