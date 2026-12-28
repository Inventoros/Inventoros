<?php

declare(strict_types=1);

namespace App\Domains\Currency\Observers;

use App\Domains\Currency\Models\ExchangeRateSetting;
use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\SecurityEventLogger;
use App\Support\CanonicalJson;

/**
 * Records who changed an organization's exchange rate settings: the
 * provider, the tracked currencies, the refresh schedule and each provider
 * setting (an API key, for example). Only the names of the changed settings
 * are recorded, a provider setting as `provider_config.<provider>.<key>`,
 * never their values.
 *
 * A refresh updates the sync status columns; that is not a settings change.
 * Only changes made by a signed-in user are recorded.
 */
final class ExchangeRateSettingSecurityObserver
{
    private const IGNORED = [
        'last_synced_at',
        'last_sync_attempt_at',
        'last_sync_status',
        'last_sync_error',
        'sync_failures',
        'next_sync_at',
        'created_at',
        'updated_at',
    ];

    public function __construct(private readonly SecurityEventLogger $logger) {}

    public function updated(ExchangeRateSetting $settings): void
    {
        $actor = auth()->user();
        if (! $actor instanceof User) {
            return;
        }

        $changed = [];
        foreach (array_diff(array_keys($settings->getChanges()), self::IGNORED) as $column) {
            // A row created earlier in the same request has no original for
            // a column it left at its default. The JSON columns are compared
            // by content: the same data in another key order is not a change.
            if (CanonicalJson::equals($settings->getOriginal($column), $settings->getAttribute($column))) {
                continue;
            }

            if ($column === 'provider_config') {
                array_push($changed, ...$this->changedProviderSettings($settings->getOriginal('provider_config'), $settings->provider_config));
            } else {
                $changed[] = $column;
            }
        }

        if ($changed === []) {
            return;
        }

        $this->logger->record(
            SecurityEvent::EXCHANGE_RATE_SETTINGS_CHANGED,
            $settings,
            $actor,
            ['changed' => $changed],
            organizationId: $settings->organization_id ?? $actor->organization_id,
        );
    }

    /**
     * `provider_config.<provider>.<key>` for each provider setting that was
     * added, changed or removed.
     *
     * @return list<string>
     */
    private function changedProviderSettings(mixed $before, mixed $after): array
    {
        $before = is_array($before) ? $before : [];
        $after = is_array($after) ? $after : [];
        $changed = [];

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $provider) {
            $old = is_array($before[$provider] ?? null) ? $before[$provider] : [];
            $new = is_array($after[$provider] ?? null) ? $after[$provider] : [];

            foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $key) {
                if (! array_key_exists($key, $old) || ! array_key_exists($key, $new) || ! CanonicalJson::equals($old[$key], $new[$key])) {
                    $changed[] = 'provider_config.'.$provider.'.'.$key;
                }
            }
        }

        return $changed;
    }
}
