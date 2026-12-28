<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Observers;

use App\Domains\Notifications\Models\Webhook;
use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\SecurityEventLogger;

/**
 * Records who created, changed or deleted a webhook, with its URL and
 * events: a webhook sends the organization's data to that URL. The signing
 * secret is never recorded; a new secret shows only as `secret` in the
 * list of changed fields.
 *
 * Only changes made by a signed-in user (web or API) are recorded, so
 * seeders and imports stay quiet.
 */
final class WebhookSecurityObserver
{
    /** Columns whose change is not a change to the webhook. */
    private const IGNORED = ['created_at', 'updated_at'];

    public function __construct(private readonly SecurityEventLogger $logger) {}

    public function created(Webhook $webhook): void
    {
        $this->log(SecurityEvent::WEBHOOK_CREATED, $webhook, $this->describe($webhook));
    }

    public function updated(Webhook $webhook): void
    {
        $changed = array_values(array_diff(array_keys($webhook->getChanges()), self::IGNORED));
        if ($changed === []) {
            return;
        }

        $properties = ['changed' => $changed] + $this->describe($webhook);

        if (in_array('url', $changed, true)) {
            $properties['previous_url'] = $webhook->getOriginal('url');
        }
        if (in_array('events', $changed, true)) {
            $properties['previous_events'] = array_values((array) $webhook->getOriginal('events'));
        }

        $this->log(SecurityEvent::WEBHOOK_UPDATED, $webhook, $properties);
    }

    public function deleted(Webhook $webhook): void
    {
        $this->log(SecurityEvent::WEBHOOK_DELETED, $webhook, $this->describe($webhook));
    }

    /**
     * @return array{name: string, url: string, events: list<string>, is_active: bool}
     */
    private function describe(Webhook $webhook): array
    {
        return [
            'name' => (string) $webhook->name,
            'url' => (string) $webhook->url,
            'events' => array_values((array) $webhook->events),
            'is_active' => (bool) $webhook->is_active,
        ];
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function log(SecurityEvent $event, Webhook $webhook, array $properties): void
    {
        $actor = auth()->user();
        if (! $actor instanceof User) {
            return;
        }

        $this->logger->record(
            $event,
            $webhook,
            $actor,
            $properties,
            $event->label().': '.$webhook->name,
            $webhook->organization_id ?? $actor->organization_id,
        );
    }
}
