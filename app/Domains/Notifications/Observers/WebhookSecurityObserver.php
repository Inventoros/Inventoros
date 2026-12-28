<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Observers;

use App\Domains\Notifications\Models\Webhook;
use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\SecurityEventLogger;
use App\Support\CanonicalJson;

/**
 * Records who created, changed or deleted a webhook, with where it sends
 * data and its events. The signing secret is never recorded; a new secret
 * shows only as `secret` in the list of changed fields.
 *
 * Receivers often carry a credential in the URL (user:password@, a token
 * in the query string, or a secret path as chat services use), and the
 * activity log is readable by roles that cannot see webhooks. So only
 * the URL's origin is recorded, with a hash of its path (see redactUrl()),
 * and an update says whether it changed.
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
        $changed = array_values(array_filter(
            array_diff(array_keys($webhook->getChanges()), self::IGNORED),
            // The events are a set stored as JSON: the same events in another
            // order are not a change.
            fn (string $column) => $column !== 'events'
                || ! CanonicalJson::equals(self::sortedEvents($webhook->getOriginal('events')), self::sortedEvents($webhook->events)),
        ));
        if ($changed === []) {
            return;
        }

        $urlChanged = in_array('url', $changed, true);
        $properties = ['changed' => $changed] + $this->describe($webhook) + ['url_changed' => $urlChanged];

        if ($urlChanged) {
            $properties['previous_url'] = self::redactUrl((string) $webhook->getOriginal('url'));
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
     * @return list<mixed>
     */
    private static function sortedEvents(mixed $events): array
    {
        $events = array_values((array) $events);
        sort($events);

        return $events;
    }

    /**
     * @return array{name: string, url: string, events: list<string>, is_active: bool}
     */
    private function describe(Webhook $webhook): array
    {
        return [
            'name' => (string) $webhook->name,
            'url' => self::redactUrl((string) $webhook->url),
            'events' => array_values((array) $webhook->events),
            'is_active' => (bool) $webhook->is_active,
        ];
    }

    /**
     * Where a URL sends data, without anything that may authenticate to it:
     * scheme, host and port only. A path, which can be the credential even
     * as a single segment, is shown as "/…" with the first 8 hex digits of
     * its SHA-256, so two webhooks on the same host can be told apart. No
     * user name or password, query string or fragment.
     *
     * "https://u:p@hooks.example.com/services/T1/B2/s3cret?token=x" becomes
     * "https://hooks.example.com/… #" followed by 8 hex digits.
     */
    public static function redactUrl(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host'])) {
            return '…';
        }

        $redacted = (isset($parts['scheme']) ? strtolower($parts['scheme']).'://' : '//').strtolower($parts['host'])
            .(isset($parts['port']) ? ':'.$parts['port'] : '');

        $path = $parts['path'] ?? '';
        if ($path === '' || $path === '/') {
            return $redacted.$path;
        }

        return $redacted.'/… #'.substr(hash('sha256', $path), 0, 8);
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
