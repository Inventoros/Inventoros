<?php

namespace Tests\Feature;

use App\Domains\Notifications\Models\WebhookDelivery;
use App\Jobs\WebhookDeliveryJob;
use App\Models\Auth\Organization;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Models\Webhook;
use App\Support\PublicHostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WebhookControllerTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $member;

    protected Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        $this->organization = Organization::create([
            'name' => 'Test Organization',
            'email' => 'test@organization.com',
            'currency' => 'USD',
            'timezone' => 'UTC',
        ]);

        $this->admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
        ]);
        $this->admin->forceFill(['role' => 'admin'])->save();

        $this->member = User::create([
            'name' => 'Member User',
            'email' => 'member@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
        ]);
        $this->member->forceFill(['role' => 'member'])->save();

        $this->createSystemRoles();

        // Bridge Laravel Gate to custom permission system used in WebhookController
        Gate::before(function ($user, $ability) {
            if ($user->hasPermission($ability)) {
                return true;
            }
        });
    }

    protected function createSystemRoles(): void
    {
        $adminRole = Role::firstOrCreate(
            ['slug' => 'system-administrator'],
            [
                'name' => 'Administrator',
                'is_system' => true,
                'permissions' => ['manage_organization'],
            ]
        );

        $memberRole = Role::firstOrCreate(
            ['slug' => 'system-member'],
            [
                'name' => 'Member',
                'is_system' => true,
                'permissions' => [],
            ]
        );

        $this->admin->roles()->syncWithoutDetaching([$adminRole->id]);
        $this->member->roles()->syncWithoutDetaching([$memberRole->id]);
    }

    protected function createWebhook(array $attributes = []): Webhook
    {
        $secret = $attributes['secret'] ?? 'test-secret';
        unset($attributes['secret']);

        $webhook = Webhook::create(array_merge([
            'organization_id' => $this->organization->id,
            'name' => 'Test Webhook',
            'url' => 'https://example.com/webhook',
            'events' => ['order.created'],
            'is_active' => true,
        ], $attributes));

        // `secret` is intentionally not mass-assignable; set it directly so a
        // test can pin a known value.
        $webhook->secret = $secret;
        $webhook->save();

        return $webhook;
    }

    public function test_webhook_secret_is_not_mass_assignable(): void
    {
        $webhook = new Webhook;
        $webhook->fill([
            'name' => 'Hook',
            'url' => 'https://example.com/hook',
            'events' => ['order.created'],
            'is_active' => true,
            'organization_id' => $this->organization->id,
            'secret' => 'attacker-chosen-secret',
        ]);

        // A request payload must never be able to set the signing secret.
        $this->assertNotSame('attacker-chosen-secret', $webhook->secret);
    }

    public function test_admin_can_view_webhooks_list(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('webhooks.index'));

        $response->assertStatus(200);
    }

    public function test_webhooks_have_no_create_route_because_creation_is_a_modal(): void
    {
        // Creation and editing happen in modals on the index and show pages,
        // so the resource must not register create/edit routes that point at
        // controller methods which do not exist.
        $this->assertFalse(Route::has('webhooks.create'));
        $this->assertFalse(Route::has('webhooks.edit'));

        $this->actingAs($this->admin)
            ->get('/webhooks/create')
            ->assertNotFound();
    }

    public function test_index_does_not_expose_the_webhook_signing_secret(): void
    {
        $this->createWebhook(['secret' => 'super-secret-signing-key']);

        $response = $this->actingAs($this->admin)->get(route('webhooks.index'));

        $response->assertStatus(200);
        // The signing secret must never be serialized into the page props —
        // anyone able to read them could forge signed deliveries.
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Settings/Webhooks/Index')
            ->missing('webhooks.0.secret')
        );
        $response->assertDontSee('super-secret-signing-key');
    }

    public function test_show_does_not_expose_the_webhook_signing_secret(): void
    {
        $webhook = $this->createWebhook(['secret' => 'super-secret-signing-key']);

        $response = $this->actingAs($this->admin)->get(route('webhooks.show', $webhook));

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Settings/Webhooks/Show')
            ->where('webhook.id', $webhook->id)
            ->missing('webhook.secret')
        );
        $response->assertDontSee('super-secret-signing-key');
    }

    public function test_creating_a_webhook_reveals_its_secret_exactly_once(): void
    {
        $response = $this->actingAs($this->admin)->post(route('webhooks.store'), [
            'name' => 'Reveal Once',
            'url' => 'https://example.com/hook',
            'events' => ['order.created'],
            'is_active' => true,
        ]);

        $response->assertRedirect(route('webhooks.index'));

        // The plaintext secret is handed back exactly once, via a one-time
        // flash, so the receiver can be configured without it living in props.
        $response->assertSessionHas('newWebhookSecret');
        $revealed = session('newWebhookSecret');
        $this->assertIsString($revealed);

        $webhook = Webhook::where('name', 'Reveal Once')->firstOrFail();
        $this->assertSame($webhook->secret, $revealed);
    }

    public function test_regenerating_the_secret_reveals_it_once_and_rotates_it(): void
    {
        $webhook = $this->createWebhook(['secret' => 'old-secret']);

        $response = $this->actingAs($this->admin)
            ->post(route('webhooks.regenerate-secret', $webhook));

        $response->assertRedirect(route('webhooks.show', $webhook));
        $response->assertSessionHas('newWebhookSecret');

        $revealed = session('newWebhookSecret');
        $this->assertNotSame('old-secret', $revealed);
        $this->assertSame($revealed, $webhook->fresh()->secret);
    }

    public function test_admin_can_create_webhook(): void
    {
        $webhookData = [
            'name' => 'New Webhook',
            'url' => 'https://example.com/new-webhook',
            'events' => ['order.created', 'product.updated'],
        ];

        $response = $this->actingAs($this->admin)
            ->post(route('webhooks.store'), $webhookData);

        $response->assertRedirect(route('webhooks.index'));

        $this->assertDatabaseHas('webhooks', [
            'name' => 'New Webhook',
            'organization_id' => $this->organization->id,
        ]);
    }

    public function test_admin_can_view_webhook(): void
    {
        $webhook = $this->createWebhook();

        $response = $this->actingAs($this->admin)
            ->get(route('webhooks.show', $webhook));

        $response->assertStatus(200);
    }

    public function test_webhook_edit_url_is_not_routed(): void
    {
        $webhook = $this->createWebhook();

        $this->actingAs($this->admin)
            ->get('/webhooks/'.$webhook->id.'/edit')
            ->assertNotFound();
    }

    public function test_admin_can_update_webhook(): void
    {
        $webhook = $this->createWebhook();

        $response = $this->actingAs($this->admin)
            ->put(route('webhooks.update', $webhook), [
                'name' => 'Updated Webhook',
                'url' => $webhook->url,
                'events' => $webhook->events,
            ]);

        $response->assertRedirect(route('webhooks.show', $webhook));

        $this->assertDatabaseHas('webhooks', [
            'id' => $webhook->id,
            'name' => 'Updated Webhook',
        ]);
    }

    public function test_admin_can_delete_webhook(): void
    {
        $webhook = $this->createWebhook();

        $response = $this->actingAs($this->admin)
            ->delete(route('webhooks.destroy', $webhook));

        $response->assertRedirect(route('webhooks.index'));

        $this->assertDatabaseMissing('webhooks', ['id' => $webhook->id]);
    }

    public function test_member_cannot_view_webhooks(): void
    {
        $response = $this->actingAs($this->member)
            ->get(route('webhooks.index'));

        $response->assertStatus(403);
    }

    public function test_guest_cannot_view_webhooks(): void
    {
        $response = $this->get(route('webhooks.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_webhook_creation_validates_required_fields(): void
    {
        $response = $this->actingAs($this->admin)
            ->post(route('webhooks.store'), [
                'name' => '',
                'url' => '',
            ]);

        $response->assertSessionHasErrors(['name', 'url']);
    }

    private function failedDelivery(Webhook $webhook, string $status = WebhookDelivery::STATUS_FAILED): WebhookDelivery
    {
        return WebhookDelivery::create([
            'webhook_id' => $webhook->id,
            'organization_id' => $webhook->organization_id,
            'event' => 'order.created',
            'payload' => ['id' => 1],
            'attempts' => 5,
            'status' => $status,
        ]);
    }

    public function test_a_failed_delivery_is_retried_once_however_often_retry_is_clicked(): void
    {
        Queue::fake();
        $delivery = $this->failedDelivery($this->createWebhook());

        $this->actingAs($this->admin)->post(route('webhook-deliveries.retry', $delivery))
            ->assertSessionHas('success', 'Delivery retry queued');
        // A double click: the first retry is already queued.
        $this->actingAs($this->admin)->post(route('webhook-deliveries.retry', $delivery))
            ->assertSessionHas('error', 'Only a failed delivery can be retried.');

        Queue::assertPushed(WebhookDeliveryJob::class, 1);
        $this->assertDatabaseHas('webhook_deliveries', ['id' => $delivery->id, 'status' => 'pending', 'attempts' => 0]);
    }

    public function test_a_delivery_that_succeeded_is_not_sent_again(): void
    {
        Queue::fake();
        $delivery = $this->failedDelivery($this->createWebhook(), WebhookDelivery::STATUS_SUCCESS);

        $this->actingAs($this->admin)->post(route('webhook-deliveries.retry', $delivery))
            ->assertSessionHas('error', 'Only a failed delivery can be retried.');

        Queue::assertNothingPushed();
        $this->assertDatabaseHas('webhook_deliveries', ['id' => $delivery->id, 'status' => 'success', 'attempts' => 5]);
    }

    public function test_a_delivery_of_another_organization_cannot_be_retried(): void
    {
        Queue::fake();
        $other = Organization::create(['name' => 'Other', 'email' => 'other@organization.com', 'currency' => 'USD', 'timezone' => 'UTC']);
        $delivery = $this->failedDelivery($this->createWebhook(['organization_id' => $other->id]));

        $this->actingAs($this->admin)->post(route('webhook-deliveries.retry', $delivery))->assertForbidden();
        $this->actingAs($this->member)->post(route('webhook-deliveries.retry', $this->failedDelivery($this->createWebhook())))->assertForbidden();

        Queue::assertNothingPushed();
        $this->assertDatabaseHas('webhook_deliveries', ['id' => $delivery->id, 'status' => 'failed']);
    }

    public function test_a_webhook_url_must_be_http_or_https(): void
    {
        $webhook = $this->createWebhook();

        // Deliveries refuse any other scheme, so the webhook would never work.
        foreach (['ftp://example.com/hook', 'file:///etc/passwd', 'gopher://example.com/'] as $url) {
            $this->actingAs($this->admin)
                ->post(route('webhooks.store'), ['name' => 'Hook', 'url' => $url, 'events' => ['order.created']])
                ->assertSessionHasErrors('url');
            $this->actingAs($this->admin)
                ->put(route('webhooks.update', $webhook), ['name' => 'Hook', 'url' => $url, 'events' => ['order.created']])
                ->assertSessionHasErrors('url');
        }

        $this->assertDatabaseCount('webhooks', 1);
        $this->assertSame('https://example.com/webhook', $webhook->fresh()->url);
        $this->actingAs($this->admin)
            ->post(route('webhooks.store'), ['name' => 'Hook', 'url' => 'http://example.com/hook', 'events' => ['order.created']])
            ->assertSessionHasNoErrors();
    }

    public function test_a_delivery_of_a_turned_off_webhook_is_not_retried(): void
    {
        Queue::fake();
        $delivery = $this->failedDelivery($this->createWebhook(['is_active' => false]));

        // The job would mark it failed again without sending anything.
        $this->actingAs($this->admin)->post(route('webhook-deliveries.retry', $delivery))
            ->assertSessionHas('error', 'Turn the webhook on to retry its deliveries.');

        Queue::assertNothingPushed();
        $this->assertDatabaseHas('webhook_deliveries', ['id' => $delivery->id, 'status' => 'failed', 'attempts' => 5]);
    }

    public function test_a_retry_the_queue_refuses_leaves_the_delivery_retryable(): void
    {
        $delivery = $this->failedDelivery($this->createWebhook());
        // The queue connection is down (for example Redis is unreachable).
        Queue::shouldReceive('connection')->andThrow(new \RuntimeException('Connection refused'));

        $this->actingAs($this->admin)->post(route('webhook-deliveries.retry', $delivery))
            ->assertSessionHas('error', 'The retry could not be queued. Try again in a moment.');

        // Still failed, so the retry button is shown and works once the queue is back.
        $this->assertDatabaseHas('webhook_deliveries', ['id' => $delivery->id, 'status' => 'failed', 'attempts' => 5]);
    }

    public function test_a_retry_run_on_the_sync_queue_reports_the_endpoints_refusal(): void
    {
        config(['queue.default' => 'sync']);
        $this->mock(PublicHostResolver::class)->shouldReceive('resolve')->with('example.com')->andReturn(['93.184.215.14']);
        Http::fake(['example.com/*' => Http::response('down for maintenance', 500)]);
        $delivery = $this->failedDelivery($this->createWebhook());

        // The job ran inline and was refused: the retry was not lost in a queue.
        $this->actingAs($this->admin)->post(route('webhook-deliveries.retry', $delivery))
            ->assertSessionHas('error', 'The retry was sent, but the endpoint did not accept it. See the delivery for its answer.');

        Http::assertSentCount(1);
        $delivery->refresh();
        $this->assertSame('failed', $delivery->status);
        $this->assertSame(1, (int) $delivery->attempts);
        $this->assertSame(500, (int) $delivery->response_status);
    }
}
