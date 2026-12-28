<?php

declare(strict_types=1);

namespace App\Domains\Fulfillment\Observers;

use App\Domains\Fulfillment\Models\ShippingSetting;
use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\SecurityEventLogger;
use App\Support\CanonicalJson;

/**
 * Records who changed an organization's shipping settings (the EasyPost
 * keys, the webhook secret and URL, the ship-from address). Only the names
 * of the changed settings are recorded, never their values.
 *
 * Only changes made by a signed-in user are recorded; the default row
 * created when the page is first opened is not a change.
 */
final class ShippingSettingSecurityObserver
{
    private const IGNORED = ['created_at', 'updated_at'];

    public function __construct(private readonly SecurityEventLogger $logger) {}

    public function updated(ShippingSetting $settings): void
    {
        $actor = auth()->user();
        if (! $actor instanceof User) {
            return;
        }

        $changed = array_values(array_filter(
            array_diff(array_keys($settings->getChanges()), self::IGNORED),
            // A row created earlier in the same request has no original for
            // a column it left at its default. The address and parcel are
            // JSON: the same data in another key order is not a change.
            fn (string $column) => ! CanonicalJson::equals($settings->getOriginal($column), $settings->getAttribute($column)),
        ));
        if ($changed === []) {
            return;
        }

        $this->logger->record(
            SecurityEvent::SHIPPING_SETTINGS_CHANGED,
            $settings,
            $actor,
            ['changed' => $changed],
            organizationId: $settings->organization_id ?? $actor->organization_id,
        );
    }
}
