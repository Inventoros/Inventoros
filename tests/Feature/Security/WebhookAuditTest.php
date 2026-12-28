<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Enums\SecurityEvent;
use App\Models\ActivityLog;
use App\Models\Auth\Organization;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * Creating, changing and deleting a webhook is recorded in the security log
 * with who did it, the URL and the events, and never the signing secret.
 */
class WebhookAuditTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $organization;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->withoutVite();
        $this->markInstalled();
        $this->organization = $this->makeOrganization('Acme');
        $this->admin = $this->makeAdmin($this->organization);
    }

    /**
     * @return Collection<int, ActivityLog>
     */
    private function logs(SecurityEvent $event): Collection
    {
        return ActivityLog::where('category', SecurityEvent::CATEGORY)->where('action', $event->value)->get();
    }

    private function webhook(): Webhook
    {
        return Webhook::create([
            'organization_id' => $this->organization->id,
            'name' => 'Hook',
            'url' => 'https://example.com/hook',
            'events' => ['order.created'],
            'is_active' => true,
        ]);
    }

    private function assertSecretNotLogged(string $secret): void
    {
        $this->assertStringNotContainsString($secret, ActivityLog::all()->toJson());
    }

    public function test_creating_a_webhook_records_the_url_and_events_but_not_the_secret(): void
    {
        $this->actingAs($this->admin)->post(route('webhooks.store'), [
            'name' => 'Order feed',
            'url' => 'https://receiver.example.com/orders',
            'events' => ['order.created', 'order.updated'],
            'is_active' => true,
        ])->assertRedirect(route('webhooks.index'));

        $webhook = Webhook::where('name', 'Order feed')->firstOrFail();
        $logs = $this->logs(SecurityEvent::WEBHOOK_CREATED);

        $this->assertCount(1, $logs);
        $this->assertSame($this->admin->id, $logs[0]->user_id);
        $this->assertSame($this->organization->id, $logs[0]->organization_id);
        $this->assertSame($webhook->id, $logs[0]->subject_id);
        $this->assertSame('https://receiver.example.com/orders', $logs[0]->properties['url']);
        $this->assertEqualsCanonicalizing(['order.created', 'order.updated'], $logs[0]->properties['events']);
        $this->assertArrayNotHasKey('secret', $logs[0]->properties);
        $this->assertSecretNotLogged($webhook->secret);
    }

    public function test_changing_a_webhook_records_what_changed(): void
    {
        $webhook = $this->webhook();

        $this->actingAs($this->admin)->put(route('webhooks.update', $webhook), [
            'name' => 'Hook',
            'url' => 'https://elsewhere.example.net/collect',
            'events' => ['order.created', 'customer.created'],
            'is_active' => true,
        ])->assertRedirect();

        $logs = $this->logs(SecurityEvent::WEBHOOK_UPDATED);
        $this->assertCount(1, $logs);
        $this->assertSame($this->admin->id, $logs[0]->user_id);
        $this->assertEqualsCanonicalizing(['url', 'events'], $logs[0]->properties['changed']);
        $this->assertSame('https://elsewhere.example.net/collect', $logs[0]->properties['url']);
        $this->assertSame('https://example.com/hook', $logs[0]->properties['previous_url']);
        $this->assertEqualsCanonicalizing(['order.created', 'customer.created'], $logs[0]->properties['events']);
        $this->assertSecretNotLogged($webhook->secret);
    }

    public function test_saving_a_webhook_unchanged_records_nothing(): void
    {
        $webhook = $this->webhook();

        $this->actingAs($this->admin)->put(route('webhooks.update', $webhook), [
            'name' => 'Hook',
            'url' => 'https://example.com/hook',
            'events' => ['order.created'],
            'is_active' => true,
        ])->assertRedirect();

        $this->assertCount(0, $this->logs(SecurityEvent::WEBHOOK_UPDATED));
    }

    public function test_regenerating_the_secret_is_recorded_without_it(): void
    {
        $webhook = $this->webhook();
        $old = $webhook->secret;

        $this->actingAs($this->admin)->post(route('webhooks.regenerate-secret', $webhook))->assertRedirect();

        $logs = $this->logs(SecurityEvent::WEBHOOK_UPDATED);
        $this->assertCount(1, $logs);
        $this->assertSame(['secret'], $logs[0]->properties['changed']);
        $this->assertSecretNotLogged($old);
        $this->assertSecretNotLogged($webhook->fresh()->secret);
    }

    public function test_deleting_a_webhook_records_its_url_and_events(): void
    {
        $webhook = $this->webhook();

        $this->actingAs($this->admin)->delete(route('webhooks.destroy', $webhook))->assertRedirect(route('webhooks.index'));

        $logs = $this->logs(SecurityEvent::WEBHOOK_DELETED);
        $this->assertCount(1, $logs);
        $this->assertSame($this->admin->id, $logs[0]->user_id);
        $this->assertSame($webhook->id, $logs[0]->subject_id);
        $this->assertSame('https://example.com/hook', $logs[0]->properties['url']);
        $this->assertSame(['order.created'], $logs[0]->properties['events']);
        $this->assertSecretNotLogged($webhook->secret);
    }

    public function test_a_webhook_created_over_the_api_is_recorded_with_the_token_user(): void
    {
        Sanctum::actingAs($this->admin);

        $secret = $this->postJson('/api/v1/webhooks', [
            'name' => 'ERP sync',
            'url' => 'https://erp.example.com/hooks',
            'events' => ['product.created'],
        ])->assertCreated()->json('secret');

        $logs = $this->logs(SecurityEvent::WEBHOOK_CREATED);
        $this->assertCount(1, $logs);
        $this->assertSame($this->admin->id, $logs[0]->user_id);
        $this->assertSame('https://erp.example.com/hooks', $logs[0]->properties['url']);
        $this->assertSecretNotLogged($secret);
    }

    /**
     * Receivers often carry their credential in the URL: in the userinfo,
     * the query string or the path. The activity log is readable by roles
     * that cannot see webhooks, so only the host and the first path
     * segment are kept.
     *
     * @return array<string, array{0: string, 1: string, 2: list<string>}>
     */
    public static function credentialUrls(): array
    {
        return [
            'userinfo, path and query' => [
                'https://hookuser:pw-s3cret@receiver.example.test/hook/abc123def?token=q-s3cret&x=1#frag-s3cret',
                'https://receiver.example.test/hook/…',
                ['hookuser', 'pw-s3cret', 'abc123def', 'q-s3cret', 'token', 'frag-s3cret'],
            ],
            'chat-style path secret' => [
                'https://hooks.example.com/services/T0ABCDEF1/B0GHIJKL2/zYxWvUtSrQpOnMlK',
                'https://hooks.example.com/services/…/…/…',
                ['T0ABCDEF1', 'B0GHIJKL2', 'zYxWvUtSrQpOnMlK'],
            ],
            'port kept, query dropped' => [
                'https://erp.example.com:8443/inbound?code=c0de-s3cret',
                'https://erp.example.com:8443/inbound',
                ['c0de-s3cret', 'code'],
            ],
        ];
    }

    /**
     * @param  list<string>  $secrets
     */
    #[DataProvider('credentialUrls')]
    public function test_credentials_in_a_webhook_url_are_never_recorded(string $url, string $recorded, array $secrets): void
    {
        $this->actingAs($this->admin);
        $webhook = Webhook::create([
            'organization_id' => $this->organization->id,
            'name' => 'Receiver',
            'url' => $url,
            'events' => ['order.created'],
            'is_active' => true,
        ]);
        $webhook->update(['url' => $url.'-changed', 'events' => ['order.updated']]);
        $webhook->update(['events' => ['order.created']]);
        $webhook->delete();

        $rows = ActivityLog::whereIn('action', [
            SecurityEvent::WEBHOOK_CREATED->value,
            SecurityEvent::WEBHOOK_UPDATED->value,
            SecurityEvent::WEBHOOK_DELETED->value,
        ])->orderBy('id')->get();
        $this->assertCount(4, $rows);
        $this->assertSame($recorded, $rows[0]->properties['url']);

        $this->assertTrue($rows[1]->properties['url_changed']);
        $this->assertSame($recorded, $rows[1]->properties['previous_url']);
        $this->assertFalse($rows[2]->properties['url_changed']);
        $this->assertArrayNotHasKey('previous_url', $rows[2]->properties);

        $logged = $rows->map(fn (ActivityLog $row) => json_encode($row->properties).' '.$row->description)->implode("\n");
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $logged);
        }
    }

    public function test_a_webhook_created_without_a_signed_in_user_is_not_recorded(): void
    {
        $this->webhook();

        $this->assertCount(0, $this->logs(SecurityEvent::WEBHOOK_CREATED));
    }
}
