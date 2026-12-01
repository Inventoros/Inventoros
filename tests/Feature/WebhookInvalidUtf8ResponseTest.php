<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Notifications\Jobs\WebhookDeliveryJob;
use App\Models\Auth\Organization;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Support\PublicHostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * MySQL and PostgreSQL refuse text that is not valid UTF-8 (PostgreSQL also
 * NUL bytes). A reply like that must not make an accepted delivery fail,
 * because a failed delivery is sent again.
 */
class WebhookInvalidUtf8ResponseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(PublicHostResolver::class)->shouldReceive('resolve')->andReturn(['93.184.215.14']);

        // SQLite stores any bytes; refuse what the other databases refuse.
        WebhookDelivery::saving(function (WebhookDelivery $delivery) {
            $body = $delivery->response_body;
            if ($body !== null && (! mb_check_encoding($body, 'UTF-8') || str_contains($body, "\0"))) {
                throw new \RuntimeException('Incorrect string value for column response_body');
            }
        });
    }

    private function delivery(): WebhookDelivery
    {
        $org = Organization::create(['name' => 'Hooks', 'email' => 'hooks@test.com']);
        $webhook = Webhook::create([
            'organization_id' => $org->id, 'name' => 'Receiver', 'url' => 'https://example.com/hook',
            'secret' => 's', 'events' => ['order.created'], 'is_active' => true,
        ]);

        return WebhookDelivery::create([
            'webhook_id' => $webhook->id, 'organization_id' => $org->id,
            'event' => 'order.created', 'payload' => ['a' => 1], 'status' => 'pending',
        ]);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function replies(): array
    {
        return [
            'latin-1 text' => ["OK re\xe7u", 'OK re?u'],
            'NUL bytes' => ["OK\0\0done", 'OKdone'],
            'valid UTF-8' => ['OK reçu', 'OK reçu'],
        ];
    }

    #[DataProvider('replies')]
    public function test_an_accepted_delivery_stays_delivered_whatever_the_reply_body(string $reply, string $stored): void
    {
        Http::fake(['*' => Http::response($reply, 200)]);
        $delivery = $this->delivery();

        (new WebhookDeliveryJob($delivery))->handle();

        $delivery->refresh();
        $this->assertSame('success', $delivery->status);
        $this->assertSame(200, $delivery->response_status);
        $this->assertSame($stored, $delivery->response_body);
        $this->assertNull($delivery->next_retry_at);
        Http::assertSentCount(1);
    }

    public function test_a_refused_delivery_with_such_a_reply_keeps_its_status_and_retry_time(): void
    {
        Http::fake(['*' => Http::response("Erreur re\xe7ue", 500)]);
        $delivery = $this->delivery();

        try {
            (new WebhookDeliveryJob($delivery))->handle();
            $this->fail('An HTTP 500 must be retried.');
        } catch (\Exception $e) {
            $this->assertSame('Webhook returned 500', $e->getMessage());
        }

        $delivery->refresh();
        $this->assertSame(500, $delivery->response_status);
        $this->assertNotNull($delivery->next_retry_at);
    }

    public function test_an_error_message_with_invalid_bytes_is_stored(): void
    {
        $delivery = $this->delivery();

        (new WebhookDeliveryJob($delivery))->failed(new \RuntimeException("cURL error: re\xe7u"));

        $delivery->refresh();
        $this->assertSame('failed', $delivery->status);
        $this->assertSame('cURL error: re?u', $delivery->response_body);
    }
}
